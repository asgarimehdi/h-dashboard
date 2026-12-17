<?php

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2324 — a login racing a `users` restore could mint a token while the
 * restore revoked the pre-restore accounts, leaving a live token bound to the
 * replaced numeric id.
 *
 * The restore runs in the parent's real transaction and is paused right after
 * the restored `users` row has been written (uncommitted). A REAL login request
 * in a child process verifies the pre-restore credentials from the committed
 * row, then must block on the row lock the restore holds (proved through
 * `pg_blocking_pids`, not a sleep). After the restore commits, the locked
 * re-check sees the replaced account and answers 401; no token exists for the
 * id.
 *
 * Like `ApiLoginConcurrencyTest`, the class opts out of `RefreshDatabase`'s
 * wrapping transaction so a second session/process can see committed rows;
 * cleanup is explicit.
 */
class BackupRestoreLoginRaceTest extends TestCase
{
    use InteractsWithBackupFiles;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    public function test_a_login_racing_a_users_restore_is_blocked_and_leaves_no_token_for_the_replaced_id(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $this->seedLookupTables();

        $unit = Unit::create(['name' => 'واحد تست انحصار بازگردانی']);
        $personA = Person::factory()->create(['n_code' => '1111111111', 'u_id' => $unit->id]);
        $personB = Person::factory()->create(['n_code' => '2222222222', 'u_id' => $unit->id]);

        $user = User::factory()->create([
            'id' => 7391,
            'n_code' => '1111111111',
            'password' => Hash::make('password'),
        ]);
        $oldToken = $user->createToken('flutter-app', ['tickets:read']);
        $this->resyncSequence('users');

        // The file replaces account 7391 with the OTHER person (n_code B).
        $archive = app(BackupService::class)->exportTable('users');
        $rows = $this->backupZipJson($archive->path, 'users.json');

        foreach ($rows as &$row) {
            if ((int) $row['id'] === 7391) {
                $row['n_code'] = '2222222222';
            }
        }
        unset($row);

        $replacement = $this->backupMakeZip(
            storage_path('app/private/backup/users-replaced-'.Str::random(8).'.zip'),
            ['users.json' => json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]
        );

        $dir = storage_path('framework/testing/restore-login-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $go = $dir.'/go';
        $process = null;

        try {
            $process = $this->startLoginChild('1111111111', $dir.'/pid', $dir.'/ready', $go);
            $this->awaitFile($dir.'/ready', 'login child barrier');

            $parentPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            $childPid = (int) file_get_contents($dir.'/pid');

            $paused = false;
            $blocked = false;

            DB::listen(function ($query) use (&$paused, &$blocked, $go, $childPid, $parentPid): void {
                if ($paused) {
                    return;
                }

                $sql = strtolower(ltrim($query->sql));

                // Pause after the restore revoked the tokens and finished its
                // users delete, BEFORE the replacement row is upserted: the
                // transaction is open with its table locks held, so a racing
                // login that verified the old credentials reaches its token
                // INSERT and must block on `personal_access_tokens`.
                if (! str_starts_with($sql, 'delete from "users"')) {
                    return;
                }

                $paused = true;
                touch($go);

                $deadline = microtime(true) + 30;

                while (true) {
                    if ($this->childIsBlockedBy($childPid, $parentPid)) {
                        $blocked = true;
                        break;
                    }

                    if (is_file($go.'.done')) {
                        break;
                    }

                    if (microtime(true) > $deadline) {
                        $this->fail('The racing login never reached the token mint or blocked on the restore transaction.');
                    }

                    usleep(5_000);
                }

                // With the fix the login is blocked; wait for its short
                // lock_timeout to roll it back so the restore's own upsert
                // does not deadlock against a row lock the login still holds.
                $deadline = microtime(true) + 10;

                while (! is_file($go.'.done') && microtime(true) <= $deadline) {
                    usleep(5_000);
                }
            });

            $result = app(RestoreService::class)->restoreArchive($replacement, 'users');

            expect($paused)->toBeTrue('The restore must reach the users delete before the race window.');
            expect($blocked)->toBeTrue('The racing login token mint must block on the restore table lock.');
            expect($result->tables)->toBe(['users']);

            $login = $process->wait();
            $process = null;

            $this->assertSame(0, $login->exitCode(), 'Login child failed: '.$login->errorOutput());

            $parts = explode("\n", trim($login->output()), 2);
            $status = (int) ($parts[0] ?? 0);
            $body = $parts[1] ?? '';

            $this->assertNotSame(200, $status, 'The blocked login must not mint a token: '.$body);

            // No token for the replaced id: the pre-existing token was revoked
            // by the restore and the racing login never minted one.
            expect(DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->where('tokenable_id', 7391)
                ->count())->toBe(0);
            expect(DB::table('users')->where('id', 7391)->value('n_code'))->toBe('2222222222');

            $this->app['auth']->forgetGuards();
            $this->withHeader('Authorization', "Bearer {$oldToken->plainTextToken}")
                ->getJson('/api/user')
                ->assertUnauthorized();
        } finally {
            $process?->stop(1);

            DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->where('tokenable_id', 7391)
                ->delete();
            DB::table('users')->where('id', 7391)->delete();
            DB::table('persons')->whereIn('n_code', ['1111111111', '2222222222'])->delete();

            if (! DB::table('persons')->where('u_id', $unit->id)->exists()) {
                DB::table('units')->where('id', $unit->id)->delete();
            }

            foreach ($emptyLookupTables as $table) {
                DB::table($table)->delete();
            }

            @unlink($replacement);

            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * A real HTTP `/api/login` request in a child process, held at a barrier
     * until the parent's restore opens the race window.
     */
    private function startLoginChild(string $nCode, string $pidFile, string $ready, string $go): InvokedProcess
    {
        $code = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Fail fast when the restore's table lock blocks the mint: without it the
// login would wait until PostgreSQL resolves the deadlock with the restore.
Illuminate\Support\Facades\DB::statement("SET lock_timeout = '1500ms'");

$pid = (int) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;
file_put_contents($argv[3], (string) $pid);

touch($argv[4]);

$deadline = microtime(true) + 30;
while (! is_file($argv[5]) && microtime(true) < $deadline) {
    usleep(20_000);
}
if (! is_file($argv[5])) {
    fwrite(STDERR, 'go marker timeout');

    exit(3);
}

$request = Illuminate\Http\Request::create(
    '/api/login',
    'POST',
    ['n_code' => $argv[2], 'password' => 'password'],
    [], [],
    ['HTTP_ACCEPT' => 'application/json'],
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode()."\n".$response->getContent();
$kernel->terminate($request, $response);

touch($argv[5].'.done');
PHP;

        $connection = config('database.connections.pgsql');

        return ProcessFacade::env([
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ])
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $code, base_path(), $nCode, $pidFile, $ready, $go]);
    }

    /**
     * Is the child backend waiting on a lock held by the restore's backend?
     */
    private function childIsBlockedBy(int $childPid, int $parentPid): bool
    {
        $row = DB::selectOne(
            'SELECT CAST(? AS integer) = ANY(pg_blocking_pids(CAST(? AS integer))) AS blocked',
            [$parentPid, $childPid],
        );

        return (bool) ($row->blocked ?? false);
    }

    private function awaitFile(string $path, string $label): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for {$label} ({$path}).");
            }

            usleep(20_000);
        }
    }
}
