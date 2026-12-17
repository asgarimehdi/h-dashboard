<?php

use App\Exceptions\RestoreInProgressException;
use App\Models\Person;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2324 — a restore used to run with no exclusion against concurrent
 * writers, logins or a second restore. These tests use a REAL second database
 * connection (a probe on the same PostgreSQL server) that contends with the
 * restore transaction's advisory lock and table locks; nothing is mocked.
 *
 * The probe connection is a separate backend, so it only sees locks the
 * restore actually holds in the database. `lock_timeout` turns "blocked" into
 * a deterministic SQLSTATE 55P03 instead of a sleep-based guess.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

/**
 * A second, independent PostgreSQL session to the same test database.
 */
function backupExclusionProbe(): Connection
{
    config(['database.connections.pgsql_probe' => config('database.connections.pgsql')]);
    DB::purge('pgsql_probe');

    return DB::connection('pgsql_probe');
}

/**
 * A short lock_timeout, so a blocked statement fails deterministically.
 */
function backupExclusionArmLockTimeout(Connection $probe, string $timeout = '300ms'): void
{
    $probe->statement("SET lock_timeout = '{$timeout}'");
}

/**
 * Run a probe statement that must be blocked by the restore's lock and report
 * the SQLSTATE (55P03 = lock_not_available) instead of waiting forever.
 *
 * @param  callable(Connection): mixed  $statement
 */
function backupExclusionAttemptBlocked(Connection $probe, callable $statement): ?string
{
    if (DB::connection()->getDriverName() !== 'pgsql') {
        test()->markTestSkipped('PostgreSQL lock semantics are required for this test.');
    }

    backupExclusionArmLockTimeout($probe);

    try {
        $statement($probe);
    } catch (QueryException $e) {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }

    return null;
}

/**
 * Register a one-shot callback after the restore's `LOCK TABLE` statement has
 * been executed (the transaction is open and holds every table lock).
 *
 * @param  callable(Connection): void  $callback
 */
function backupExclusionWhenRestoreLocks(callable $callback, Connection $probe): void
{
    $default = DB::getDefaultConnection();
    $armed = true;

    DB::listen(function ($query) use (&$armed, $callback, $probe, $default): void {
        if (! $armed || $query->connection->getName() !== $default) {
            return;
        }

        if (! str_starts_with(strtolower(ltrim($query->sql)), 'lock table')) {
            return;
        }

        $armed = false;
        $callback($probe);
    });
}

test('a second concurrent per-table restore is refused cleanly instead of colliding mid-replace', function () {
    $person = Person::factory()->create(['n_code' => '1234567890']);
    User::factory()->create(['id' => 9101, 'n_code' => $person->n_code]);

    $archive = app(BackupService::class)->exportTable('users');
    $rows = $this->backupZipJson($archive->path, 'users.json');

    // A row written after the archive: a refused restore must leave it alone.
    $latePerson = Person::factory()->create(['n_code' => '0987654321']);
    User::factory()->create(['id' => 9103, 'n_code' => $latePerson->n_code]);

    $probe = backupExclusionProbe();

    try {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $probe->beginTransaction();
            $probe->selectOne('SELECT pg_advisory_xact_lock(?) AS held', [RestoreService::RESTORE_LOCK_KEY]);

            try {
                expect(fn () => app(RestoreService::class)->restoreArchive($archive->path, 'users'))
                    ->toThrow(RestoreInProgressException::class, 'بازگردانی دیگری');
            } finally {
                $probe->rollBack();
            }
        }

        // Nothing was changed by the refused attempt.
        expect(DB::table('users')->where('id', 9103)->count())->toBe(1);

        // Once the lock is free the same restore succeeds.
        $result = app(RestoreService::class)->restoreArchive($archive->path, 'users');

        expect($result->tables)->toBe(['users']);
        expect($result->rowCount)->toBe(count($rows));
        expect(DB::table('users')->where('id', 9103)->count())->toBe(0);
        expect(DB::table('users')->where('id', 9101)->count())->toBe(1);
    } finally {
        if ($probe->transactionLevel() > 0) {
            $probe->rollBack();
        }

        DB::purge('pgsql_probe');
    }
});

