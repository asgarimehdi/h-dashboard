<?php

use App\Support\Testing\TestDatabaseResolver;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

function bindContractFixtureResolverForCommand(
    string $database = 'h_dashboard_test',
    string $driver = 'pgsql',
): void {
    app()->instance(TestDatabaseResolver::class, new TestDatabaseResolver(
        sys_get_temp_dir().'/contract-fixture-no-phpunit-config',
        [
            'DB_CONNECTION' => $driver,
            'DB_DATABASE' => $database,
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_USERNAME' => 'contract_test',
            'DB_PASSWORD' => 'not-used',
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
        ->expectsOutput('Contract-fixture inputs validated and run created.')
        ->expectsOutputToContain('Run ID:')
        ->expectsOutputToContain('Filesystem manifest only')
        ->assertExitCode(0);

    $runs = contractFixtureRunDirectoriesForCommand($this->runStorage);
    expect($runs)->toHaveCount(1)
        ->and(is_file($runs[0].'/manifest.json'))->toBeTrue();

    $manifest = json_decode(file_get_contents($runs[0].'/manifest.json'), true);
    expect($manifest['status'])->toBe('preparing')
        ->and($manifest['resources'])->toBe([])
        ->and($manifest['aliases'])->toBe([]);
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
        ->expectsOutput('Contract-fixture inputs validated and run created.')
        ->assertExitCode(0);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toHaveCount(1);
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

it('does not open a database connection or execute database mutations', function () {
    bindContractFixtureResolverForCommand();
    $options = featureContractFixtureInputs($this->fixtureStorage);

    DB::shouldReceive('connection')->never();
    DB::shouldReceive('statement')->never();
    DB::shouldReceive('insert')->never();
    DB::shouldReceive('update')->never();
    DB::shouldReceive('delete')->never();

    $this->artisan('contract-fixtures:prepare', $options + ['--confirm-test-environment' => true])
        ->assertExitCode(0);

    expect(contractFixtureRunDirectoriesForCommand($this->runStorage))->toHaveCount(1);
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
