<?php

use App\Support\ContractFixtures\IdentityOrganizationFixtureBuilder;
use App\Support\ContractFixtures\RunRegistry;
use App\Support\Testing\TestDatabaseResolver;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function bindContractFixtureResolverForCommand(
    ?string $database = null,
    string $driver = 'pgsql',
): void {
    $connection = config('database.connections.'.config('database.default'));

    app()->instance(TestDatabaseResolver::class, new TestDatabaseResolver(
        sys_get_temp_dir().'/contract-fixture-no-phpunit-config',
        [
            'DB_CONNECTION' => $driver,
            'DB_DATABASE' => $database ?? (string) $connection['database'],
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_USERNAME' => (string) $connection['username'],
            // The preflight opens its own connection to the resolved target, so
            // the resolver must expose the credential that actually works.
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
        ],
    ));
}

function featureContractFixtureInputs(string $root, bool $unsupported = false, bool $invalidOverlay = false, bool $invalidFixture = false): array
{
    $inputDirectory = $root.'/inputs';
    if (! is_dir($inputDirectory)) {
        mkdir($inputDirectory, 0700, true);
    }

    $fixture = [
        'schema_version' => '1.0.0',
        'suite' => 'h-dashboard-contract-tests',
        'fixture_set' => 'core-mvp',
        'clock' => '2026-12-14T10:00:00Z',
        'aliases' => [
            'accounts' => [
                ['alias' => 'U_A', 'state' => 'active', 'memberships' => ['M_A'], 'roles' => [], 'grants' => []],
            ],
            'units' => [
                ['alias' => 'UNIT_ROOT', 'parent' => null, 'active' => true],
            ],
            'memberships' => [
                ['alias' => 'M_A', 'account' => 'U_A', 'unit' => 'UNIT_ROOT', 'primary' => true,
                    'valid_from' => null, 'valid_until' => null],
            ],
            'roles' => [],
            'grants' => [],
            'records' => [],
            'workflow_definitions' => [],
            'delegations' => [],
        ],
    ];

    if ($invalidFixture) {
        $fixture['aliases']['memberships'][0]['account'] = 'U_MISSING';
    }

    if ($unsupported) {
        $fixture['aliases']['grants'][] = [
            'alias' => 'G_A',
            'account' => 'U_A',
            'permission' => 'record.read',
            'scope' => ['type' => 'global'],
            'valid_from' => null,
            'valid_until' => null,
        ];
    }

    $overlay = [
        'schema_version' => '1.0.0',
        'adapter' => 'laravel-current-core',
        'lookups' => [
            'tahsils' => [['alias' => 'TAHSIL_TEST', 'name' => 'Contract Test Education']],
            'estekhdams' => [['alias' => 'ESTEKHDAM_TEST', 'name' => 'Contract Test Employment']],
            'radifs' => [['alias' => 'RADIF_TEST', 'name' => 'Contract Test Grade']],
            'semats' => [['alias' => 'SEMAT_TEST', 'name' => 'Contract Test Position']],
        ],
        'accounts' => [[
            'account' => 'U_A',
            'n_code' => '9900000001',
            'f_name' => 'Contract',
            'l_name' => 'User A',
            'tahsil' => $invalidOverlay ? 'MISSING' : 'TAHSIL_TEST',
            'estekhdam' => 'ESTEKHDAM_TEST',
            'radif' => 'RADIF_TEST',
            'semat' => 'SEMAT_TEST',
            'person_unit' => 'UNIT_ROOT',
        ]],
    ];

    $profile = [
        'schema_version' => '1.0.0',
        'adapter' => 'laravel-current-core',
        'profile' => 'identity-organization-v1',
        'included_accounts' => ['U_A'],
        'excluded_accounts' => [],
        'included_units' => ['UNIT_ROOT'],
        'excluded_units' => [],
        'included_memberships' => ['M_A'],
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

    $fixturePath = $inputDirectory.'/fixture.json';
    $overlayPath = $inputDirectory.'/laravel-overlay.json';
    $profilePath = $inputDirectory.'/capability-profile.json';
    file_put_contents($fixturePath, json_encode($fixture, JSON_THROW_ON_ERROR));
    file_put_contents($overlayPath, json_encode($overlay, JSON_THROW_ON_ERROR));
    file_put_contents($profilePath, json_encode($profile, JSON_THROW_ON_ERROR));

    return [
        '--fixture' => $fixturePath,
        '--laravel-overlay' => $overlayPath,
        '--capability-profile' => $profilePath,
    ];
}

function contractFixtureRunDirectoriesForCommand(string $path): array
{
    if (! is_dir($path)) {
        return [];
    }

    return array_values(array_filter(glob($path.'/*') ?: [], 'is_dir'));
}

function removeContractFixtureCommandDirectory(string $path): void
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

beforeEach(function () {
    $this->fixtureStorage = sys_get_temp_dir().'/contract-fixture-command-'.bin2hex(random_bytes(8));
    $this->runStorage = $this->fixtureStorage.'/runs';

    config([
        'app.env' => 'testing',
        'verify.test_database' => 'h_dashboard_test',
        'verify.contract_fixture_path' => $this->runStorage,
    ]);
});

afterEach(function () {
    removeContractFixtureCommandDirectory($this->fixtureStorage);
});

it('creates a run only after fixture and Laravel overlay validation succeed', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage);

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->expectsOutput('Contract fixtures prepared in isolated run.')
        ->expectsOutput('Capability profile: identity-organization-v1')
        ->expectsOutput('Run status: prepared')
        ->expectsOutputToContain('Run ID:')
        ->expectsOutputToContain('Created resources: 8')
        ->expectsOutputToContain('Created aliases: 8')
        ->assertExitCode(0);

    $runs = contractFixtureRunDirectoriesForCommand($this->runStorage);
    expect($runs)->toHaveCount(1)
        ->and(is_file($runs[0].'/manifest.json'))->toBeTrue();

    $manifest = json_decode(file_get_contents($runs[0].'/manifest.json'), true);
    expect($manifest['status'])->toBe('prepared')
        ->and($manifest['resources'])->toHaveCount(8)
        ->and($manifest['aliases'])->toHaveCount(8);
    expect(DB::table('tahsils')->count())->toBe(1)
        ->and(DB::table('estekhdams')->count())->toBe(1)
        ->and(DB::table('radifs')->count())->toBe(1)
        ->and(DB::table('semats')->count())->toBe(1)
        ->and(DB::table('units')->count())->toBe(1)
        ->and(DB::table('persons')->count())->toBe(1)
        ->and(DB::table('users')->count())->toBe(1)
        ->and(DB::table('user_units')->count())->toBe(1);
});