test('a second concurrent full restore is refused cleanly instead of colliding mid-replace', function () {
    $person = Person::factory()->create(['n_code' => '1234567890']);
    User::factory()->create(['id' => 9201, 'n_code' => $person->n_code]);

    $archive = app(BackupService::class)->exportAll();

    // A row written after the archive: a refused restore must leave it alone.
    $latePerson = Person::factory()->create(['n_code' => '0987654321']);
    User::factory()->create(['id' => 9203, 'n_code' => $latePerson->n_code]);

    $probe = backupExclusionProbe();

    try {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $probe->beginTransaction();
            $probe->selectOne('SELECT pg_advisory_xact_lock(?) AS held', [RestoreService::RESTORE_LOCK_KEY]);

            try {
                expect(fn () => app(RestoreService::class)->restoreArchive($archive->path))
                    ->toThrow(RestoreInProgressException::class, 'بازگردانی دیگری');
            } finally {
                $probe->rollBack();
            }
        }

        expect(DB::table('users')->where('id', 9203)->count())->toBe(1);

        $result = app(RestoreService::class)->restoreArchive($archive->path);

        expect($result->full)->toBeTrue();
        expect(DB::table('users')->where('id', 9203)->count())->toBe(0);
        expect(DB::table('users')->where('id', 9201)->count())->toBe(1);
    } finally {
        if ($probe->transactionLevel() > 0) {
            $probe->rollBack();
        }

        DB::purge('pgsql_probe');
    }
});

test('a concurrent insert during a full restore is blocked by the restore table lock', function () {
    $person = Person::factory()->create(['n_code' => '1234567890']);
    User::factory()->create(['id' => 9301, 'n_code' => $person->n_code]);

    $archive = app(BackupService::class)->exportAll();

    // The test transaction never wrote `zabbix_devices`, so the probe's
    // INSERT conflicts ONLY with the restore's SHARE ROW EXCLUSIVE lock.
    $probe = backupExclusionProbe();
    $blocked = null;

    try {
        backupExclusionWhenRestoreLocks(function () use (&$blocked, $probe): void {
            $blocked = backupExclusionAttemptBlocked($probe, static function (Connection $connection): void {
                $connection->insert(
                    'INSERT INTO "zabbix_devices" ("name", "type", "created_at", "updated_at") '
                    ."VALUES ('restore-probe-row', 'network', now(), now())"
                );
            });
        }, $probe);

        $result = app(RestoreService::class)->restoreArchive($archive->path);

        expect($result->full)->toBeTrue();
        expect($blocked)->toBe('55P03', 'A concurrent insert must block on the restore table lock.');
        expect(DB::table('zabbix_devices')->where('name', 'restore-probe-row')->count())->toBe(0);
        expect(DB::table('users')->where('id', 9301)->count())->toBe(1);
    } finally {
        DB::purge('pgsql_probe');
    }
});

test('a concurrent token insert during a users restore is blocked by the restore table lock', function () {
    $person = Person::factory()->create(['n_code' => '1234567890']);
    User::factory()->create(['id' => 9401, 'n_code' => $person->n_code]);

    $archive = app(BackupService::class)->exportTable('users');

    // No token rows exist in the fixture, so the default connection holds no
    // lock on `personal_access_tokens`; the probe is blocked only by the
    // restore's lock on that table.
    $probe = backupExclusionProbe();
    $blocked = null;

    try {
        backupExclusionWhenRestoreLocks(function () use (&$blocked, $probe): void {
            $blocked = backupExclusionAttemptBlocked($probe, static function (Connection $connection): void {
                $connection->insert(
                    'INSERT INTO "personal_access_tokens" '
                    .'("tokenable_type", "tokenable_id", "name", "token", "abilities", "created_at", "updated_at") '
                    .'VALUES (\'App\\Models\\User\', 9401, \'probe\', \'probe-token\', \'["*"]\', now(), now())'
                );
            });
        }, $probe);

        $result = app(RestoreService::class)->restoreArchive($archive->path, 'users');

        expect($result->tables)->toBe(['users']);
        expect($blocked)->toBe('55P03', 'A concurrent token mint must block on the restore table lock.');
        expect(DB::table('personal_access_tokens')->count())->toBe(0);
    } finally {
        DB::purge('pgsql_probe');
    }
});
