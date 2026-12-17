import { afterEach, describe, expect, it, vi } from 'vitest';
import { createServer } from 'node:http';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import {
    evaluateAssertions,
    runCli,
    runContractSuite,
    validateContractSuite,
} from '../contracts/run.mjs';

const tempDirs = [];

afterEach(async () => {
    while (tempDirs.length > 0) {
        await rm(tempDirs.pop(), { recursive: true, force: true });
    }
});

async function writeJson(root, path, value) {
    const target = join(root, path);
    await mkdir(dirname(target), { recursive: true });
    await writeFile(target, JSON.stringify(value, null, 2));
}

function baseFixture(accounts = ['U_A']) {
    return {
        schema_version: '1.0.0',
        aliases: {
            accounts: accounts.map((alias) => ({ alias, state: 'active' })),
            units: [],
            memberships: [],
            roles: [],
            grants: [],
            records: [],
            workflow_definitions: [],
            delegations: [],
        },
    };
}

function baseProfile(overrides = {}) {
    return {
        schema_version: '1.0.0',
        adapter: 'test-adapter',
        profile: 'identity-organization-v1',
        included_accounts: ['U_A'],
        excluded_accounts: {},
        included_units: [],
        excluded_units: {},
        included_memberships: [],
        excluded_memberships: {},
        ignored_collections: {
            roles: 'Role mapping is deferred.',
            grants: 'Grant mapping is deferred.',
            records: 'Record persistence is outside this slice.',
            workflow_definitions: 'Workflow persistence is outside this slice.',
            delegations: 'Delegation persistence is outside this slice.',
        },
        ...overrides,
    };
}

function baseScenario(caseOverrides = {}) {
    return {
        schema_version: '1.0.0',
        suite: 'contract-runner-tests',
        suite_version: '1.0.0',
        groups: [
            {
                group: 'IDENTITY',
                cases: [
                    {
                        id: 'T-01',
                        name: 'current_user_profile',
                        request: { operation: 'auth.me', auth: 'scenario' },
                        expected: { status: 200 },
                        isolation: 'fresh_fixture',
                        ...caseOverrides,
                    },
                ],
            },
        ],
        e2e: [],
    };
}

function baseBindings() {
    return {
        schema_version: '1.0.0',
        implementation: 'php',
        bindings: {
            'auth.me': {
                method: 'GET',
                path: '/api/v1/me',
            },
        },
    };
}

async function makeWorkspace({
    fixture = baseFixture(),
    scenarios = baseScenario(),
    bindings = baseBindings(),
    profile = baseProfile(),
} = {}) {
    const dir = await mkdtemp(join(tmpdir(), 'contract-runner-'));
    tempDirs.push(dir);
    await writeJson(dir, 'fixtures/core-mvp-v1.json', fixture);
    await writeJson(dir, 'scenarios/core-mvp-v1.json', scenarios);
    await writeJson(dir, 'endpoint-bindings.example.json', bindings);
    await writeJson(dir, 'capability-profile.json', profile);
    return dir;
}

function envFor(dir, overrides = {}) {
    const env = {
        ...process.env,
        CONTRACT_TESTS_DIR: dir,
        CONTRACT_CAPABILITY_PROFILE: join(dir, 'capability-profile.json'),
    };
    delete env.CONTRACT_FIXTURE_FILE;
    delete env.CONTRACT_SCENARIOS_FILE;
    delete env.API_BINDINGS_FILE;
    delete env.CONTRACT_BINDINGS_FILE;
    delete env.API_BASE_URL;
    delete env.API_IMPLEMENTATION;
    delete env.API_TIMEOUT_MS;
    return { ...env, ...overrides };
}

function listen(server) {
    return new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
}

function close(server) {
    return new Promise((resolve, reject) => {
        server.close((error) => (error ? reject(error) : resolve()));
    });
}

