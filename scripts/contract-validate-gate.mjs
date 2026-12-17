#!/usr/bin/env node
import { readFile } from "node:fs/promises";
import { dirname, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import process from "node:process";

const MODULE_DIR = dirname(fileURLToPath(import.meta.url));
export const REPO_ROOT = resolve(MODULE_DIR, "..");
export const DEFAULT_BASELINE = resolve(REPO_ROOT, "tests/contracts/validate-baseline.json");

const PINNED_SUMMARY_FIELDS = [
    "fixture_aliases",
    "contract_cases",
    "e2e_cases",
    "bound_operations",
];

function sorted(values) {
    return [...values].sort();
}

function missingOperations(summary) {
    if (!Array.isArray(summary.missing_operations)) return null;
    return sorted(summary.missing_operations);
}

/**
 * Compare a `contract:validate` run to the pinned baseline.
 *
 * `contract:validate` exits 2 while the checked-in example bindings are
 * incomplete, so the baseline records that known gap. The gate still fails on
 * anything that changes the gap, invalidates a binding, or reshapes the
 * fixture/scenario assets — the drift the workflow step exists to catch.
 */
export function evaluateValidationGate({ summary, exitCode, baseline }) {
    const errors = [];

    if (!summary || typeof summary !== "object" || Array.isArray(summary)) {
        return { ok: false, errors: ["contract:validate did not print a JSON summary object."] };
    }

    if (summary.mode !== "validation-only") {
        errors.push(`summary.mode is ${JSON.stringify(summary.mode)}; expected "validation-only".`);
    }

    if (exitCode !== 0 && exitCode !== 2) {
        errors.push(`contract:validate exited ${exitCode}; only 0 (complete) and 2 (documented gap) are accepted.`);
    }

    const missing = missingOperations(summary);
    if (missing === null) {
        errors.push("summary.missing_operations must be an array.");
    }

    if (!Array.isArray(summary.invalid_bindings)) {
        errors.push("summary.invalid_bindings must be an array.");
    } else if (summary.invalid_bindings.length > 0) {
        errors.push(`summary.invalid_bindings must be empty; found ${summary.invalid_bindings.length}.`);
    }

    const expectedMissing = Array.isArray(baseline?.missing_operations)
        ? sorted(baseline.missing_operations)
        : null;

    if (expectedMissing === null) {
        errors.push("baseline.missing_operations must be an array.");
    } else if (missing !== null) {
        const added = missing.filter((operation) => !expectedMissing.includes(operation));
        const resolved = expectedMissing.filter((operation) => !missing.includes(operation));

        if (added.length > 0) {
            errors.push(
                `New unbound contract operations: ${added.join(", ")}. Bind them or update ` +
                    "tests/contracts/validate-baseline.json with the owner's decision.",
            );
        }
        if (resolved.length > 0) {
            errors.push(
                `Operations are no longer missing: ${resolved.join(", ")}. Update ` +
                    "tests/contracts/validate-baseline.json to record the improvement.",
            );
        }
    }

    const expectedExit =
        (missing?.length ?? 0) > 0 || (summary.invalid_bindings?.length ?? 0) > 0 ? 2 : 0;
    if (exitCode !== expectedExit) {
        errors.push(`contract:validate exited ${exitCode} but its summary implies ${expectedExit}.`);
    }

    if (typeof baseline?.invalid_bindings !== "number") {
        errors.push("baseline.invalid_bindings must be a number.");
    } else if (summary.invalid_bindings?.length !== baseline.invalid_bindings) {
        errors.push(
            `baseline.invalid_bindings is ${baseline.invalid_bindings}, ` +
                `summary has ${summary.invalid_bindings?.length ?? "none"}.`,
        );
    }

    if (typeof baseline?.exit_code !== "number") {
        errors.push("baseline.exit_code must be a number.");
    } else if (exitCode !== baseline.exit_code) {
        errors.push(`contract:validate exited ${exitCode}; baseline records ${baseline.exit_code}.`);
    }

    for (const field of PINNED_SUMMARY_FIELDS) {
        if (typeof baseline?.[field] !== "number") {
            errors.push(`baseline.${field} must be a number.`);
        } else if (summary[field] !== baseline[field]) {
            errors.push(`summary.${field} is ${summary[field]}; baseline records ${baseline[field]}.`);
        }
    }

    return { ok: errors.length === 0, errors };
}

export async function loadBaseline(path = DEFAULT_BASELINE) {
    return JSON.parse(await readFile(path, "utf8"));
}

export async function runGate({ summaryPath, exitCode, baselinePath = DEFAULT_BASELINE }) {
    let summary;

    try {
        summary = JSON.parse(await readFile(summaryPath, "utf8"));
    } catch (error) {
        return {
            ok: false,
            errors: [`could not read the contract:validate summary (${summaryPath}): ${error.code ?? error.message}`],
        };
    }

    let baseline;

    try {
        baseline = await loadBaseline(baselinePath);
    } catch (error) {
        return {
            ok: false,
            errors: [`could not read the validation baseline (${baselinePath}): ${error.code ?? error.message}`],
        };
    }

    return evaluateValidationGate({ summary, exitCode, baseline });
}

function isMainModule() {
    if (!process.argv[1]) return false;
    try {
        return pathToFileURL(resolve(process.argv[1])).href === import.meta.url;
    } catch {
        return false;
    }
}

if (isMainModule()) {
    const [summaryPath, exitCodeArg] = process.argv.slice(2);
    const exitCode = Number(exitCodeArg);

    if (!summaryPath || !Number.isInteger(exitCode)) {
        console.error("Usage: node scripts/contract-validate-gate.mjs <summary.json> <exit-code>");
        process.exitCode = 2;
    } else {
        const result = await runGate({ summaryPath, exitCode });

        if (!result.ok) {
            console.error("contract conformance gate failed:");
            for (const error of result.errors) console.error(`- ${error}`);
            process.exitCode = 1;
        } else {
            console.log(
                "contract conformance gate: summary matches the pinned baseline " +
                    `(exit ${exitCode}; ${loadBaselineNote(exitCode)}).`,
            );
        }
    }
}

function loadBaselineNote(exitCode) {
    return exitCode === 0
        ? "all scenario operations are bound"
        : "documented missing bindings match";
}