it('rejects a missing explicit confirmation without creating a run', function () {
    bindContractFixtureResolverForCommand();

    $this->artisan('contract-fixtures:prepare')
        ->expectsOutputToContain('Explicit --confirm-test-environment confirmation is required.')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
});

it('rejects a non-testing application environment without creating a run', function () {
    config(['app.env' => 'local']);
    bindContractFixtureResolverForCommand();

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('only allowed when APP_ENV is exactly testing')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
});

it('rejects a non-PostgreSQL driver without creating a run', function () {
    bindContractFixtureResolverForCommand(driver: 'sqlite');

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('require the pgsql test database driver')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
});

it('rejects a database outside the configured test database allowlist without creating a run', function () {
    bindContractFixtureResolverForCommand(database: 'h_dashboard');

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('Unsafe database [h_dashboard]')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
});

it('allows an unsupported collection only when the profile explicitly excludes it', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage, unsupported: true);

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->expectsOutput('Contract fixtures prepared in isolated run.')
        ->expectsOutput('Run status: prepared')
        ->assertExitCode(0);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toHaveCount(1);
    expect(DB::table('users')->count())->toBe(1)
        ->and(DB::table('user_units')->count())->toBe(1);
});

it('rejects a non-empty unsupported collection without an explicit profile exclusion', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage, unsupported: true);
    $profile = json_decode(file_get_contents($options['--capability-profile']), true);
    unset($profile['ignored_collections']['grants']);
    file_put_contents($options['--capability-profile'], json_encode($profile, JSON_THROW_ON_ERROR));

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->expectsOutputToContain('Capability profile validation failed')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
});

it('rejects an invalid Laravel overlay before creating a run', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage, invalidOverlay: true);

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->expectsOutputToContain('Laravel overlay validation failed')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
});