describe('contract runner validation', () => {
    it('validates complete bindings and reports summary', async () => {
        const dir = await makeWorkspace();
        const { summary, exitCode } = await validateContractSuite({ env: envFor(dir) });

        expect(exitCode).toBe(0);
        expect(summary.mode).toBe('validation-only');
        expect(summary.contract_cases).toBe(1);
        expect(summary.bound_operations).toBe(1);
        expect(summary.missing_operations).toEqual([]);
        expect(summary.fixture_aliases).toBe(1);
    });

    it('returns exit code 2 when an operation binding is missing', async () => {
        const dir = await makeWorkspace({
            bindings: { schema_version: '1.0.0', implementation: 'php', bindings: {} },
        });
        const { summary, exitCode } = await validateContractSuite({ env: envFor(dir) });

        expect(exitCode).toBe(2);
        expect(summary.missing_operations).toEqual(['auth.me']);
        expect(summary.bound_operations).toBe(0);
    });

    it('runs validate mode through the CLI entrypoint', async () => {
        const dir = await makeWorkspace();
        let stdout = '';
        let stderr = '';
        const exitCode = await runCli(['--validate'], {
            env: envFor(dir),
            stdout: (chunk) => {
                stdout += chunk;
            },
            stderr: (chunk) => {
                stderr += chunk;
            },
        });

        expect(exitCode).toBe(0);
        expect(stderr).toBe('');
        expect(JSON.parse(stdout).mode).toBe('validation-only');
    });

    it('rejects bindings with an unsupported schema version during validation', async () => {
        const dir = await makeWorkspace({
            bindings: { ...baseBindings(), schema_version: '0.9.0' },
        });

        await expect(validateContractSuite({ env: envFor(dir) })).rejects.toThrow(
            /schema version/i,
        );
    });

    it('rejects a capability profile with an unsupported schema version during validation', async () => {
        const dir = await makeWorkspace({
            profile: { ...baseProfile(), schema_version: '0.9.0' },
        });

        await expect(validateContractSuite({ env: envFor(dir) })).rejects.toThrow(
            /schema version/i,
        );
    });

    it('flags malformed binding structure during validation', async () => {
        const malformedBindings = [
            { method: 42, path: '/api/v1/me' },
            { method: 'GET', path: ['/api/v1/me'] },
            { method: 'GET', path: '/api/v1/me', assertions: { type: 'json_exists' } },
            { method: 'GET', path: '/api/v1/me', headers: ['not-an-object'] },
        ];

        for (const malformed of malformedBindings) {
            const bindings = baseBindings();
            bindings.bindings['auth.me'] = malformed;
            const dir = await makeWorkspace({ bindings });
            const { summary, exitCode } = await validateContractSuite({
                env: envFor(dir),
            });

            expect(exitCode).toBe(2);
            expect(summary.bound_operations).toBe(0);
            expect(summary.invalid_bindings.length).toBeGreaterThan(0);
        }
    });

    it('flags bindings that reference missing variables during validation', async () => {
        const bindings = baseBindings();
        bindings.bindings['auth.me'] = {
            method: 'GET',
            path: '/api/v1/me/${MISSING_VAR}',
        };
        const dir = await makeWorkspace({ bindings });
        const { summary, exitCode } = await validateContractSuite({
            env: envFor(dir),
        });

        expect(exitCode).toBe(2);
        expect(summary.invalid_bindings).toEqual([
            expect.objectContaining({
                operation: 'auth.me',
                issues: expect.arrayContaining([
                    expect.stringContaining('Missing variable: MISSING_VAR'),
                ]),
            }),
        ]);
    });
});

