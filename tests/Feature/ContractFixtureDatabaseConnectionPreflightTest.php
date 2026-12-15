<?php

use App\Support\ContractFixtures\DatabaseConnectionPreflight;
use App\Support\Testing\ResolvedTestDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function contractSafetyMaintenanceConnection(): PDO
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

function contractSafetyResolvedTarget(): ResolvedTestDatabase
{
    $connection = config('database.connections.pgsql');

    return new ResolvedTestDatabase(
        driver: (string) $connection['driver'],
        database: (string) $connection['database'],
        host: (string) $connection['host'],
        port: (int) $connection['port'],
        username: (string) $connection['username'],
        password: (string) ($connection['password'] ?? ''),
    );
}

beforeEach(function () {
    $this->originalDatabaseConfig = config('database');
    config([
        'app.env' => 'testing',
        'verify.test_database' => 'h_dashboard_test',
    ]);
});

afterEach(function () {
    config(['database' => $this->originalDatabaseConfig]);
});

it('accepts a real PostgreSQL connection whose live identity matches the resolved test database', function () {
    $resolved = contractSafetyResolvedTarget();
    $pdo = DB::connection()->getPdo();

    expect($pdo->query('SELECT current_database()')->fetchColumn())->toBe($resolved->database)
        ->and($pdo->query('SELECT current_user')->fetchColumn())->toBe($resolved->username);

    expect(fn () => app(DatabaseConnectionPreflight::class)->assertMatches($resolved))
        ->not->toThrow(Throwable::class);
});

it('accepts only the active Laravel parallel worker database suffix on a real PostgreSQL connection', function () {
    $maintenance = contractSafetyMaintenanceConnection();

    do {
        $token = random_int(100000, 900000);
        $workerDatabase = 'h_dashboard_test_test_'.$token;
        $statement = $maintenance->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
        $statement->execute(['name' => $workerDatabase]);
    } while ($statement->fetchColumn() !== false);

    $connection = config('database.connections.pgsql');
    $parallelConnection = $connection;
    unset($parallelConnection['url']);
    $parallelConnection['database'] = $workerDatabase;

    $originalDefault = config('database.default');
    $originalParallelTesting = $_SERVER['LARAVEL_PARALLEL_TESTING'] ?? null;
    $originalToken = $_SERVER['TEST_TOKEN'] ?? null;

    try {
        $maintenance->exec('CREATE DATABASE "'.$workerDatabase.'"');

        config([
            'database.connections.contract_parallel' => $parallelConnection,
            'database.default' => 'contract_parallel',
        ]);
        $_SERVER['LARAVEL_PARALLEL_TESTING'] = '1';
        $_SERVER['TEST_TOKEN'] = (string) $token;

        $resolved = new ResolvedTestDatabase(
            driver: 'pgsql',
            database: 'h_dashboard_test',
            host: (string) $parallelConnection['host'],
            port: (int) $parallelConnection['port'],
            username: (string) $parallelConnection['username'],
            password: (string) ($parallelConnection['password'] ?? ''),
        );
        $preflight = app(DatabaseConnectionPreflight::class);

        expect(fn () => $preflight->assertMatches($resolved))
            ->not->toThrow(Throwable::class);

        $_SERVER['TEST_TOKEN'] = (string) ($token + 1);
        expect(fn () => $preflight->assertMatches($resolved))
            ->toThrow(RuntimeException::class, '(database)');

        unset($_SERVER['LARAVEL_PARALLEL_TESTING']);
        $_SERVER['TEST_TOKEN'] = (string) $token;
        expect(fn () => $preflight->assertMatches($resolved))
            ->toThrow(RuntimeException::class, '(database)');
    } finally {
        config(['database.default' => $originalDefault]);
        DB::purge('contract_parallel');
        config(['database.connections.contract_parallel' => null]);

        if ($originalParallelTesting === null) {
            unset($_SERVER['LARAVEL_PARALLEL_TESTING']);
        } else {
            $_SERVER['LARAVEL_PARALLEL_TESTING'] = $originalParallelTesting;
        }

        if ($originalToken === null) {
            unset($_SERVER['TEST_TOKEN']);
        } else {
            $_SERVER['TEST_TOKEN'] = $originalToken;
        }

        $maintenance->exec('DROP DATABASE IF EXISTS "'.$workerDatabase.'" WITH (FORCE)');
    }
});

