<?php

use App\Support\Testing\TestDatabaseResolver;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

function bindContractFixtureResolver(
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

function contractFixtureRunDirectories(string $path): array
{
    if (! is_dir($path)) {
        return [];
    }

    return array_values(array_filter(glob($path.'/*') ?: [], 'is_dir'));
}

function removeContractFixtureTestDirectory(string $path): void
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

    config([
        'app.env' => 'testing',
        'verify.test_database' => 'h_dashboard_test',
        'verify.contract_fixture_path' => $this->fixtureStorage,
    ]);
});

afterEach(function () {
    removeContractFixtureTestDirectory($this->fixtureStorage);
});

it('creates a unique local run manifest only after explicit confirmation and safe database validation', function () {
    bindContractFixtureResolver();

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutput('Contract-fixture run created.')
        ->expectsOutputToContain('Run ID:')
        ->expectsOutputToContain('Filesystem manifest only')
        ->assertExitCode(0);

    $runs = contractFixtureRunDirectories($this->fixtureStorage);

    expect($runs)->toHaveCount(1)
        ->and(is_file($runs[0].'/manifest.json'))->toBeTrue();

    $manifest = json_decode(file_get_contents($runs[0].'/manifest.json'), true);

    expect($manifest['status'])->toBe('preparing')
        ->and($manifest['resources'])->toBe([])
        ->and($manifest['aliases'])->toBe([]);
});

it('rejects a missing explicit confirmation without creating a run', function () {
    bindContractFixtureResolver();

    $this->artisan('contract-fixtures:prepare')
        ->expectsOutputToContain('Explicit --confirm-test-environment confirmation is required.')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectories($this->fixtureStorage))->toBe([]);
});

it('rejects a non-testing application environment without creating a run', function () {
    config(['app.env' => 'local']);
    bindContractFixtureResolver();

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('only allowed when APP_ENV is exactly testing')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectories($this->fixtureStorage))->toBe([]);
});

it('rejects a non-PostgreSQL driver without creating a run', function () {
    bindContractFixtureResolver(driver: 'sqlite');

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('require the pgsql test database driver')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectories($this->fixtureStorage))->toBe([]);
});

it('rejects a database outside the configured test database allowlist without creating a run', function () {
    bindContractFixtureResolver(database: 'h_dashboard');

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('Unsafe database [h_dashboard]')
        ->assertExitCode(1);

    expect(contractFixtureRunDirectories($this->fixtureStorage))->toBe([]);
});

it('does not open a database connection or execute database mutations', function () {
    bindContractFixtureResolver();

    DB::shouldReceive('connection')->never();
    DB::shouldReceive('statement')->never();
    DB::shouldReceive('insert')->never();
    DB::shouldReceive('update')->never();
    DB::shouldReceive('delete')->never();

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->assertExitCode(0);

    expect(contractFixtureRunDirectories($this->fixtureStorage))->toHaveCount(1);
});
