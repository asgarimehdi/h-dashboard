<?php

use App\Support\ContractFixtures\EnvironmentGuard;
use App\Support\Testing\ResolvedTestDatabase;

function fixtureTestDatabase(
    string $database = 'h_dashboard_test',
    string $driver = 'pgsql',
): ResolvedTestDatabase {
    return new ResolvedTestDatabase(
        driver: $driver,
        database: $database,
        host: '127.0.0.1',
        port: 5432,
        username: 'test',
        password: 'not-printed',
    );
}

beforeEach(function () {
    $this->guard = new EnvironmentGuard;
});

it('allows the explicitly confirmed testing environment and exact test database', function () {
    expect(fn () => $this->guard->assertSafe(
        'testing',
        fixtureTestDatabase(),
        'h_dashboard_test',
        true,
    ))->not->toThrow(Throwable::class);
});

it('rejects missing explicit confirmation', function () {
    expect(fn () => $this->guard->assertSafe(
        'testing',
        fixtureTestDatabase(),
        'h_dashboard_test',
        false,
    ))->toThrow(RuntimeException::class, 'confirmation is required');
});

it('rejects every environment other than exact testing', function (string $environment) {
    expect(fn () => $this->guard->assertSafe(
        $environment,
        fixtureTestDatabase(),
        'h_dashboard_test',
        true,
    ))->toThrow(RuntimeException::class, 'only allowed');
})->with(['local', 'staging', 'production', 'Testing']);

it('rejects a non postgres driver', function () {
    expect(fn () => $this->guard->assertSafe(
        'testing',
        fixtureTestDatabase(driver: 'sqlite'),
        'h_dashboard_test',
        true,
    ))->toThrow(RuntimeException::class, 'pgsql');
});

it('rejects database names outside the exact allowlist', function (string $database) {
    expect(fn () => $this->guard->assertSafe(
        'testing',
        fixtureTestDatabase(database: $database),
        'h_dashboard_test',
        true,
    ))->toThrow(RuntimeException::class, 'Unsafe database');
})->with([
    'h_dashboard',
    'h_dashboard_test_backup',
    'my_h_dashboard_test',
    'h_dashboard_test_test_x',
    '',
]);

it('allows the documented numeric PHPUnit parallel worker suffix', function () {
    expect(fn () => $this->guard->assertSafe(
        'testing',
        fixtureTestDatabase(database: 'h_dashboard_test_test_3'),
        'h_dashboard_test',
        true,
    ))->not->toThrow(Throwable::class);
});

it('rejects an empty configured test database name', function () {
    expect(fn () => $this->guard->assertSafe(
        'testing',
        fixtureTestDatabase(),
        '',
        true,
    ))->toThrow(RuntimeException::class, 'not configured');
});