describe('contract runner blocked outcomes', () => {
    it('blocks a scenario whose operation has no binding and never counts it as success', async () => {
        const dir = await makeWorkspace({
            scenarios: baseScenario({
                request: { operation: 'missing.operation', auth: 'scenario' },
            }),
            bindings: { schema_version: '1.0.0', implementation: 'php', bindings: {} },
        });
        const fetchImpl = vi.fn();
        const { report, exitCode } = await runContractSuite({
            env: envFor(dir, { API_BASE_URL: 'http://127.0.0.1:9' }),
            fetchImpl,
        });

        expect(exitCode).toBe(1);
        expect(report.passed).toBe(0);
        expect(report.blocked).toBe(1);
        expect(report.cases[0]).toMatchObject({ id: 'T-01', status: 'blocked' });
        expect(report.cases[0].reason).toContain('endpoint binding missing');
        expect(fetchImpl).not.toHaveBeenCalled();
    });

    it('blocks a scenario referencing an excluded capability-profile alias with explicit reason', async () => {
        const dir = await makeWorkspace({
            fixture: baseFixture(['U_ADMIN']),
            profile: baseProfile({
                excluded_accounts: {
                    U_ADMIN: 'Platform administrator fixture depends on deferred IAM/Grant semantics.',
                },
            }),
            scenarios: baseScenario({
                request: {
                    operation: 'auth.me',
                    auth: 'scenario',
                    body: { account: 'U_ADMIN' },
                },
            }),
        });
        const fetchImpl = vi.fn();
        const { report, exitCode } = await runContractSuite({
            env: envFor(dir, { API_BASE_URL: 'http://127.0.0.1:9' }),
            fetchImpl,
        });

        expect(exitCode).toBe(1);
        expect(report.passed).toBe(0);
        expect(report.blocked).toBe(1);
        expect(report.cases[0].status).toBe('blocked');
        expect(report.cases[0].reason).toContain('Excluded alias U_ADMIN');
        expect(report.cases[0].reason).toContain('deferred IAM/Grant semantics');
        expect(report.capability_exclusions).toEqual(
            expect.arrayContaining([
                expect.objectContaining({
                    alias: 'U_ADMIN',
                    type: 'account',
                    status: 'blocked',
                }),
            ]),
        );
        expect(fetchImpl).not.toHaveBeenCalled();
    });

    it('blocks deferred collection aliases from ignored_collections', async () => {
        const fixture = baseFixture();
        fixture.aliases.records = [{ alias: 'RECORD_A', state: 'draft' }];
        const dir = await makeWorkspace({
            fixture,
            scenarios: baseScenario({
                request: {
                    operation: 'auth.me',
                    auth: 'scenario',
                    fixture_aliases: ['RECORD_A'],
                },
            }),
        });

        const { report, exitCode } = await runContractSuite({
            env: envFor(dir, { API_BASE_URL: 'http://127.0.0.1:9' }),
            fetchImpl: vi.fn(),
        });

        expect(exitCode).toBe(1);
        expect(report.cases[0].status).toBe('blocked');
        expect(report.cases[0].reason).toContain('RECORD_A');
        expect(report.cases[0].reason).toContain('records deferred');
    });

    it('blocks scenarios that require the unsupported fixture-adapter HTTP configuration', async () => {
        const dir = await makeWorkspace({
            scenarios: baseScenario({
                requires_fixture_adapter: true,
            }),
        });
        const fetchImpl = vi.fn();
        const { report, exitCode } = await runContractSuite({
            env: envFor(dir, { API_BASE_URL: 'http://127.0.0.1:9' }),
            fetchImpl,
        });

        expect(exitCode).toBe(1);
        expect(report.cases[0].status).toBe('blocked');
        expect(report.cases[0].reason).toContain('FIXTURE_ADAPTER_URL/FIXTURE_ADAPTER_TOKEN are not supported');
        expect(fetchImpl).not.toHaveBeenCalled();
    });

    it.each([
        ['absolute URL', 'https://evil.example/steal'],
        ['protocol-relative URL', '//evil.example/steal'],
    ])(
        'blocks a cross-origin binding.path (%s) and never sends credentials',
        async (_label, path) => {
            const bindings = baseBindings();
            bindings.bindings['auth.me'] = {
                method: 'GET',
                path,
                auth_env: 'API_ACCESS_TOKEN',
            };
            const dir = await makeWorkspace({ bindings });
            const fetchImpl = vi.fn(async () => ({
                status: 200,
                headers: new Headers(),
                text: async () => '{}',
            }));
            const secret = 'super-secret-cross-origin-token';
            const { report, exitCode } = await runContractSuite({
                env: envFor(dir, {
                    API_BASE_URL: 'http://127.0.0.1:9',
                    API_ACCESS_TOKEN: secret,
                }),
                fetchImpl,
            });

            expect(exitCode).toBe(1);
            expect(report.passed).toBe(0);
            expect(report.blocked).toBe(1);
            expect(report.cases[0]).toMatchObject({ id: 'T-01', status: 'blocked' });
            expect(report.cases[0].reason).toMatch(/origin/i);
            expect(fetchImpl).not.toHaveBeenCalled();
            expect(JSON.stringify(report)).not.toContain(secret);
        },
    );

    it('blocks a binding with malformed assertions instead of crashing the runner', async () => {
        const bindings = baseBindings();
        bindings.bindings['auth.me'] = {
            method: 'GET',
            path: '/api/v1/me',
            assertions: { type: 'json_exists', path: 'data.account.id' },
        };
        const dir = await makeWorkspace({ bindings });
        const fetchImpl = vi.fn();
        const { report, exitCode } = await runContractSuite({
            env: envFor(dir, { API_BASE_URL: 'http://127.0.0.1:9' }),
            fetchImpl,
        });

        expect(exitCode).toBe(1);
        expect(report.passed).toBe(0);
        expect(report.blocked).toBe(1);
        expect(report.cases[0]).toMatchObject({ id: 'T-01', status: 'blocked' });
        expect(report.cases[0].reason).toContain('assertions');
        expect(fetchImpl).not.toHaveBeenCalled();
    });
});