it('builds fixture rows in the dedicated test database through the prepare command', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage);
    $connection = config('database.connections.'.config('database.default'));

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->expectsOutputToContain(sprintf(
            'Resolved target: pgsql://%s@%s:%s/%s',
            (string) $connection['username'],
            (string) $connection['host'],
            (string) $connection['port'],
            (string) $connection['database'],
        ))
        ->assertExitCode(0);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toHaveCount(1);
    expect(DB::table('persons')->where('n_code', '9900000001')->exists())->toBeTrue();
    $user = DB::table('users')->where('n_code', '9900000001')->first();
    expect($user)->not->toBeNull();
    expect(DB::table('user_units')->where('user_id', (int) $user->id)->where('is_primary', true)->count())->toBe(1);
});

it('performs no database writes when the guard or input validation rejects inputs', function (string $case, string $message) {
    config(['app.env' => 'testing']);
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage);
    $confirmation = ['--confirm-test-environment' => true];

    match ($case) {
        'missing_confirmation' => $confirmation = [],
        'environment' => config(['app.env' => 'local']),
        'driver' => bindContractFixtureResolverForCommand(driver: 'sqlite'),
        'database' => bindContractFixtureResolverForCommand(database: 'h_dashboard'),
        'fixture' => $options = featureContractFixtureInputs($this->fixtureStorage, invalidFixture: true),
        'overlay' => $options = featureContractFixtureInputs($this->fixtureStorage, invalidOverlay: true),
        'profile' => (function () use ($options): void {
            $profile = json_decode(file_get_contents($options['--capability-profile']), true);
            $profile['included_accounts'] = [];
            file_put_contents($options['--capability-profile'], json_encode($profile, JSON_THROW_ON_ERROR));
        })(),
        'unsupported_without_exclusion' => (function () use (&$options): void {
            $options = featureContractFixtureInputs($this->fixtureStorage, unsupported: true);
            $profile = json_decode(file_get_contents($options['--capability-profile']), true);
            unset($profile['ignored_collections']['grants']);
            file_put_contents($options['--capability-profile'], json_encode($profile, JSON_THROW_ON_ERROR));
        })(),
        default => throw new InvalidArgumentException("Unknown command rejection case [{$case}]."),
    };

    $this->artisan('contract-fixtures:prepare', $options + $confirmation)
        ->expectsOutputToContain($message)
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
    foreach (['tahsils', 'estekhdams', 'radifs', 'semats', 'units', 'persons', 'users', 'user_units'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
})->with([
    'missing confirmation' => ['missing_confirmation', 'Explicit --confirm-test-environment confirmation is required.'],
    'wrong environment' => ['environment', 'only allowed when APP_ENV is exactly testing'],
    'wrong driver' => ['driver', 'require the pgsql test database driver'],
    'wrong database' => ['database', 'Unsafe database [h_dashboard]'],
    'invalid fixture' => ['fixture', 'Contract fixture validation failed'],
    'invalid overlay' => ['overlay', 'Laravel overlay validation failed'],
    'unclassified profile alias' => ['profile', 'Capability profile validation failed'],
    'unsupported collection without exclusion' => ['unsupported_without_exclusion', 'Capability profile validation failed'],
]);

it('reports an injected build failure and leaves no claimed rows or manifest records', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage);
    $registry = new RunRegistry($this->runStorage);
    app()->instance(
        IdentityOrganizationFixtureBuilder::class,
        new IdentityOrganizationFixtureBuilder(
            $registry,
            static function (string $stage): void {
                if ($stage === 'before_commit') {
                    throw new RuntimeException('command injected failure');
                }
            },
        ),
    );

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->expectsOutputToContain('Contract fixture build failed at stage [before_commit]')
        ->expectsOutputToContain('Failed Run ID:')
        ->assertExitCode(1);

    $runs = contractFixtureRunDirectoriesForCommand($this->runStorage);
    expect($runs)->toHaveCount(1);
    $manifest = json_decode(file_get_contents($runs[0].'/manifest.json'), true);
    expect($manifest['status'])->toBe('failed')
        ->and($manifest['failure_stage'])->toBe('before_commit')
        ->and($manifest['resources'])->toBe([])
        ->and($manifest['aliases'])->toBe([]);
    expect(DB::table('users')->count())->toBe(0)
        ->and(DB::table('persons')->count())->toBe(0)
        ->and(DB::table('units')->count())->toBe(0)
        ->and(DB::table('user_units')->count())->toBe(0);
});

