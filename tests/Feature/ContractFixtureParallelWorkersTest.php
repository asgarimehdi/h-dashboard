<?php

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

function parallelWorkerFixtureFiles(string $directory, int $worker, string $accountAlias, string $nCode): array
{
    if (! is_dir($directory)) {
        mkdir($directory, 0700, true);
    }

    $unit = 'UNIT_WORKER_'.$worker;
    $membership = 'M_WORKER_'.$worker;

    $fixture = [
        'schema_version' => '1.0.0',
        'suite' => 'h-dashboard-contract-tests',
        'fixture_set' => 'core-mvp',
        'clock' => '2026-12-14T10:00:00Z',
        'aliases' => [
            'accounts' => [
                [
                    'alias' => $accountAlias,
                    'state' => 'active',
                    'memberships' => [$membership],
                    'roles' => [],
                    'direct_permissions' => [],
                    'grants' => [],
                ],
            ],
            'units' => [
                ['alias' => $unit, 'parent' => null, 'active' => true],
            ],
            'memberships' => [
                [
                    'alias' => $membership,
                    'account' => $accountAlias,
                    'unit' => $unit,
                    'primary' => true,
                    'valid_from' => null,
                    'valid_until' => null,
                ],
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
            'tahsils' => [['alias' => 'TAHSIL_'.$worker, 'name' => 'Worker '.$worker.' Education']],
            'estekhdams' => [['alias' => 'ESTEKHDAM_'.$worker, 'name' => 'Worker '.$worker.' Employment']],
            'radifs' => [['alias' => 'RADIF_'.$worker, 'name' => 'Worker '.$worker.' Grade']],
            'semats' => [['alias' => 'SEMAT_'.$worker, 'name' => 'Worker '.$worker.' Position']],
        ],
        'accounts' => [
            [
                'account' => $accountAlias,
                'n_code' => $nCode,
                'f_name' => 'Worker',
                'l_name' => 'Account '.$worker,
                'tahsil' => 'TAHSIL_'.$worker,
                'estekhdam' => 'ESTEKHDAM_'.$worker,
                'radif' => 'RADIF_'.$worker,
                'semat' => 'SEMAT_'.$worker,
                'person_unit' => $unit,
            ],
        ],
    ];

    $profile = [
        'schema_version' => '1.0.0',
        'adapter' => 'laravel-current-core',
        'profile' => 'identity-organization-v1',
        'included_accounts' => [$accountAlias],
        'excluded_accounts' => [],
        'included_units' => [$unit],
        'excluded_units' => [],
        'included_memberships' => [$membership],
        'excluded_memberships' => [],
        'ignored_collections' => [
            'roles' => 'IAM is outside this test slice.',
            'grants' => 'Domain grants are outside this test slice.',
            'records' => 'Records are outside this test slice.',
            'workflow_definitions' => 'Workflow is outside this test slice.',
            'delegations' => 'Delegation is outside this test slice.',
        ],
        'ignored_account_fields' => [
            'roles' => 'IAM is outside this test slice.',
            'direct_permissions' => 'IAM is outside this test slice.',
            'grants' => 'Domain grants are outside this test slice.',
        ],
        'ignored_membership_fields' => [
            'valid_from' => 'The current pivot has no validity start column.',
            'valid_until' => 'The current pivot has no validity end column.',
        ],
    ];

    $paths = [
        'fixture' => $directory.'/fixture.json',
        'overlay' => $directory.'/overlay.json',
        'profile' => $directory.'/profile.json',
    ];
    file_put_contents($paths['fixture'], json_encode($fixture, JSON_THROW_ON_ERROR));
    file_put_contents($paths['overlay'], json_encode($overlay, JSON_THROW_ON_ERROR));
    file_put_contents($paths['profile'], json_encode($profile, JSON_THROW_ON_ERROR));

    return $paths;
}

function removeParallelWorkerDirectory(string $path): void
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

function parallelWorkerMaintenanceConnection(): PDO
{
    $connection = config('database.connections.pgsql');

    return new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=postgres',
            (string) $connection['host'],
            (string) ($connection['port'] ?? 5432),
        ),
        (string) $connection['username'],
        (string) $connection['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function parallelWorkerDatabaseExists(PDO $maintenance, string $database): bool
{
    $statement = $maintenance->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
    $statement->execute(['name' => $database]);

    return $statement->fetchColumn() !== false;
}

function parallelWorkerEnvironment(string $database): array
{
    $connection = config('database.connections.pgsql');

    return [
        'APP_ENV' => 'testing',
        'APP_KEY' => (string) config('app.key'),
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => (string) $connection['host'],
        'DB_PORT' => (string) ($connection['port'] ?? 5432),
        'DB_DATABASE' => $database,
        'DB_USERNAME' => (string) $connection['username'],
        'DB_PASSWORD' => (string) $connection['password'],
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'LOG_CHANNEL' => 'errorlog',
        'VERIFY_TEST_DATABASE' => (string) config('verify.test_database', 'h_dashboard_test'),
    ];
}

function parallelWorkerQuery(string $database, string $sql, array $bindings = []): array
{
    $connection = config('database.connections.pgsql');
    $pdo = new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            (string) $connection['host'],
            (string) ($connection['port'] ?? 5432),
            $database,
        ),
        (string) $connection['username'],
        (string) $connection['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );

    $statement = $pdo->prepare($sql);
    $statement->execute($bindings);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

it('runs concurrent builders against separate worker databases with isolated manifests', function () {
    $baseDatabase = (string) config('verify.test_database', 'h_dashboard_test');
    if (preg_match('/\A[A-Za-z0-9_]+\z/', $baseDatabase) !== 1) {
        $this->fail('Configured test database name contains characters that cannot be used in a worker suffix.');
    }

    $maintenance = parallelWorkerMaintenanceConnection();
    do {
        $suffix = random_int(100000, 900000);
        $workerOneDatabase = $baseDatabase.'_test_'.$suffix;
        $workerTwoDatabase = $baseDatabase.'_test_'.($suffix + 1);
    } while (
        parallelWorkerDatabaseExists($maintenance, $workerOneDatabase)
        || parallelWorkerDatabaseExists($maintenance, $workerTwoDatabase)
    );

    $workspace = sys_get_temp_dir().'/contract-parallel-workers-'.bin2hex(random_bytes(8));
    $runsRoot = storage_path('framework/testing/contract-runs');
    $createdRunDirectories = [];
    $createdDatabases = [];

    try {
        $maintenance->exec('CREATE DATABASE "'.$workerOneDatabase.'"');
        $createdDatabases[] = $workerOneDatabase;
        $maintenance->exec('CREATE DATABASE "'.$workerTwoDatabase.'"');
        $createdDatabases[] = $workerTwoDatabase;

        $inputsOne = parallelWorkerFixtureFiles($workspace.'/worker-1', 1, 'U_WORKER_1', '8810000001');
        $inputsTwo = parallelWorkerFixtureFiles($workspace.'/worker-2', 2, 'U_WORKER_2', '8820000002');
        $envOne = parallelWorkerEnvironment($workerOneDatabase);
        $envTwo = parallelWorkerEnvironment($workerTwoDatabase);

        $migrateOne = Process::env($envOne)->path(base_path())->timeout(120)
            ->start([PHP_BINARY, 'artisan', 'migrate', '--force', '--no-interaction']);
        $migrateTwo = Process::env($envTwo)->path(base_path())->timeout(120)
            ->start([PHP_BINARY, 'artisan', 'migrate', '--force', '--no-interaction']);

        $migrateOneResult = $migrateOne->wait();
        $migrateTwoResult = $migrateTwo->wait();
        $this->assertSame(0, $migrateOneResult->exitCode(), 'Worker 1 migration failed: '.$migrateOneResult->errorOutput().$migrateOneResult->output());
        $this->assertSame(0, $migrateTwoResult->exitCode(), 'Worker 2 migration failed: '.$migrateTwoResult->errorOutput().$migrateTwoResult->output());

        $prepareArgs = function (array $inputs): array {
            return [
                PHP_BINARY,
                'artisan',
                'contract-fixtures:prepare',
                '--fixture='.$inputs['fixture'],
                '--laravel-overlay='.$inputs['overlay'],
                '--capability-profile='.$inputs['profile'],
                '--confirm-test-environment',
            ];
        };

        $prepareOne = Process::env($envOne)->path(base_path())->timeout(60)->start($prepareArgs($inputsOne));
        $prepareTwo = Process::env($envTwo)->path(base_path())->timeout(60)->start($prepareArgs($inputsTwo));

        $prepareOneResult = $prepareOne->wait();
        $prepareTwoResult = $prepareTwo->wait();
        $this->assertSame(0, $prepareOneResult->exitCode(), 'Worker 1 prepare failed: '.$prepareOneResult->errorOutput().$prepareOneResult->output());
        $this->assertSame(0, $prepareTwoResult->exitCode(), 'Worker 2 prepare failed: '.$prepareTwoResult->errorOutput().$prepareTwoResult->output());

        $runIdOne = preg_match('/Run ID: ([a-f0-9]{32})/', $prepareOneResult->output(), $matchesOne) === 1 ? $matchesOne[1] : null;
        $runIdTwo = preg_match('/Run ID: ([a-f0-9]{32})/', $prepareTwoResult->output(), $matchesTwo) === 1 ? $matchesTwo[1] : null;
        expect($runIdOne)->not->toBeNull()
            ->and($runIdTwo)->not->toBeNull()
            ->and($runIdOne)->not->toBe($runIdTwo);

        $runDirectoryOne = $runsRoot.'/'.$runIdOne;
        $runDirectoryTwo = $runsRoot.'/'.$runIdTwo;
        $createdRunDirectories = [$runDirectoryOne, $runDirectoryTwo];

        $manifestOne = json_decode((string) file_get_contents($runDirectoryOne.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $manifestTwo = json_decode((string) file_get_contents($runDirectoryTwo.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);

        expect($manifestOne['status'])->toBe('prepared')
            ->and($manifestTwo['status'])->toBe('prepared')
            ->and($manifestOne['resources'])->toHaveCount(8)
            ->and($manifestTwo['resources'])->toHaveCount(8)
            ->and($manifestOne['aliases'])->toHaveCount(8)
            ->and($manifestTwo['aliases'])->toHaveCount(8)
            ->and($manifestOne['aliases'])->toHaveKey('U_WORKER_1')
            ->and($manifestOne['aliases'])->toHaveKey('P_U_WORKER_1')
            ->and($manifestOne['aliases'])->not->toHaveKey('U_WORKER_2')
            ->and($manifestTwo['aliases'])->toHaveKey('U_WORKER_2')
            ->and($manifestTwo['aliases'])->toHaveKey('P_U_WORKER_2')
            ->and($manifestTwo['aliases'])->not->toHaveKey('U_WORKER_1');

        $workerOnePersons = parallelWorkerQuery($workerOneDatabase, 'SELECT n_code FROM persons');
        $workerTwoPersons = parallelWorkerQuery($workerTwoDatabase, 'SELECT n_code FROM persons');
        expect($workerOnePersons)->toBe([['n_code' => '8810000001']])
            ->and($workerTwoPersons)->toBe([['n_code' => '8820000002']]);

        foreach ([
            [$workerOneDatabase, $manifestOne, 'U_WORKER_1', 'M_WORKER_1', 'UNIT_WORKER_1', '8810000001', '8820000002'],
            [$workerTwoDatabase, $manifestTwo, 'U_WORKER_2', 'M_WORKER_2', 'UNIT_WORKER_2', '8820000002', '8810000001'],
        ] as [$database, $manifest, $accountAlias, $membershipAlias, $unitAlias, $nCode, $otherNCode]) {
            $accounts = parallelWorkerQuery($database, 'SELECT id, n_code FROM users');
            expect($accounts)->toHaveCount(1)
                ->and($accounts[0]['n_code'])->toBe($nCode)
                ->and($accounts[0]['n_code'])->not->toBe($otherNCode)
                ->and((string) $accounts[0]['id'])->toBe($manifest['aliases'][$accountAlias]['id']);

            $persons = parallelWorkerQuery($database, 'SELECT id FROM persons');
            expect($persons)->toHaveCount(1)
                ->and((string) $persons[0]['id'])->toBe($manifest['aliases']['P_'.$accountAlias]['id'])
                ->and($manifest['aliases']['P_'.$accountAlias]['type'])->toBe('person')
                ->and($manifest['aliases'][$accountAlias]['type'])->toBe('account');

            $units = parallelWorkerQuery($database, 'SELECT id FROM units');
            expect($units)->toHaveCount(1)
                ->and((string) $units[0]['id'])->toBe($manifest['aliases'][$unitAlias]['id']);

            $memberships = parallelWorkerQuery($database, 'SELECT id, user_id, unit_id, is_primary FROM user_units');
            expect($memberships)->toHaveCount(1)
                ->and((string) $memberships[0]['id'])->toBe($manifest['aliases'][$membershipAlias]['id'])
                ->and((string) $memberships[0]['user_id'])->toBe($manifest['aliases'][$accountAlias]['id'])
                ->and((string) $memberships[0]['unit_id'])->toBe($manifest['aliases'][$unitAlias]['id']);
            expect((bool) $memberships[0]['is_primary'])->toBeTrue();

            foreach (['tahsils', 'estekhdams', 'radifs', 'semats'] as $lookupTable) {
                expect(parallelWorkerQuery($database, 'SELECT id FROM '.$lookupTable))->toHaveCount(1);
            }
        }

        $cleanupArgs = static fn (string $runId): array => [
            PHP_BINARY,
            'artisan',
            'contract-fixtures:cleanup',
            $runId,
            '--confirm-test-environment',
            '--confirm-cleanup',
        ];

        $cleanupOne = Process::env($envOne)->path(base_path())->timeout(60)->start($cleanupArgs((string) $runIdOne));
        $cleanupTwo = Process::env($envTwo)->path(base_path())->timeout(60)->start($cleanupArgs((string) $runIdTwo));

        $cleanupOneResult = $cleanupOne->wait();
        $cleanupTwoResult = $cleanupTwo->wait();
        $this->assertSame(0, $cleanupOneResult->exitCode(), 'Worker 1 cleanup failed: '.$cleanupOneResult->errorOutput().$cleanupOneResult->output());
        $this->assertSame(0, $cleanupTwoResult->exitCode(), 'Worker 2 cleanup failed: '.$cleanupTwoResult->errorOutput().$cleanupTwoResult->output());

        foreach ([[$workerOneDatabase, $runIdOne], [$workerTwoDatabase, $runIdTwo]] as [$database, $runId]) {
            $cleanedManifest = json_decode((string) file_get_contents($runsRoot.'/'.$runId.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            expect($cleanedManifest['status'])->toBe('cleaned')
                ->and($cleanedManifest['cleanup']['deleted_count'])->toBe(8);

            foreach (['tahsils', 'estekhdams', 'radifs', 'semats', 'units', 'persons', 'users', 'user_units'] as $table) {
                expect(parallelWorkerQuery($database, 'SELECT id FROM '.$table))->toHaveCount(0);
            }
        }
    } finally {
        foreach ($createdRunDirectories as $directory) {
            removeParallelWorkerDirectory($directory);
        }
        removeParallelWorkerDirectory($workspace);

        try {
            $maintenance = parallelWorkerMaintenanceConnection();
            foreach ($createdDatabases as $database) {
                $maintenance->exec('DROP DATABASE IF EXISTS "'.$database.'" WITH (FORCE)');
            }
        } catch (Throwable) {
            // Cleanup must not hide the actual test result.
        }
    }
});