describe('contract runner semantic assertions', () => {
    it('evaluates json_exists, json_equals and header_exists semantically', () => {
        const failures = evaluateAssertions(
            [
                { type: 'json_exists', path: 'data.account.id' },
                { type: 'json_equals', path: 'data.account.id', value: 'acc-1' },
                { type: 'json_equals', path: 'data.account', value: { id: 'acc-1', extra: true } },
                { type: 'header_exists', name: 'x-contract-test' },
            ],
            {
                body: { data: { account: { id: 'acc-1', extra: true } }, ignored: 'field' },
                headers: { 'X-Contract-Test': 'yes' },
            },
        );

        expect(failures).toEqual([]);
    });

    it('reports missing paths, mismatched values, missing headers and unsupported assertion types', () => {
        const failures = evaluateAssertions(
            [
                { type: 'json_exists', path: 'data.missing' },
                { type: 'json_equals', path: 'data.id', value: 'expected-id' },
                { type: 'header_exists', name: 'x-missing' },
                { type: 'body_equals', value: 'byte-for-byte-is-not-supported' },
            ],
            {
                body: { data: { id: 'actual-id' } },
                headers: { 'X-Present': 'yes' },
            },
        );

        expect(failures).toHaveLength(4);
        expect(failures[0]).toContain('JSON path missing');
        expect(failures[1]).toContain('Expected data.id');
        expect(failures[2]).toContain('Header missing');
        expect(failures[3]).toContain('Unsupported assertion type');
    });

    it('reports malformed assertions without throwing', () => {
        const failures = evaluateAssertions(
            { type: 'json_exists', path: 'data.account.id' },
            { body: { data: { account: { id: 'acc-1' } } }, headers: {} },
        );

        expect(failures).toHaveLength(1);
        expect(failures[0]).toContain('assertions');
    });

    it('defaults Content-Type to application/json for a JSON body and interpolates query/body variables', async () => {
        const received = [];
        const server = createServer((request, response) => {
            let rawBody = '';
            request.on('data', (chunk) => {
                rawBody += chunk;
            });
            request.on('end', () => {
                received.push({
                    method: request.method,
                    url: request.url,
                    contentType: request.headers['content-type'],
                    authorization: request.headers.authorization,
                    body: rawBody,
                });
                response.writeHead(200, { 'content-type': 'application/json' });
                response.end(JSON.stringify({ data: { ok: true } }));
            });
        });
        await listen(server);
        const address = server.address();
        const baseUrl = `http://127.0.0.1:${address.port}`;

        const bindings = {
            schema_version: '1.0.0',
            implementation: 'php',
            variables: { ACCOUNT_ID: 'acc-1' },
            bindings: {
                'auth.me': {
                    method: 'POST',
                    path: '/api/v1/accounts',
                    query: { filter: '${ACCOUNT_ID}' },
                    body: { account: '${ACCOUNT_ID}' },
                    auth_env: 'API_ACCESS_TOKEN',
                    assertions: [{ type: 'json_exists', path: 'data.ok' }],
                },
            },
        };
        const dir = await makeWorkspace({ bindings });

        try {
            const secret = 'super-secret-body-token';
            const { report, exitCode } = await runContractSuite({
                env: envFor(dir, {
                    API_BASE_URL: baseUrl,
                    API_ACCESS_TOKEN: secret,
                }),
            });

            expect(exitCode).toBe(0);
            expect(report.passed).toBe(1);
            expect(received).toEqual([
                {
                    method: 'POST',
                    url: '/api/v1/accounts?filter=acc-1',
                    contentType: 'application/json',
                    authorization: `Bearer ${secret}`,
                    body: JSON.stringify({ account: 'acc-1' }),
                },
            ]);
        } finally {
            await close(server);
        }
    });

    it('passes against a local stub without byte-for-byte comparison or leaking tokens', async () => {
        const received = [];
        const server = createServer((request, response) => {
            received.push({
                method: request.method,
                url: request.url,
                authorization: request.headers.authorization,
            });
            response.writeHead(200, {
                'content-type': 'application/json',
                'x-contract-test': 'present',
                'x-request-id': 'header-request-id',
            });
            response.end(
                JSON.stringify(
                    {
                        meta: { request_id: 'body-request-id' },
                        data: { account: { id: 'acc-1', extra_field: 'ignored' } },
                    },
                    null,
                    2,
                ),
            );
        });
        await listen(server);
        const address = server.address();
        const baseUrl = `http://127.0.0.1:${address.port}`;

        const bindings = baseBindings();
        bindings.bindings['auth.me'] = {
            method: 'GET',
            path: '/api/v1/me',
            auth_env: 'API_ACCESS_TOKEN',
            assertions: [
                { type: 'json_exists', path: 'data.account.id' },
                { type: 'json_equals', path: 'data.account.id', value: 'acc-1' },
                { type: 'header_exists', name: 'x-contract-test' },
            ],
        };
        const dir = await makeWorkspace({ bindings });

        try {
            const secret = 'super-secret-test-token';
            const { report, exitCode } = await runContractSuite({
                env: envFor(dir, {
                    API_BASE_URL: baseUrl,
                    API_IMPLEMENTATION: 'php',
                    API_TIMEOUT_MS: '5000',
                    API_ACCESS_TOKEN: secret,
                }),
            });

            expect(exitCode).toBe(0);
            expect(report.passed).toBe(1);
            expect(report.failed).toBe(0);
            expect(report.blocked).toBe(0);
            expect(report.cases[0]).toMatchObject({
                id: 'T-01',
                status: 'passed',
                http_status: 200,
                request_id: 'header-request-id',
                failures: [],
            });
            expect(received).toEqual([
                {
                    method: 'GET',
                    url: '/api/v1/me',
                    authorization: `Bearer ${secret}`,
                },
            ]);
            expect(JSON.stringify(report)).not.toContain(secret);
        } finally {
            await close(server);
        }
    });
});
