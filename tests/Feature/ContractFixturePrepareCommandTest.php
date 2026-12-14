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

beforeEach(function () {
    config([
        'app.env' => 'testing',
        'verify.test_database' => 'h_dashboard_test',
    ]);
});

it('passes only with explicit confirmation and the dedicated PostgreSQL test database', function () {
    bindContractFixtureResolver();

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutput('Environment is safe for contract-fixture preparation.')
        ->assertExitCode(0);
});

it('rejects a missing explicit confirmation', function () {
    bindContractFixtureResolver();

    $this->artisan('contract-fixtures:prepare')
        ->expectsOutputToContain('Explicit --confirm-test-environment confirmation is required.')
        ->assertExitCode(1);
});

it('rejects a non-testing application environment', function () {
    config(['app.env' => 'local']);
    bindContractFixtureResolver();

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('only allowed when APP_ENV is exactly testing')
        ->assertExitCode(1);
});

it('rejects a non-PostgreSQL driver', function () {
    bindContractFixtureResolver(driver: 'sqlite');

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('require the pgsql test database driver')
        ->assertExitCode(1);
});

it('rejects a database outside the configured test database allowlist', function () {
    bindContractFixtureResolver(database: 'h_dashboard');

    $this->artisan('contract-fixtures:prepare', ['--confirm-test-environment' => true])
        ->expectsOutputToContain('Unsafe database [h_dashboard]')
        ->assertExitCode(1);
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
});