function contractFixtureCommandMaintenanceConnection(): PDO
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

it('rejects before any write when phpunit.xml resolves the test database but Laravel is configured for another database', function () {
    $maintenance = contractFixtureCommandMaintenanceConnection();
    do {
        $disallowedDatabase = 'h_dashboard_contract_disallowed_'.bin2hex(random_bytes(4));
    } while ((function () use ($maintenance, $disallowedDatabase): bool {
        $statement = $maintenance->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
        $statement->execute(['name' => $disallowedDatabase]);

        return $statement->fetchColumn() !== false;
    })());

    $connection = config('database.connections.pgsql');
    $originalDatabase = (string) $connection['database'];
    $password = (string) ($connection['password'] ?? '');

    $maintenance->exec('CREATE DATABASE "'.$disallowedDatabase.'"');

    $disallowedPdo = new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            (string) $connection['host'],
            (string) ($connection['port'] ?? 5432),
            $disallowedDatabase,
        ),
        (string) $connection['username'],
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );

    try {
        $disallowedPdo->exec('CREATE TABLE persons (id bigserial primary key, n_code varchar(10))');
        $disallowedPdo->exec('CREATE TABLE users (id bigserial primary key, n_code varchar(10))');
        $disallowedPdo = null;

        // The real phpunit.xml resolves h_dashboard_test, while the runtime
        // Laravel default connection below points at the disallowed database.
        app()->instance(TestDatabaseResolver::class, new TestDatabaseResolver(base_path(), []));
        config([
            'app.env' => 'testing',
            'verify.test_database' => 'h_dashboard_test',
            'database.connections.pgsql.database' => $disallowedDatabase,
        ]);

        $options = featureContractFixtureInputs($this->fixtureStorage);
        $events = [];
        DB::listen(function ($query) use (&$events): void {
            $events[] = $query->sql;
        });
        Event::listen(TransactionBeginning::class, function () use (&$events): void {
            $events[] = 'transaction-beginning';
        });

        $secretForAssertion = $password !== '' ? $password : 'contract-fixture-secret-that-must-not-leak';

        $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
            ->expectsOutputToContain('does not match the resolved test database (database)')
            ->doesntExpectOutputToContain($disallowedDatabase)
            ->doesntExpectOutputToContain($secretForAssertion)
            ->assertExitCode(1);

        expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([])
            ->and($events)->toBe([]);

        $activeSessions = $maintenance->prepare('SELECT count(*) FROM pg_stat_activity WHERE datname = :name AND pid <> pg_backend_pid()');
        $activeSessions->execute(['name' => $disallowedDatabase]);
        expect((int) $activeSessions->fetchColumn())->toBe(0);

        $disallowedPdo = new PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                (string) $connection['host'],
                (string) ($connection['port'] ?? 5432),
                $disallowedDatabase,
            ),
            (string) $connection['username'],
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        expect((int) $disallowedPdo->query('SELECT count(*) FROM persons')->fetchColumn())->toBe(0)
            ->and((int) $disallowedPdo->query('SELECT count(*) FROM users')->fetchColumn())->toBe(0);
    } finally {
        $disallowedPdo = null;
        config(['database.connections.pgsql.database' => $originalDatabase]);
        $maintenance->exec('DROP DATABASE IF EXISTS "'.$disallowedDatabase.'" WITH (FORCE)');
    }
});

it('rejects invalid shared fixture references before creating a run', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage, invalidFixture: true);

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->expectsOutputToContain('Contract fixture validation failed')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
});

it('rejects aliases that the capability profile neither includes nor excludes', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage);
    $profile = json_decode(file_get_contents($options['--capability-profile']), true);
    $profile['included_accounts'] = [];
    file_put_contents($options['--capability-profile'], json_encode($profile, JSON_THROW_ON_ERROR));

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->expectsOutputToContain('Capability profile validation failed')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toBe([]);
});
