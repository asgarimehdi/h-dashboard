<?php

use App\Support\ContractFixtures\DatabaseConnectionPreflight;
use App\Support\Testing\ResolvedTestDatabase;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\EphemeralPostgresServer;
use Tests\TestCase;

uses(TestCase::class);

/*
 * These tests drive a real second PostgreSQL server started on 127.0.0.1. The
 * live Laravel connection is deliberately redirected to that server while the
 * resolved target (and the Laravel configuration) still point at the authorized
 * test server — exactly the "already-established PDO" threat the preflight must
 * reject. Identity is validated against the servers' own reports, so these tests
 * compare real clusters rather than mocking PDO.
 */

function liveServerIdentityResolvedTarget(): ResolvedTestDatabase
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

function liveServerIdentityForeignConnection(ResolvedTestDatabase $resolved): PDO
{
    $server = EphemeralPostgresServer::shared();
    $server->ensureDatabase($resolved->database, $resolved->username, $resolved->password);

    return $server->connection($resolved->database, $resolved->username, $resolved->password);
}

/**
 * Run the preflight against a live connection that has been pointed at another
 * real PostgreSQL server while the configuration still names the resolved one.
 *
 * @param  array<string, mixed>  $configOverrides
 * @param  callable(Connection): void  $swapPdo
 * @return array{exception: RuntimeException|null, transaction_level: int, events: list<string>}
 */
function liveServerIdentityProbe(ResolvedTestDatabase $resolved, array $configOverrides, callable $swapPdo): array
{
    $originalConfig = config('database');
    $events = [];

    try {
        $configuration = array_merge(config('database.connections.pgsql'), $configOverrides);

        config([
            'app.env' => 'testing',
            'verify.test_database' => $resolved->database,
            'database.connections.contract_foreign_server' => $configuration,
            'database.default' => 'contract_foreign_server',
        ]);

        $connection = DB::connection('contract_foreign_server');
        $swapPdo($connection);

        DB::listen(function ($query) use (&$events): void {
            $events[] = $query->sql;
        });
        Event::listen(TransactionBeginning::class, function () use (&$events): void {
            $events[] = 'transaction-beginning';
        });

        $exception = null;

        try {
            app(DatabaseConnectionPreflight::class)->assertMatches($resolved);
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        return [
            'exception' => $exception,
            'transaction_level' => $connection->transactionLevel(),
            'events' => $events,
        ];
    } finally {
        DB::purge('contract_foreign_server');
        config(['database' => $originalConfig]);
    }
}

/**
 * @param  list<string>  $events
 * @return list<string>
 */
function liveServerIdentityWriteStatements(array $events): array
{
    return array_values(array_filter(
        $events,
        static fn (string $event): bool => preg_match('/\A\s*(insert|update|delete|create|alter|drop|truncate)\b/i', $event) === 1,
    ));
}

it('accepts the authorized PostgreSQL server through an independent identity connection', function () {
    $resolved = liveServerIdentityResolvedTarget();

    expect(fn () => app(DatabaseConnectionPreflight::class)->assertMatches($resolved))
        ->not->toThrow(Throwable::class);
});

it('rejects a live connection that points at a different PostgreSQL server with the same database and role', function () {
    $resolved = liveServerIdentityResolvedTarget();
    $foreignPdo = liveServerIdentityForeignConnection($resolved);

    // The foreign server really presents the same database name and role, so
    // only the server identity can distinguish it from the authorized target.
    expect($foreignPdo->query('SELECT current_database()')->fetchColumn())->toBe($resolved->database)
        ->and($foreignPdo->query('SELECT current_user')->fetchColumn())->toBe($resolved->username);

    $result = liveServerIdentityProbe($resolved, [], function (Connection $connection) use ($foreignPdo): void {
        $connection->setPdo($foreignPdo);
    });

    expect($result['exception'])->toBeInstanceOf(RuntimeException::class)
        ->and($result['exception']?->getMessage())->toContain('(server')
        ->and($result['transaction_level'])->toBe(0)
        ->and(liveServerIdentityWriteStatements($result['events']))->toBe([])
        ->and($result['events'])->not->toContain('transaction-beginning');
});

it('rejects a resolved server port that the live connection is not using', function () {
    $base = liveServerIdentityResolvedTarget();
    $server = EphemeralPostgresServer::shared();
    $server->ensureDatabase($base->database, $base->username, $base->password);

    $resolved = new ResolvedTestDatabase(
        driver: $base->driver,
        database: $base->database,
        host: $base->host,
        port: $server->port(),
        username: $base->username,
        password: $base->password,
    );

    // The resolved target (and the configuration) name a different server port
    // that really serves the same database, while the live PDO stays on the
    // authorized server. Only the live server's own report can detect this.
    $result = liveServerIdentityProbe(
        $resolved,
        ['port' => $server->port()],
        function (Connection $connection): void {
            $connection->setPdo(DB::connection('pgsql')->getPdo());
        },
    );

    expect($result['exception'])->toBeInstanceOf(RuntimeException::class)
        ->and($result['exception']?->getMessage())->toContain('(server')
        ->and($result['transaction_level'])->toBe(0);
});

it('fails closed when the authoritative server identity cannot be established', function () {
    $base = liveServerIdentityResolvedTarget();
    $unreachablePort = 1;

    $resolved = new ResolvedTestDatabase(
        driver: $base->driver,
        database: $base->database,
        host: $base->host,
        port: $unreachablePort,
        username: $base->username,
        password: $base->password,
    );

    $result = liveServerIdentityProbe(
        $resolved,
        ['port' => $unreachablePort],
        function (Connection $connection): void {
            $connection->setPdo(DB::connection('pgsql')->getPdo());
        },
    );

    expect($result['exception'])->toBeInstanceOf(RuntimeException::class)
        ->and($result['exception']?->getMessage())->toContain('could not be verified')
        ->and($result['transaction_level'])->toBe(0);
});
