<?php

use App\Support\ContractFixtures\ContractFixtureBuildException;
use App\Support\ContractFixtures\ContractFixtureCleanup;
use App\Support\ContractFixtures\ContractFixtureManifestValidator;
use App\Support\ContractFixtures\IdentityOrganizationFixtureBuilder;
use App\Support\ContractFixtures\RunRegistry;
use App\Support\Testing\ResolvedTestDatabase;
use App\Support\Testing\TestDatabaseResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\EphemeralPostgresServer;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function cleanupCommandFixtureArrays(string $suffix, string $nCode): array
{
    $account = 'U_'.$suffix;
    $root = 'UNIT_ROOT_'.$suffix;
    $child = 'UNIT_CHILD_'.$suffix;
    $membership = 'M_'.$suffix;
    $tahsil = 'TAHSIL_'.$suffix;
    $estekhdam = 'ESTEKHDAM_'.$suffix;
    $radif = 'RADIF_'.$suffix;
    $semat = 'SEMAT_'.$suffix;

    $fixture = [
        'schema_version' => '1.0.0',
        'suite' => 'h-dashboard-contract-tests',
        'fixture_set' => 'core-mvp',
        'clock' => '2026-12-14T10:00:00Z',
        'aliases' => [
            'accounts' => [
                ['alias' => $account, 'state' => 'active', 'memberships' => [$membership], 'roles' => [], 'direct_permissions' => [], 'grants' => []],
            ],
            'units' => [
                ['alias' => $child, 'parent' => $root, 'active' => true],
                ['alias' => $root, 'parent' => null, 'active' => true],
            ],
            'memberships' => [
                ['alias' => $membership, 'account' => $account, 'unit' => $child, 'primary' => true, 'valid_from' => null, 'valid_until' => null],
            ],
            'roles' => [],
            'grants' => [],
            'records' => [],
            'workflow_definitions' => [],
            'delegations' => [],
        ],
    ];

    $overlay = [
        'schema_version' => '1.0.0',
        'adapter' => 'laravel-current-core',
        'lookups' => [
            'tahsils' => [['alias' => $tahsil, 'name' => 'Cleanup '.$suffix.' Education']],
            'estekhdams' => [['alias' => $estekhdam, 'name' => 'Cleanup '.$suffix.' Employment']],
            'radifs' => [['alias' => $radif, 'name' => 'Cleanup '.$suffix.' Grade']],
            'semats' => [['alias' => $semat, 'name' => 'Cleanup '.$suffix.' Position']],
        ],
        'accounts' => [[
            'account' => $account,
            'n_code' => $nCode,
            'f_name' => 'Cleanup',
            'l_name' => 'Account '.$suffix,
            'tahsil' => $tahsil,
            'estekhdam' => $estekhdam,
            'radif' => $radif,
            'semat' => $semat,
            'person_unit' => $child,
        ]],
    ];

    return [$fixture, $overlay];
}

function cleanupCommandPrepareRun(RunRegistry $registry, string $suffix, string $nCode): array
{
    [$fixture, $overlay] = cleanupCommandFixtureArrays($suffix, $nCode);

    return (new IdentityOrganizationFixtureBuilder($registry))->prepare($fixture, $overlay);
}

function cleanupCommandBindResolver(?string $database = null, string $driver = 'pgsql'): void
{
    $connection = config('database.connections.'.config('database.default'));

    app()->instance(TestDatabaseResolver::class, new TestDatabaseResolver(
        sys_get_temp_dir().'/contract-fixture-no-phpunit-config',
        [
            'DB_CONNECTION' => $driver,
            'DB_DATABASE' => $database ?? (string) $connection['database'],
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
        ],
    ));
}

