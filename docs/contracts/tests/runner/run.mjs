#!/usr/bin/env node
import { readFile } from "node:fs/promises";
import { resolve } from "node:path";
import process from "node:process";

const ROOT = resolve(import.meta.dirname, "..");
const args = new Set(process.argv.slice(2));
const baseUrl = process.env.API_BASE_URL;
const implementation = process.env.API_IMPLEMENTATION ?? "unconfigured";
const timeoutMs = Number(process.env.API_TIMEOUT_MS ?? 10000);

async function jsonFile(path) {
  return JSON.parse(await readFile(resolve(ROOT, path), "utf8"));
}
function fail(message) {
  console.error(`contract-runner: ${message}`);
  process.exitCode = 1;
}
function getPath(object, path) {
  return path.split(".").reduce((value, key) => value == null ? undefined : value[key], object);
}
function interpolate(value, vars) {
  if (typeof value === "string") {
    return value.replace(/\$\{([A-Z0-9_]+)\}/g, (_, key) => {
      if (!(key in vars)) throw new Error(`Missing variable: ${key}`);
      return String(vars[key]);
    });
  }
  if (Array.isArray(value)) return value.map(item => interpolate(item, vars));
  if (value && typeof value === "object") return Object.fromEntries(
    Object.entries(value).map(([key, item]) => [key, interpolate(item, vars)])
  );
  return value;
}
function checkAssertions(response, body, checks = []) {
  const failures = [];
  for (const check of checks) {
    if (check.type === "json_exists" && getPath(body, check.path) === undefined)
      failures.push(`JSON path missing: ${check.path}`);
    else if (check.type === "json_equals" && getPath(body, check.path) !== check.value)
      failures.push(`Expected ${check.path} = ${JSON.stringify(check.value)}`);
    else if (check.type === "header_exists" && !response.headers.get(check.name))
      failures.push(`Header missing: ${check.name}`);
    else if (!["json_exists", "json_equals", "header_exists"].includes(check.type))
      failures.push(`Unsupported assertion type: ${check.type}`);
  }
  return failures;
}
async function main() {
  const [fixtures, scenarios, bindingsFile] = await Promise.all([
    jsonFile("fixtures/core-mvp-v1.json"),
    jsonFile("scenarios/core-mvp-v1.json"),
    jsonFile(process.env.API_BINDINGS_FILE ?? "endpoint-bindings.example.json")
  ]);
  if (fixtures.schema_version !== "1.0.0" || scenarios.schema_version !== "1.0.0")
    throw new Error("Unsupported fixture/scenario schema version");

  const cases = scenarios.groups.flatMap(group => group.cases);
  const missing = cases.filter(test => !bindingsFile.bindings?.[test.request.operation]);
  const duplicateIds = cases.map(test => test.id).filter((id, i, all) => all.indexOf(id) !== i);
  if (duplicateIds.length) throw new Error(`Duplicate scenario IDs: ${[...new Set(duplicateIds)].join(", ")}`);

  if (args.has("--validate") || args.has("--dry-run")) {
    const summary = {
      fixture_aliases: Object.values(fixtures.aliases).reduce((n, list) => n + list.length, 0),
      contract_cases: cases.length,
      e2e_cases: scenarios.e2e.length,
      bound_operations: cases.length - missing.length,
      missing_operations: [...new Set(missing.map(test => test.request.operation))],
      mode: "validation-only"
    };
    console.log(JSON.stringify(summary, null, 2));
    if (missing.length) process.exitCode = 2;
    return;
  }
  if (!args.has("--run")) {
    console.log("Usage: npm run contract:validate | npm run contract:run");
    return;
  }
  if (!baseUrl) throw new Error("API_BASE_URL is required for --run");

  const results = [];
  for (const group of scenarios.groups) {
    for (const test of group.cases) {
      const binding = bindingsFile.bindings?.[test.request.operation];
      if (!binding?.path || !binding?.method) {
        results.push({id:test.id,status:"blocked",reason:"endpoint binding missing"});
        continue;
      }
      const vars = { ...(bindingsFile.variables ?? {}), ...(binding.variables ?? {}) };
      let url;
      try {
        url = new URL(interpolate(binding.path, vars), baseUrl);
      } catch (error) {
        results.push({id:test.id,status:"blocked",reason:error.message});
        continue;
      }
      for (const [key, value] of Object.entries(interpolate(binding.query ?? {}, vars)))
        url.searchParams.set(key, String(value));

      const headers = { "Accept":"application/json", ...(binding.headers ?? {}) };
      if (binding.auth_env) {
        const token = process.env[binding.auth_env];
        if (!token) {
          results.push({id:test.id,status:"blocked",reason:`Missing env ${binding.auth_env}`});
          continue;
        }
        headers.Authorization = `Bearer ${token}`;
      }
      let response;
      try {
        response = await fetch(url, {
          method: binding.method,
          headers,
          body: binding.body === undefined ? undefined : JSON.stringify(interpolate(binding.body, vars)),
          signal: AbortSignal.timeout(timeoutMs)
        });
      } catch (error) {
        results.push({id:test.id,status:"failed",reason:`HTTP request failed: ${error.message}`});
        continue;
      }
      const raw = await response.text();
      let body;
      try { body = raw ? JSON.parse(raw) : null; }
      catch { body = null; }
      const failures = [];
      if (response.status !== test.expected.status)
        failures.push(`Expected HTTP ${test.expected.status}, received ${response.status}`);
      failures.push(...checkAssertions(response, body, binding.assertions ?? []));
      results.push({
        id:test.id,
        status:failures.length ? "failed" : "passed",
        http_status:response.status,
        request_id:response.headers.get("x-request-id") ?? getPath(body, "meta.request_id") ?? null,
        failures
      });
    }
  }
  const summary = {
    suite:scenarios.suite,
    suite_version:scenarios.suite_version,
    implementation,
    started_at:new Date().toISOString(),
    total:results.length,
    passed:results.filter(x=>x.status==="passed").length,
    failed:results.filter(x=>x.status==="failed").length,
    blocked:results.filter(x=>x.status==="blocked").length,
    cases:results
  };
  console.log(JSON.stringify(summary,null,2));
  if (summary.failed || summary.blocked) process.exitCode = 1;
}
main().catch(error => fail(error.message));