it('rejects a runtime PostgreSQL connection whose identity differs from the resolved test database', function (string $field, mixed $value) {
    $resolved = contractSafetyResolvedTarget();
    config(["database.connections.pgsql.{$field}" => $value]);

    expect(fn () => app(DatabaseConnectionPreflight::class)->assertMatches($resolved))
        ->toThrow(RuntimeException::class, "({$field})");
})->with([
    'different database' => ['database', 'h_dashboard'],
    'different host' => ['host', '127.0.0.2'],
    'different port' => ['port', 5433],
    'different username' => ['username', 'other_user'],
    'different driver' => ['driver', 'mysql'],
]);

it('rejects an actual default MySQL connection without opening it', function () {
    config([
        'database.connections.contract_mysql' => [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'h_dashboard_test',
            'username' => 'contract_mysql_user',
            'password' => 'mysql-secret-value',
        ],
        'database.default' => 'contract_mysql',
    ]);
    $resolved = new ResolvedTestDatabase(
        driver: 'pgsql',
        database: 'h_dashboard_test',
        host: '127.0.0.1',
        port: 5432,
        username: 'contract_mysql_user',
    );

    expect(fn () => app(DatabaseConnectionPreflight::class)->assertMatches($resolved))
        ->toThrow(RuntimeException::class, '(driver)');
});

it('fails closed when the actual default connection configuration is invalid or incomplete', function (string $case) {
    $resolved = contractSafetyResolvedTarget();

    match ($case) {
        'missing default connection' => config(['database.default' => 'contract_missing_connection']),
        'null connection config' => config(['database.connections.pgsql' => null]),
        'missing driver' => config(['database.connections.pgsql.driver' => '']),
        'missing database' => config(['database.connections.pgsql.database' => '']),
        'missing host' => config(['database.connections.pgsql.host' => '']),
        'missing port' => config(['database.connections.pgsql.port' => '']),
        'invalid port' => config(['database.connections.pgsql.port' => 'not-a-port']),
        'out of range port' => config(['database.connections.pgsql.port' => 70000]),
        'missing username' => config(['database.connections.pgsql.username' => '']),
        'malformed url' => config(['database.connections.pgsql.url' => 'http://']),
        default => throw new InvalidArgumentException("Unknown preflight invalid case [{$case}]."),
    };

    expect(fn () => app(DatabaseConnectionPreflight::class)->assertMatches($resolved))
        ->toThrow(RuntimeException::class);
})->with([
    'missing default connection',
    'null connection config',
    'missing driver',
    'missing database',
    'missing host',
    'missing port',
    'invalid port',
    'out of range port',
    'missing username',
    'malformed url',
]);

it('fails closed when the resolved test database target is incomplete or not allowed', function (string $field, mixed $value, string $message) {
    $connection = config('database.connections.pgsql');
    $resolved = new ResolvedTestDatabase(
        driver: 'pgsql',
        database: $field === 'database' ? $value : (string) $connection['database'],
        host: $field === 'host' ? $value : (string) $connection['host'],
        port: $field === 'port' ? $value : (int) $connection['port'],
        username: $field === 'username' ? $value : (string) $connection['username'],
    );

    expect(fn () => app(DatabaseConnectionPreflight::class)->assertMatches($resolved))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'missing host' => ['host', '', 'resolved test database target is incomplete'],
    'missing username' => ['username', '', 'resolved test database target is incomplete'],
    'invalid port' => ['port', 0, 'resolved test database target is incomplete'],
    'disallowed database' => ['database', 'h_dashboard', 'Unsafe database [h_dashboard]'],
]);

it('fails closed when the connection changes after a successful preflight', function () {
    $resolved = contractSafetyResolvedTarget();
    $preflight = app(DatabaseConnectionPreflight::class);

    $preflight->assertMatches($resolved);

    config(['database.connections.pgsql.database' => 'h_dashboard']);

    expect(fn () => $preflight->assertMatches($resolved))
        ->toThrow(RuntimeException::class, '(database)');
});

it('never puts connection secrets or raw values in preflight errors', function () {
    $resolved = contractSafetyResolvedTarget();
    $secret = 'preflight-secret-password-value';
    config([
        'database.connections.pgsql.database' => 'h_dashboard_private',
        'database.connections.pgsql.password' => $secret,
    ]);

    try {
        app(DatabaseConnectionPreflight::class)->assertMatches($resolved);
        $this->fail('Expected the preflight to reject the mismatched database.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())
            ->not->toContain($secret)
            ->not->toContain('h_dashboard_private');
    }
});