function cleanupCommandRemoveDirectory(string $path): void
{
    if (! is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($path);
}

/**
 * @param  array<string, mixed>  $row
 */
function cleanupCommandSeedPreExistingRows(): array
{
    $now = now();
    $tahsil = DB::table('tahsils')->insertGetId(['name' => 'Pre-existing Education', 'created_at' => $now, 'updated_at' => $now]);
    $estekhdam = DB::table('estekhdams')->insertGetId(['name' => 'Pre-existing Employment', 'created_at' => $now, 'updated_at' => $now]);
    $radif = DB::table('radifs')->insertGetId(['name' => 'Pre-existing Grade', 'created_at' => $now, 'updated_at' => $now]);
    $semat = DB::table('semats')->insertGetId(['name' => 'Pre-existing Position', 'created_at' => $now, 'updated_at' => $now]);
    $unit = DB::table('units')->insertGetId(['name' => 'PRE_EXISTING_UNIT', 'parent_id' => null, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $person = DB::table('persons')->insertGetId([
        'n_code' => '9900009999',
        'f_name' => 'Pre-existing',
        'l_name' => 'Person',
        't_id' => $tahsil,
        'e_id' => $estekhdam,
        'r_id' => $radif,
        's_id' => $semat,
        'u_id' => $unit,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $user = DB::table('users')->insertGetId([
        'n_code' => '9900009999',
        'password' => Hash::make('pre-existing'),
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $membership = DB::table('user_units')->insertGetId([
        'user_id' => $user,
        'unit_id' => $unit,
        'role' => 'staff',
        'is_primary' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return [
        'tahsils' => $tahsil,
        'estekhdams' => $estekhdam,
        'radifs' => $radif,
        'semats' => $semat,
        'units' => $unit,
        'persons' => $person,
        'users' => $user,
        'user_units' => $membership,
    ];
}

/**
 * @param  array<string, mixed>  $manifest
 */
function cleanupCommandAssertManifestResourcesExist(array $manifest, bool $exists): void
{
    foreach ($manifest['resources'] as $resource) {
        $table = ContractFixtureManifestValidator::RESOURCE_TYPES[$resource['type']];
        expect(DB::table($table)->where('id', (int) $resource['id'])->exists())
            ->toBe($exists, "Expected {$resource['type']}:{$resource['id']} in {$table} to exist=".($exists ? 'true' : 'false'));
    }
}

beforeEach(function () {
    $this->cleanupStorage = sys_get_temp_dir().'/contract-cleanup-command-'.bin2hex(random_bytes(8));
    $this->cleanupRunStorage = $this->cleanupStorage.'/runs';

    config([
        'app.env' => 'testing',
        'verify.test_database' => 'h_dashboard_test',
        'verify.contract_fixture_path' => $this->cleanupRunStorage,
    ]);
    cleanupCommandBindResolver();
});

afterEach(function () {
    cleanupCommandRemoveDirectory($this->cleanupStorage);
});

it('performs a read-only dry-run by default, deletes only exact manifest rows on confirmation, and is idempotent', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $run = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $otherRun = cleanupCommandPrepareRun($registry, 'B', '9900000202');
    $preExisting = cleanupCommandSeedPreExistingRows();

    $manifestPath = $this->cleanupRunStorage.'/'.$run['run_id'].'/manifest.json';
    $manifestBeforeDryRun = (string) file_get_contents($manifestPath);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup dry-run completed; no database changes were made.')
        ->expectsOutputToContain('Run status: prepared')
        ->expectsOutputToContain('Resources in manifest: 9')
        ->expectsOutputToContain('Planned deletion order (9):')
        ->expectsOutputToContain('Dry-run only. No database or manifest changes were made.')
        ->assertExitCode(0);

    expect((string) file_get_contents($manifestPath))->toBe($manifestBeforeDryRun)
        ->and(cleanupCommandWriteQueries($queries))->toBe([]);

    cleanupCommandAssertManifestResourcesExist($run['manifest'], true);
    cleanupCommandAssertManifestResourcesExist($otherRun['manifest'], true);
    foreach ($preExisting as $table => $id) {
        expect(DB::table($table)->where('id', $id)->exists())->toBeTrue();
    }

    $queries = [];
    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup completed.')
        ->expectsOutputToContain('Previous status: prepared')
        ->expectsOutputToContain('Run status: cleaned')
        ->expectsOutputToContain('Deleted resources: 9')
        ->assertExitCode(0);

    $deleteQueries = cleanupCommandDeleteQueries($queries);
    expect($deleteQueries)->toHaveCount(9);

    $expected = [];
    foreach ($run['manifest']['resources'] as $resource) {
        $table = ContractFixtureManifestValidator::RESOURCE_TYPES[$resource['type']];
        $expected[] = $table.'|'.$resource['id'];
    }
    sort($expected);
    expect(collect($deleteQueries)->map(static fn (array $delete): string => $delete['table'].'|'.$delete['id'])->sort()->values()->all())
        ->toBe($expected);

    $childUnitId = (string) $run['aliases']['UNIT_CHILD_A']['id'];
    $rootUnitId = (string) $run['aliases']['UNIT_ROOT_A']['id'];
    $deletionKeys = array_map(
        static fn (array $delete): string => $delete['table'].'|'.$delete['id'],
        $deleteQueries,
    );
    expect(array_search('units|'.$childUnitId, $deletionKeys, true))
        ->toBeLessThan(array_search('units|'.$rootUnitId, $deletionKeys, true));

    cleanupCommandAssertManifestResourcesExist($run['manifest'], false);
    cleanupCommandAssertManifestResourcesExist($otherRun['manifest'], true);
    foreach ($preExisting as $table => $id) {
        expect(DB::table($table)->where('id', $id)->exists())->toBeTrue();
    }

    $cleaned = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    expect($cleaned['status'])->toBe('cleaned')
        ->and($cleaned['resources'])->toHaveCount(9)
        ->and($cleaned['cleanup']['attempts'])->toBe(1)
        ->and($cleaned['cleanup']['planned_count'])->toBe(9)
        ->and($cleaned['cleanup']['deleted_count'])->toBe(9)
        ->and($cleaned['cleanup']['completed_at'])->toBeString();
    expect((string) file_get_contents($manifestPath))->not->toContain('password');

    $cleanedManifest = (string) file_get_contents($manifestPath);
    $queries = [];
    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup already completed; no database changes were made.')
        ->expectsOutputToContain('Run status: cleaned')
        ->assertExitCode(0);

    expect(cleanupCommandWriteQueries($queries))->toBe([])
        ->and((string) file_get_contents($manifestPath))->toBe($cleanedManifest);
    cleanupCommandAssertManifestResourcesExist($otherRun['manifest'], true);
    foreach ($preExisting as $table => $id) {
        expect(DB::table($table)->where('id', $id)->exists())->toBeTrue();
    }
});

it('rejects missing confirmation, non-testing environment, non-PostgreSQL driver and disallowed database without writes', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $run = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    $this->artisan('contract-fixtures:cleanup', ['runId' => $run['run_id']])
        ->expectsOutputToContain('Explicit --confirm-test-environment confirmation is required.')
        ->assertExitCode(1);

    config(['app.env' => 'local']);
    $this->artisan('contract-fixtures:cleanup', ['runId' => $run['run_id'], '--confirm-test-environment' => true])
        ->expectsOutputToContain('only allowed when APP_ENV is exactly testing')
        ->assertExitCode(1);
    config(['app.env' => 'testing']);

    cleanupCommandBindResolver(driver: 'sqlite');
    $this->artisan('contract-fixtures:cleanup', ['runId' => $run['run_id'], '--confirm-test-environment' => true])
        ->expectsOutputToContain('require the pgsql test database driver')
        ->assertExitCode(1);

    cleanupCommandBindResolver(database: 'h_dashboard');
    $this->artisan('contract-fixtures:cleanup', ['runId' => $run['run_id'], '--confirm-test-environment' => true])
        ->expectsOutputToContain('Unsafe database [h_dashboard]')
        ->assertExitCode(1);

    cleanupCommandBindResolver();
    expect(cleanupCommandWriteQueries($queries))->toBe([]);

    cleanupCommandAssertManifestResourcesExist($run['manifest'], true);
    expect((new RunRegistry($this->cleanupRunStorage))->get($run['run_id'])['status'])->toBe('prepared');
});

it('rejects a live connection that points at another PostgreSQL server without deleting or rewriting anything', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $run = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $manifestPath = $this->cleanupRunStorage.'/'.$run['run_id'].'/manifest.json';
    $manifestBefore = (string) file_get_contents($manifestPath);

    $connectionConfig = config('database.connections.pgsql');
    $resolved = new ResolvedTestDatabase(
        driver: (string) $connectionConfig['driver'],
        database: (string) $connectionConfig['database'],
        host: (string) $connectionConfig['host'],
        port: (int) $connectionConfig['port'],
        username: (string) $connectionConfig['username'],
        password: (string) ($connectionConfig['password'] ?? ''),
    );

    $server = EphemeralPostgresServer::shared();
    $server->ensureDatabase($resolved->database, $resolved->username, $resolved->password);
    $foreignPdo = $server->connection($resolved->database, $resolved->username, $resolved->password);

    $originalConfig = config('database');
    $queries = [];

    try {
        config([
            'database.connections.contract_foreign_server' => $connectionConfig,
            'database.default' => 'contract_foreign_server',
        ]);

        $connection = DB::connection('contract_foreign_server');
        $connection->setPdo($foreignPdo);

        DB::listen(function ($query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });

        $this->artisan('contract-fixtures:cleanup', [
            'runId' => $run['run_id'],
            '--confirm-test-environment' => true,
            '--confirm-cleanup' => true,
        ])
            ->expectsOutputToContain('(server')
            ->assertExitCode(1);
    } finally {
        DB::purge('contract_foreign_server');
        config(['database' => $originalConfig]);
    }

    expect(cleanupCommandWriteQueries($queries))->toBe([])
        ->and((string) file_get_contents($manifestPath))->toBe($manifestBefore);
    cleanupCommandAssertManifestResourcesExist($run['manifest'], true);
    expect($registry->get($run['run_id'])['status'])->toBe('prepared');
});

it('rejects an unknown Run ID, corrupt manifest, unsupported resource type and ambiguous failed manifest without writes', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $unknownRunId = str_repeat('f', 32);

    $corrupt = $registry->create();
    file_put_contents($this->cleanupRunStorage.'/'.$corrupt['run_id'].'/manifest.json', '{"schema_version":1,');

    $run = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $manifestPath = $this->cleanupRunStorage.'/'.$run['run_id'].'/manifest.json';
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    $manifest['resources'][0]['type'] = 'ticket';
    file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));

    $ambiguousRun = cleanupCommandPrepareRun($registry, 'B', '9900000202');
    $ambiguousPath = $this->cleanupRunStorage.'/'.$ambiguousRun['run_id'].'/manifest.json';
    $ambiguous = json_decode((string) file_get_contents($ambiguousPath), true, 512, JSON_THROW_ON_ERROR);
    $ambiguous['status'] = 'failed';
    $ambiguous['failure_stage'] = 'before_commit';
    file_put_contents($ambiguousPath, json_encode($ambiguous, JSON_THROW_ON_ERROR));

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $unknownRunId,
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract-fixture run manifest was not found.')
        ->assertExitCode(1);

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => '../outside',
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Invalid contract-fixture run ID.')
        ->assertExitCode(1);

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $corrupt['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('invalid JSON')
        ->assertExitCode(1);

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract-fixture run manifest validation failed')
        ->assertExitCode(1);
    cleanupCommandAssertManifestResourcesExist($run['manifest'], true);

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $ambiguousRun['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('must not claim remaining resources')
        ->assertExitCode(1);
    cleanupCommandAssertManifestResourcesExist($ambiguousRun['manifest'], true);

    expect(cleanupCommandWriteQueries($queries))->toBe([]);
});

it('stops before any delete when out-of-run rows reference fixture resources', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $run = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $accountId = (int) $run['aliases']['U_A']['id'];
    $unitId = (int) $run['aliases']['UNIT_ROOT_A']['id'];

    $notificationId = (string) Str::uuid();
    DB::table('notifications')->insert([
        'id' => $notificationId,
        'user_id' => $accountId,
        'type' => 'ticket_created',
        'title' => 'External notification',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $todoId = DB::table('todos')->insertGetId([
        'title' => 'External todo',
        'start_at' => now(),
        'unit_id' => $unitId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('External rows reference fixture resources from this Run; refusing to delete any resource.')
        ->expectsOutputToContain('notifications')
        ->expectsOutputToContain('todos')
        ->assertExitCode(1);

    expect(cleanupCommandWriteQueries($queries))->toBe([])
        ->and(DB::table('notifications')->where('id', $notificationId)->exists())->toBeTrue()
        ->and(DB::table('todos')->where('id', $todoId)->exists())->toBeTrue();
    cleanupCommandAssertManifestResourcesExist($run['manifest'], true);
    expect($registry->get($run['run_id'])['status'])->toBe('prepared');

    DB::table('notifications')->where('id', $notificationId)->delete();
    DB::table('todos')->where('id', $todoId)->delete();

    $queries = [];
    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup completed.')
        ->assertExitCode(0);

    cleanupCommandAssertManifestResourcesExist($run['manifest'], false);
    expect($registry->get($run['run_id'])['status'])->toBe('cleaned');
});

it('rolls back mid-delete failures into a recoverable cleanup_failed status and allows retry', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $run = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $manifestPath = $this->cleanupRunStorage.'/'.$run['run_id'].'/manifest.json';

    $injector = static function (string $stage, ?array $resource = null): void {
        static $deleteCalls = 0;
        if ($stage === 'before_delete') {
            $deleteCalls++;
            if ($deleteCalls === 2) {
                throw new RuntimeException('injected cleanup failure');
            }
        }
    };
    app()->instance(ContractFixtureCleanup::class, new ContractFixtureCleanup($registry, failureInjector: $injector));

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup failed at stage [before_delete]')
        ->assertExitCode(1);

    $failed = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    expect($failed['status'])->toBe('cleanup_failed')
        ->and($failed['cleanup']['attempts'])->toBe(1)
        ->and($failed['cleanup']['last_failure_stage'])->toBe('before_delete')
        ->and($failed['cleanup']['deleted_count'])->toBe(0);
    cleanupCommandAssertManifestResourcesExist($run['manifest'], true);

    app()->forgetInstance(ContractFixtureCleanup::class);
    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup completed.')
        ->expectsOutputToContain('Run status: cleaned')
        ->assertExitCode(0);

    $cleaned = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    expect($cleaned['status'])->toBe('cleaned')
        ->and($cleaned['cleanup']['attempts'])->toBe(2)
        ->and($cleaned['cleanup']['deleted_count'])->toBe(9)
        ->and($cleaned['cleanup']['last_failure_stage'])->toBe('before_delete');
    cleanupCommandAssertManifestResourcesExist($run['manifest'], false);
});

it('keeps an after-commit manifest-finalization failure detectable and finalizes safely on rerun', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $run = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $manifestPath = $this->cleanupRunStorage.'/'.$run['run_id'].'/manifest.json';

    $injector = static function (string $stage, ?array $resource = null): void {
        if ($stage === 'after_commit') {
            throw new RuntimeException('injected finalization failure');
        }
    };
    app()->instance(ContractFixtureCleanup::class, new ContractFixtureCleanup($registry, failureInjector: $injector));

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Cleanup database deletions committed, but Run manifest finalization did not complete; rerun cleanup to finalize safely.')
        ->assertExitCode(1);

    $interrupted = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    expect($interrupted['status'])->toBe('cleaning')
        ->and($interrupted['cleanup']['last_failure_stage'])->toBe('after_commit');
    cleanupCommandAssertManifestResourcesExist($run['manifest'], false);

    app()->forgetInstance(ContractFixtureCleanup::class);
    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup completed.')
        ->expectsOutputToContain('Run status: cleaned')
        ->expectsOutputToContain('Resources already absent: 9')
        ->assertExitCode(0);

    $cleaned = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    expect($cleaned['status'])->toBe('cleaned')
        ->and($cleaned['cleanup']['deleted_count'])->toBe(9)
        ->and($cleaned['cleanup']['completed_at'])->toBeString();
    cleanupCommandAssertManifestResourcesExist($run['manifest'], false);
});

it('cleans provably committed failed runs and no-op rolled-back failed runs', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);

    $committedRunId = null;
    try {
        [$fixture, $overlay] = cleanupCommandFixtureArrays('C', '9900000203');
        (new IdentityOrganizationFixtureBuilder($registry, static function (string $stage): void {
            if ($stage === 'after_commit') {
                throw new RuntimeException('injected after-commit build failure');
            }
        }))->prepare($fixture, $overlay);
    } catch (ContractFixtureBuildException $exception) {
        $committedRunId = $exception->runId;
    }
    expect($committedRunId)->toBeString();
    $committedManifest = $registry->get((string) $committedRunId);
    expect($committedManifest['status'])->toBe('failed')
        ->and($committedManifest['failure_stage'])->toBe('after_commit')
        ->and($committedManifest['resources'])->toHaveCount(9);

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => (string) $committedRunId,
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup completed.')
        ->assertExitCode(0);
    cleanupCommandAssertManifestResourcesExist($committedManifest, false);
    expect($registry->get((string) $committedRunId)['status'])->toBe('cleaned');

    $rolledBackRunId = null;
    try {
        [$fixture, $overlay] = cleanupCommandFixtureArrays('D', '9900000204');
        (new IdentityOrganizationFixtureBuilder($registry, static function (string $stage): void {
            if ($stage === 'before_commit') {
                throw new RuntimeException('injected before-commit build failure');
            }
        }))->prepare($fixture, $overlay);
    } catch (ContractFixtureBuildException $exception) {
        $rolledBackRunId = $exception->runId;
    }
    expect($rolledBackRunId)->toBeString();
    $rolledBackManifest = $registry->get((string) $rolledBackRunId);
    expect($rolledBackManifest['status'])->toBe('failed')
        ->and($rolledBackManifest['failure_stage'])->toBe('before_commit')
        ->and($rolledBackManifest['resources'])->toBe([]);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });
    $this->artisan('contract-fixtures:cleanup', [
        'runId' => (string) $rolledBackRunId,
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup completed.')
        ->expectsOutputToContain('Deleted resources: 0')
        ->assertExitCode(0);

    expect(cleanupCommandWriteQueries($queries))->toBe([]);
    expect($registry->get((string) $rolledBackRunId)['status'])->toBe('cleaned');
    expect(DB::table('users')->where('n_code', '9900000203')->exists())->toBeFalse();
});

it('rejects an ambiguous partial database state before any delete', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $run = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $membershipId = (int) $run['aliases']['M_A']['id'];
    DB::table('user_units')->where('id', $membershipId)->delete();

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $run['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('ambiguous resource presence')
        ->assertExitCode(1);

    expect(cleanupCommandWriteQueries($queries))->toBe([]);
    expect($registry->get($run['run_id'])['status'])->toBe('prepared');
    expect(DB::table('users')->where('id', (int) $run['aliases']['U_A']['id'])->exists())->toBeTrue();
});

it('controls concurrent cleanup of one Run while independent Runs proceed', function () {
    $registry = new RunRegistry($this->cleanupRunStorage);
    $firstRun = cleanupCommandPrepareRun($registry, 'A', '9900000201');
    $secondRun = cleanupCommandPrepareRun($registry, 'B', '9900000202');

    $registry->withCleanupLock($firstRun['run_id'], function () use ($firstRun, $secondRun): void {
        $this->artisan('contract-fixtures:cleanup', [
            'runId' => $firstRun['run_id'],
            '--confirm-test-environment' => true,
            '--confirm-cleanup' => true,
        ])
            ->expectsOutputToContain('Another cleanup is already in progress for this Run.')
            ->assertExitCode(1);

        $this->artisan('contract-fixtures:cleanup', [
            'runId' => $secondRun['run_id'],
            '--confirm-test-environment' => true,
            '--confirm-cleanup' => true,
        ])
            ->expectsOutputToContain('Contract fixture cleanup completed.')
            ->assertExitCode(0);
    });

    cleanupCommandAssertManifestResourcesExist($firstRun['manifest'], true);
    cleanupCommandAssertManifestResourcesExist($secondRun['manifest'], false);
    expect($registry->get($firstRun['run_id'])['status'])->toBe('prepared')
        ->and($registry->get($secondRun['run_id'])['status'])->toBe('cleaned');

    $this->artisan('contract-fixtures:cleanup', [
        'runId' => $firstRun['run_id'],
        '--confirm-test-environment' => true,
        '--confirm-cleanup' => true,
    ])
        ->expectsOutputToContain('Contract fixture cleanup completed.')
        ->assertExitCode(0);
    cleanupCommandAssertManifestResourcesExist($firstRun['manifest'], false);
});

/**
 * @param  list<array{sql: string, bindings: array<int, mixed>}>  $queries
 * @return list<array{sql: string, bindings: array<int, mixed>}>
 */
function cleanupCommandWriteQueries(array $queries): array
{
    return array_values(array_filter(
        $queries,
        static fn (array $query): bool => preg_match('/\A\s*(insert|update|delete|create|alter|drop|truncate)\b/i', $query['sql']) === 1,
    ));
}

/**
 * @param  list<array{sql: string, bindings: array<int, mixed>}>  $queries
 * @return list<array{table: string, id: string}>
 */
function cleanupCommandDeleteQueries(array $queries): array
{
    $deletes = [];
    foreach ($queries as $query) {
        if (preg_match('/\A\s*delete\s+from\s+"?([a-z_]+)"?\s+where\s+"?id"?\s*=\s*\?\s*\z/i', $query['sql'], $matches) !== 1) {
            continue;
        }

        $deletes[] = [
            'table' => strtolower($matches[1]),
            'id' => (string) ($query['bindings'][0] ?? ''),
        ];
    }

    return $deletes;
}
