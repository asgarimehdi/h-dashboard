#!/usr/bin/env node
import { readFile } from "node:fs/promises";
import { dirname, isAbsolute, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import process from "node:process";
import { isDeepStrictEqual } from "node:util";

const MODULE_DIR = dirname(fileURLToPath(import.meta.url));
export const REPO_ROOT = resolve(MODULE_DIR, "..", "..");
export const DEFAULT_CONTRACT_TESTS_DIR = resolve(REPO_ROOT, "docs/contracts/tests");
export const DEFAULT_CAPABILITY_PROFILE = resolve(
    REPO_ROOT,
    "tests/fixtures/adapters/laravel-identity-organization-v1.json",
);

const DEFAULT_TIMEOUT_MS = 10000;
const SCHEMA_VERSION = "1.0.0";
const ADAPTER_ENV_KEYS = ["FIXTURE_ADAPTER_URL", "FIXTURE_ADAPTER_TOKEN"];
const ADAPTER_FLAG_KEYS = [
    "fixture_adapter",
    "requires_fixture_adapter",
    "fixture_adapter_url",
    "fixture_adapter_token",
];
const SUPPORTED_ASSERTIONS = new Set(["json_exists", "json_equals", "header_exists"]);
const EXCLUDED_ALIAS_MAPS = [
    ["excluded_accounts", "account"],
    ["excluded_units", "unit"],
    ["excluded_memberships", "membership"],
    ["excluded_roles", "role"],
    ["excluded_grants", "grant"],
    ["excluded_records", "record"],
    ["excluded_workflow_definitions", "workflow_definition"],
    ["excluded_delegations", "delegation"],
];

function resolveFromBase(base, value) {
    if (!value) return value;
    return isAbsolute(value) ? value : resolve(base, value);
}

function singleType(collection) {
    const known = {
        roles: "role",
        grants: "grant",
        records: "record",
        workflow_definitions: "workflow_definition",
        delegations: "delegation",
    };
    return known[collection] ?? collection;
}

export function parseArgs(argv = []) {
    const args = {
        mode: null,
        fixture: undefined,
        scenarios: undefined,
        bindings: undefined,
        capabilityProfile: undefined,
    };
    const setMode = (mode) => {
        if (args.mode && args.mode !== mode) {
            throw new Error(`Conflicting modes: ${args.mode} and ${mode}`);
        }
        args.mode = mode;
    };

    for (let i = 0; i < argv.length; i += 1) {
        const arg = argv[i];
        if (arg === "--validate" || arg === "--dry-run") {
            setMode("validate");
        } else if (arg === "--run") {
            setMode("run");
        } else if (arg === "--help" || arg === "-h") {
            setMode("help");
        } else if (arg === "--fixture" || arg === "--scenarios" || arg === "--bindings" || arg === "--capability-profile") {
            const value = argv[i + 1];
            if (!value || value.startsWith("--")) {
                throw new Error(`Missing value for ${arg}`);
            }
            i += 1;
            assignPathArg(args, arg, value);
        } else if (arg.startsWith("--fixture=")) {
            assignPathArg(args, "--fixture", arg.slice("--fixture=".length));
        } else if (arg.startsWith("--scenarios=")) {
            assignPathArg(args, "--scenarios", arg.slice("--scenarios=".length));
        } else if (arg.startsWith("--bindings=")) {
            assignPathArg(args, "--bindings", arg.slice("--bindings=".length));
        } else if (arg.startsWith("--capability-profile=")) {
            assignPathArg(args, "--capability-profile", arg.slice("--capability-profile=".length));
        } else {
            throw new Error(`Unknown argument: ${arg}`);
        }
    }

    return args;
}

function assignPathArg(args, flag, value) {
    if (!value) throw new Error(`Missing value for ${flag}`);
    if (flag === "--fixture") args.fixture = value;
    else if (flag === "--scenarios") args.scenarios = value;
    else if (flag === "--bindings") args.bindings = value;
    else if (flag === "--capability-profile") args.capabilityProfile = value;
}

export function resolvePaths({ env = process.env, args = {} } = {}) {
    const testsDir = resolveFromBase(process.cwd(), env.CONTRACT_TESTS_DIR || DEFAULT_CONTRACT_TESTS_DIR);
    return {
        testsDir,
        fixturePath: resolveFromBase(
            testsDir,
            args.fixture ?? env.CONTRACT_FIXTURE_FILE ?? "fixtures/core-mvp-v1.json",
        ),
        scenariosPath: resolveFromBase(
            testsDir,
            args.scenarios ?? env.CONTRACT_SCENARIOS_FILE ?? "scenarios/core-mvp-v1.json",
        ),
        bindingsPath: resolveFromBase(
            testsDir,
            args.bindings ?? env.API_BINDINGS_FILE ?? env.CONTRACT_BINDINGS_FILE ?? "endpoint-bindings.example.json",
        ),
        capabilityProfilePath: resolveFromBase(
            process.cwd(),
            args.capabilityProfile ?? env.CONTRACT_CAPABILITY_PROFILE ?? DEFAULT_CAPABILITY_PROFILE,
        ),
    };
}

async function jsonFile(path, label) {
    try {
        return JSON.parse(await readFile(path, "utf8"));
    } catch (error) {
        const reason = error.code ?? error.message;
        throw new Error(`${label} could not be read as JSON (${path}): ${reason}`);
    }
}

export function getPath(object, path) {
    if (typeof path !== "string" || path.length === 0) return undefined;
    return path.split(".").reduce((value, key) => (value == null ? undefined : value[key]), object);
}

export function interpolate(value, vars) {
    if (typeof value === "string") {
        return value.replace(/\$\{([A-Z0-9_]+)\}/g, (_, key) => {
            if (!(key in vars)) throw new Error(`Missing variable: ${key}`);
            return String(vars[key]);
        });
    }
    if (Array.isArray(value)) return value.map((item) => interpolate(item, vars));
    if (value && typeof value === "object") {
        return Object.fromEntries(
            Object.entries(value).map(([key, item]) => [key, interpolate(item, vars)]),
        );
    }
    return value;
}

function headerValue(headers, name) {
    if (!headers || typeof name !== "string") return undefined;
    if (typeof headers.get === "function") return headers.get(name) ?? undefined;
    const lower = name.toLowerCase();
    for (const [key, value] of Object.entries(headers)) {
        if (key.toLowerCase() === lower) return value;
    }
    return undefined;
}

export function evaluateAssertions(assertions = [], { body = null, headers = null } = {}) {
    if (!Array.isArray(assertions)) {
        return ["Invalid assertions: expected an array"];
    }
    const failures = [];
    for (const check of assertions) {
        if (!check || typeof check !== "object" || !SUPPORTED_ASSERTIONS.has(check.type)) {
            failures.push(`Unsupported assertion type: ${check?.type}`);
        } else if (check.type === "json_exists") {
            if (getPath(body, check.path) === undefined) {
                failures.push(`JSON path missing: ${check.path}`);
            }
        } else if (check.type === "json_equals") {
            if (!isDeepStrictEqual(getPath(body, check.path), check.value)) {
                failures.push(`Expected ${check.path} = ${JSON.stringify(check.value)}`);
            }
        } else if (check.type === "header_exists") {
            const value = headerValue(headers, check.name);
            if (value === undefined || value === null || value === "") {
                failures.push(`Header missing: ${check.name}`);
            }
        }
    }
    return failures;
}

export function checkAssertions(response, body, checks = []) {
    return evaluateAssertions(checks, { body, headers: response?.headers });
}

function fixtureAliasCount(fixture) {
    if (!fixture || typeof fixture !== "object") return 0;
    const aliases = fixture.aliases;
    if (!aliases || typeof aliases !== "object") return 0;
    return Object.values(aliases).reduce(
        (count, list) => count + (Array.isArray(list) ? list.length : 0),
        0,
    );
}

export function collectCapabilityExclusions(profile, fixture = {}) {
    const exclusions = new Map();
    if (!profile || typeof profile !== "object") return [];

    const add = (alias, type, reason, source) => {
        if (typeof alias !== "string" || alias.length === 0 || exclusions.has(alias)) return;
        const text = typeof reason === "string" && reason.trim().length > 0
            ? reason
            : "Excluded by capability profile.";
        exclusions.set(alias, { alias, type, reason: text, source });
    };

    for (const [key, type] of EXCLUDED_ALIAS_MAPS) {
        const map = profile[key];
        if (!map || typeof map !== "object" || Array.isArray(map)) continue;
        for (const [alias, reason] of Object.entries(map)) add(alias, type, reason, key);
    }

    const ignoredCollections = profile.ignored_collections;
    const fixtureAliases = fixture && typeof fixture.aliases === "object" ? fixture.aliases : {};
    if (ignoredCollections && typeof ignoredCollections === "object" && !Array.isArray(ignoredCollections)) {
        for (const [collection, reason] of Object.entries(ignoredCollections)) {
            const items = Array.isArray(fixtureAliases[collection]) ? fixtureAliases[collection] : [];
            const reasonText = typeof reason === "string" && reason.trim().length > 0
                ? reason
                : "Capability is deferred by the capability profile.";
            for (const item of items) {
                if (item && typeof item.alias === "string") {
                    add(
                        item.alias,
                        singleType(collection),
                        `${collection} deferred: ${reasonText}`,
                        `ignored_collections.${collection}`,
                    );
                }
            }
        }
    }

    return [...exclusions.values()];
}

function collectStrings(value, strings, keys, seen) {
    if (typeof value === "string") {
        strings.push(value);
        return;
    }
    if (!value || typeof value !== "object") return;
    if (seen.has(value)) return;
    seen.add(value);
    if (Array.isArray(value)) {
        for (const item of value) collectStrings(item, strings, keys, seen);
        return;
    }
    for (const [key, item] of Object.entries(value)) {
        keys.push(key);
        collectStrings(item, strings, keys, seen);
    }
}

function stringContainsAlias(text, alias) {
    if (text === alias) return true;
    const escaped = alias.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
    return new RegExp(`(^|[^A-Za-z0-9_])${escaped}([^A-Za-z0-9_]|$)`).test(text);
}

function referencedExclusions(values, exclusions) {
    if (exclusions.length === 0) return [];
    const strings = [];
    const keys = [];
    const seen = new Set();
    for (const value of values) collectStrings(value, strings, keys, seen);
    const haystack = [...keys, ...strings];
    return exclusions.filter((entry) =>
        haystack.some((text) => stringContainsAlias(text, entry.alias)),
    );
}

function containsAdapterReference(value, seen = new Set()) {
    if (typeof value === "string") {
        return ADAPTER_ENV_KEYS.some((key) => value.includes(key));
    }
    if (!value || typeof value !== "object") return false;
    if (seen.has(value)) return false;
    seen.add(value);
    if (Array.isArray(value)) {
        return value.some((item) => containsAdapterReference(item, seen));
    }
    for (const [key, item] of Object.entries(value)) {
        if (ADAPTER_ENV_KEYS.some((envKey) => key.includes(envKey))) return true;
        if (ADAPTER_FLAG_KEYS.includes(key) && item) return true;
        if (containsAdapterReference(item, seen)) return true;
    }
    return false;
}

function scenarioCases(scenarios) {
    const groups = Array.isArray(scenarios?.groups) ? scenarios.groups : [];
    return groups.flatMap((group) => (Array.isArray(group.cases) ? group.cases : []));
}

async function loadInputs({ env = process.env, args = {} } = {}) {
    const paths = resolvePaths({ env, args });
    const [fixture, scenarios, bindings, profile] = await Promise.all([
        jsonFile(paths.fixturePath, "fixture"),
        jsonFile(paths.scenariosPath, "scenarios"),
        jsonFile(paths.bindingsPath, "bindings"),
        jsonFile(paths.capabilityProfilePath, "capability profile"),
    ]);

    for (const [label, value] of [
        ["fixture", fixture],
        ["scenarios", scenarios],
        ["bindings", bindings],
        ["capability profile", profile],
    ]) {
        if (value?.schema_version !== SCHEMA_VERSION) {
            throw new Error(`Unsupported ${label} schema version`);
        }
    }

    const cases = scenarioCases(scenarios);
    const duplicateIds = cases
        .map((test) => test.id)
        .filter((id, index, all) => all.indexOf(id) !== index);
    if (duplicateIds.length > 0) {
        throw new Error(`Duplicate scenario IDs: ${[...new Set(duplicateIds)].join(", ")}`);
    }

    const exclusions = collectCapabilityExclusions(profile, fixture);
    return { paths, fixture, scenarios, bindings, profile, cases, exclusions };
}

function bindingFor(bindings, operation) {
    return bindings?.bindings?.[operation];
}

function hasUsableBinding(binding) {
    return Boolean(binding?.path && binding?.method);
}

function bindingVars(bindings, binding) {
    return {
        ...(bindings?.variables ?? {}),
        ...(binding?.variables ?? {}),
    };
}

function bindingShapeIssues(binding) {
    if (!binding || typeof binding !== "object" || Array.isArray(binding)) {
        return ["binding must be an object"];
    }
    const issues = [];
    if (typeof binding.method !== "string" || binding.method.trim().length === 0) {
        issues.push("binding.method must be a non-empty string");
    }
    if (typeof binding.path !== "string" || binding.path.trim().length === 0) {
        issues.push("binding.path must be a non-empty string");
    }
    if (binding.assertions !== undefined && !Array.isArray(binding.assertions)) {
        issues.push("binding.assertions must be an array");
    }
    if (
        binding.headers !== undefined &&
        (binding.headers === null ||
            typeof binding.headers !== "object" ||
            Array.isArray(binding.headers))
    ) {
        issues.push("binding.headers must be an object");
    }
    return issues;
}

function bindingInterpolationIssues(binding, vars) {
    try {
        interpolate(binding.path, vars);
        interpolate(binding.query ?? {}, vars);
        if (binding.body !== undefined) interpolate(binding.body, vars);
    } catch (error) {
        return [error.message];
    }
    return [];
}

export async function validateContractSuite({ env = process.env, args = {} } = {}) {
    const { fixture, scenarios, bindings, cases, exclusions } = await loadInputs({ env, args });
    const missing = [];
    const invalidBindings = [];
    let bound = 0;
    for (const test of cases) {
        const operation = test.request?.operation;
        const binding = bindingFor(bindings, operation);
        if (!hasUsableBinding(binding)) {
            missing.push(test);
            continue;
        }
        const issues = [
            ...bindingShapeIssues(binding),
            ...bindingInterpolationIssues(binding, bindingVars(bindings, binding)),
        ];
        if (issues.length > 0) {
            invalidBindings.push({ operation: operation ?? null, issues });
        } else {
            bound += 1;
        }
    }
    const summary = {
        fixture_aliases: fixtureAliasCount(fixture),
        contract_cases: cases.length,
        e2e_cases: Array.isArray(scenarios.e2e) ? scenarios.e2e.length : 0,
        bound_operations: bound,
        missing_operations: [...new Set(missing.map((test) => test.request?.operation ?? null))],
        invalid_bindings: invalidBindings,
        excluded_aliases: exclusions,
        mode: "validation-only",
    };
    return {
        summary,
        exitCode: missing.length > 0 || invalidBindings.length > 0 ? 2 : 0,
    };
}

function blockedResult(test, reasons) {
    return {
        id: test.id,
        status: "blocked",
        reason: reasons.join("; "),
        failures: [],
    };
}

async function executeScenarioCase({
    test,
    bindings,
    exclusions,
    env,
    baseUrl,
    timeoutMs,
    fetchImpl,
}) {
    const operation = test.request?.operation;
    const binding = bindingFor(bindings, operation);
    const vars = bindingVars(bindings, binding);
    const blockerValues = [test, binding ?? {}, vars];

    const blockers = [];
    if (containsAdapterReference(blockerValues)) {
        blockers.push(
            "FIXTURE_ADAPTER_URL/FIXTURE_ADAPTER_TOKEN are not supported by runner v1; " +
                "prepare fixtures outside the runner with contract-fixtures:prepare",
        );
    }

    if (exclusions.length > 0) {
        for (const exclusion of referencedExclusions(blockerValues, exclusions)) {
            blockers.push(
                `Excluded alias ${exclusion.alias} (${exclusion.type}) is blocked by capability profile: ${exclusion.reason}`,
            );
        }
    }

    if (!binding || typeof binding !== "object" || Array.isArray(binding)) {
        blockers.push("endpoint binding missing");
    } else {
        const shapeIssues = bindingShapeIssues(binding);
        if (shapeIssues.length > 0) blockers.push(...shapeIssues);
        if (!hasUsableBinding(binding)) blockers.push("endpoint binding missing");
    }

    if (blockers.length > 0) return blockedResult(test, blockers);

    let url;
    let requestBody;
    try {
        url = new URL(interpolate(binding.path, vars), baseUrl);
        const baseOrigin = new URL(baseUrl).origin;
        if (url.origin !== baseOrigin) {
            return blockedResult(test, [
                `binding.path resolves to origin ${url.origin}, which does not match API_BASE_URL origin ${baseOrigin}`,
            ]);
        }
        const query = interpolate(binding.query ?? {}, vars);
        for (const [key, value] of Object.entries(query)) {
            url.searchParams.set(key, String(value));
        }
        requestBody = binding.body === undefined
            ? undefined
            : JSON.stringify(interpolate(binding.body, vars));
    } catch (error) {
        return blockedResult(test, [`Invalid request binding: ${error.message}`]);
    }

    const headers = { Accept: "application/json", ...(binding.headers ?? {}) };
    if (requestBody !== undefined && headerValue(headers, "content-type") === undefined) {
        headers["Content-Type"] = "application/json";
    }
    if (binding.auth_env) {
        const token = env[binding.auth_env];
        if (!token) return blockedResult(test, [`Missing env ${binding.auth_env}`]);
        headers.Authorization = `Bearer ${token}`;
    }

    let response;
    try {
        response = await fetchImpl(url, {
            method: binding.method,
            headers,
            body: requestBody,
            signal: AbortSignal.timeout(timeoutMs),
        });
    } catch (error) {
        const code = error?.cause?.code ?? error?.name ?? "request failed";
        return {
            id: test.id,
            status: "failed",
            failures: [`HTTP request failed: ${code}`],
        };
    }

    const raw = await response.text();
    let body = null;
    try {
        body = raw ? JSON.parse(raw) : null;
    } catch {
        body = null;
    }

    const failures = [];
    if (response.status !== test.expected?.status) {
        failures.push(`Expected HTTP ${test.expected?.status}, received ${response.status}`);
    }
    failures.push(...evaluateAssertions(binding.assertions ?? [], { body, headers: response.headers }));

    return {
        id: test.id,
        status: failures.length > 0 ? "failed" : "passed",
        http_status: response.status,
        request_id: response.headers.get("x-request-id") ?? getPath(body, "meta.request_id") ?? null,
        failures,
    };
}

export async function runContractSuite({ env = process.env, args = {}, fetchImpl = fetch } = {}) {
    const { scenarios, bindings, exclusions, cases } = await loadInputs({ env, args });
    const baseUrl = env.API_BASE_URL;
    if (!baseUrl) throw new Error("API_BASE_URL is required for --run");

    const implementation = env.API_IMPLEMENTATION ?? "unconfigured";
    const timeoutValue = Number(env.API_TIMEOUT_MS ?? DEFAULT_TIMEOUT_MS);
    const timeoutMs = Number.isFinite(timeoutValue) && timeoutValue > 0 ? timeoutValue : DEFAULT_TIMEOUT_MS;
    const startedAt = new Date().toISOString();
    const results = [];

    for (const test of cases) {
        results.push(
            await executeScenarioCase({
                test,
                bindings,
                exclusions,
                env,
                baseUrl,
                timeoutMs,
                fetchImpl,
            }),
        );
    }

    const report = {
        suite: scenarios.suite,
        suite_version: scenarios.suite_version,
        implementation,
        started_at: startedAt,
        finished_at: new Date().toISOString(),
        total: results.length,
        passed: results.filter((item) => item.status === "passed").length,
        failed: results.filter((item) => item.status === "failed").length,
        blocked: results.filter((item) => item.status === "blocked").length,
        blocked_aliases: exclusions.length,
        capability_exclusions: exclusions.map((entry) => ({ ...entry, status: "blocked" })),
        cases: results,
    };

    return {
        report,
        exitCode: report.failed > 0 || report.blocked > 0 || exclusions.length > 0 ? 1 : 0,
    };
}

export async function runCli(
    argv = process.argv.slice(2),
    { env = process.env, fetchImpl = fetch, stdout = console.log, stderr = console.error } = {},
) {
    let args;
    try {
        args = parseArgs(argv);
    } catch (error) {
        stderr(`contract-runner: ${error.message}`);
        return 1;
    }

    if (!args.mode || args.mode === "help") {
        stdout("Usage: node tests/contracts/run.mjs --validate | --run [path options]");
        return 0;
    }

    try {
        if (args.mode === "validate") {
            const { summary, exitCode } = await validateContractSuite({ env, args });
            stdout(JSON.stringify(summary, null, 2));
            return exitCode;
        }
        const { report, exitCode } = await runContractSuite({ env, args, fetchImpl });
        stdout(JSON.stringify(report, null, 2));
        return exitCode;
    } catch (error) {
        stderr(`contract-runner: ${error.message}`);
        return 1;
    }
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
    runCli().then((exitCode) => {
        process.exitCode = exitCode;
    });
}
