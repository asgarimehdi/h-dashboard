<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\TestCase;

/**
 * #2424: every task API write used to evaluate the caller's scope on the
 * pre-write snapshot only, then write the row (or insert into a unit) without
 * re-checking the locked row. A concurrent unit move (web edit #2345), unit
 * reparent, membership revocation or unit deletion between the snapshot and
 * the write still let the write land — or answered a raw FK violation (500).
 *
 * Each test parks the real HTTP child process on the row lock the write itself
 * takes: the parent test holds that lock in its own transaction, the child
 * blocks on it, the parent commits the scope-changing move, and only then does
 * the child wake up. On the old code the child wrote anyway; the fix re-checks
 * the fresh uncached scope on the locked row and answers the existing 403.
 *
 * The fixture is committed (the class opts out of transaction wrapping) so the
 * child connections can see it; cleanup is explicit.
 */
class TodoApiScopeLockConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private const CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$method = (string) $argv[2];
$path = (string) $argv[3];
$token = (string) $argv[4];
$payload = json_decode((string) $argv[5], true);
$payload = is_array($payload) ? $payload : [];

$request = Illuminate\Http\Request::create(
    $path,
    $method,
    $payload,
    [],
    [],
    ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json'],
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode()."\n".$response->getContent();
$kernel->terminate($request, $response);
PHP;

    private string $token = '';

    public function test_update_is_refused_when_the_row_leaves_scope_while_it_waits_for_the_lock(): void
    {
        $fixture = $this->createFixture();
        $todo = $this->createTodo($fixture, 'وظیفه ویرایش هم‌زمان');

        try {
            $response = $this->raceWrite(
                'PUT',
                "/api/todos/{$todo->id}",
                ['title' => 'عنوان رقابتی'],
                'todos',
                $todo->id,
                fn () => DB::table('todos')->where('id', $todo->id)->update([
                    'unit_id' => $fixture['foreignUnit']->id,
                ]),
            );

            $this->assertSame(403, $response['status'], $response['body']);
            $this->assertSame('Unauthorized to update this todo.', $this->messageOf($response['body']));

            $fresh = $todo->fresh();
            $this->assertNotNull($fresh);
            $this->assertSame('وظیفه ویرایش هم‌زمان', $fresh->title);
        } finally {
            $this->cleanUp($fixture, [$todo->id]);
        }
    }

    public function test_toggle_is_refused_when_the_row_leaves_scope_while_it_waits_for_the_lock(): void
    {
        $fixture = $this->createFixture();
        $todo = $this->createTodo($fixture, 'وظیفه تاگل هم‌زمان');

        try {
            $response = $this->raceWrite(
                'POST',
                "/api/todos/{$todo->id}/toggle-complete",
                [],
                'todos',
                $todo->id,
                fn () => DB::table('todos')->where('id', $todo->id)->update([
                    'unit_id' => $fixture['foreignUnit']->id,
                ]),
            );

            $this->assertSame(403, $response['status'], $response['body']);
            $this->assertSame('Unauthorized to modify this todo.', $this->messageOf($response['body']));

            $fresh = $todo->fresh();
            $this->assertNotNull($fresh);
            $this->assertFalse((bool) $fresh->is_completed);
        } finally {
            $this->cleanUp($fixture, [$todo->id]);
        }
    }

    public function test_destroy_is_refused_when_the_row_leaves_scope_while_it_waits_for_the_lock(): void
    {
        $fixture = $this->createFixture();
        $todo = $this->createTodo($fixture, 'وظیفه حذف هم‌زمان');

        try {
            $response = $this->raceWrite(
                'DELETE',
                "/api/todos/{$todo->id}",
                [],
                'todos',
                $todo->id,
                fn () => DB::table('todos')->where('id', $todo->id)->update([
                    'unit_id' => $fixture['foreignUnit']->id,
                ]),
            );

            $this->assertSame(403, $response['status'], $response['body']);
            $this->assertSame('Unauthorized to delete this todo.', $this->messageOf($response['body']));

            $this->assertNotNull($todo->fresh(), 'The out-of-scope delete must not remove the row.');
        } finally {
            $this->cleanUp($fixture, [$todo->id]);
        }
    }

    public function test_store_is_refused_when_the_destination_unit_is_deleted_while_it_waits_for_the_lock(): void
    {
        $fixture = $this->createFixture();
        $destination = $fixture['childUnit'];

        try {
            $response = $this->raceWrite(
                'POST',
                '/api/todos',
                [
                    'title' => 'وظیفه ایجاد رقابتی',
                    'start_at' => '2026-12-01 10:00:00',
                    'unit_id' => $destination->id,
                ],
                'units',
                $destination->id,
                fn () => DB::table('units')->where('id', $destination->id)->delete(),
            );

            $this->assertSame(403, $response['status'], $response['body']);
            $this->assertSame('Unauthorized to create todo in this unit.', $this->messageOf($response['body']));

            $this->assertDatabaseMissing('todos', ['title' => 'وظیفه ایجاد رقابتی']);
        } finally {
            $this->cleanUp($fixture, []);
        }
    }

    public function test_writes_still_succeed_when_the_row_moves_to_an_in_scope_unit(): void
    {
        $fixture = $this->createFixture();
        $todo = $this->createTodo($fixture, 'وظیفه کنترل منفی');

        try {
            // Control: the same move, but the destination is a descendant of a
            // unit the caller is a member of — the fresh scope still contains
            // it, so every write must keep working.
            $updated = $this->raceWrite(
                'PUT',
                "/api/todos/{$todo->id}",
                ['title' => 'عنوان کنترل'],
                'todos',
                $todo->id,
                fn () => DB::table('todos')->where('id', $todo->id)->update([
                    'unit_id' => $fixture['childUnit']->id,
                ]),
            );

            $this->assertSame(200, $updated['status'], $updated['body']);
            $this->assertSame('عنوان کنترل', $todo->fresh()?->title);

            $toggled = $this->raceWrite(
                'POST',
                "/api/todos/{$todo->id}/toggle-complete",
                [],
                'todos',
                $todo->id,
                fn () => DB::table('todos')->where('id', $todo->id)->update([
                    'unit_id' => $fixture['unit']->id,
                ]),
            );

            $this->assertSame(200, $toggled['status'], $toggled['body']);
            $this->assertTrue((bool) $todo->fresh()?->is_completed);

            $deleted = $this->raceWrite(
                'DELETE',
                "/api/todos/{$todo->id}",
                [],
                'todos',
                $todo->id,
                fn () => DB::table('todos')->where('id', $todo->id)->update([
                    'unit_id' => $fixture['childUnit']->id,
                ]),
            );

            $this->assertSame(200, $deleted['status'], $deleted['body']);
            $this->assertNull($todo->fresh());
        } finally {
            $this->cleanUp($fixture, [$todo->id]);
        }
    }

    /**
     * Run an API write in a real child process while the parent holds the same
     * row lock the write needs. The parent commits `$mutate` only once the
     * child is demonstrably waiting on the lock, so the scope change is
     * committed in the exact window the fix must close.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: string}
     */
    private function raceWrite(
        string $method,
        string $path,
        array $payload,
        string $lockTable,
        int $lockId,
        Closure $mutate,
    ): array {
        $process = null;

        DB::beginTransaction();

        try {
            DB::table($lockTable)->where('id', $lockId)->lockForUpdate()->first();

            $process = $this->startChild($method, $path, $payload);

            $this->awaitWaitingLock($lockTable);

            $mutate();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $process?->stop(1);

            throw $e;
        }

        $result = $process->wait();

        $this->assertSame(0, $result->exitCode(), 'API child failed: '.$result->errorOutput());

        $parts = explode("\n", trim($result->output()), 2);

        return ['status' => (int) ($parts[0] ?? 0), 'body' => $parts[1] ?? ''];
    }

    private function awaitWaitingLock(string $table): void
    {
        // The parent transaction freezes PostgreSQL's stats snapshot, so
        // `pg_stat_activity` read from THIS connection would not show the
        // freshly forked child. Observe from a second, autocommit connection:
        // every statement there takes a new snapshot.
        $parentPid = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $connection = config('database.connections.pgsql');
        $observer = new \PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
            $connection['username'],
            (string) $connection['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );

        $deadline = microtime(true) + 40;

        while (true) {
            $waiting = (int) $observer
                ->query("SELECT count(*) FROM pg_stat_activity
                    WHERE datname = current_database()
                      AND pid <> {$parentPid}
                      AND {$parentPid} = ANY(pg_blocking_pids(pid))")
                ->fetchColumn();

            if ($waiting > 0) {
                return;
            }

            if (microtime(true) > $deadline) {
                $this->fail("No API child waited on the {$table} row lock.");
            }

            usleep(20_000);
        }
    }

    private function messageOf(string $body): string
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) && is_string($decoded['message'] ?? null) ? $decoded['message'] : $body;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function startChild(string $method, string $path, array $payload): InvokedProcess
    {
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
            ->start([
                PHP_BINARY,
                '-r',
                self::CHILD_SCRIPT,
                base_path(),
                $method,
                $path,
                $this->token,
                (string) json_encode($payload),
            ]);
    }

    /**
     * @param  array{user: User, person: Person, unit: Unit, childUnit: Unit, foreignUnit: Unit, permissionId: int|null, emptyLookupTables: list<string>}  $fixture
     */
    private function createTodo(array $fixture, string $title): Todo
    {
        return Todo::create([
            'title' => $title,
            'start_at' => '2026-12-01 10:00:00',
            'end_at' => null,
            'is_completed' => false,
            'unit_id' => $fixture['unit']->id,
            'user_id' => $fixture['user']->id,
        ]);
    }

    /**
     * @return array{user: User, person: Person, unit: Unit, childUnit: Unit, foreignUnit: Unit, permissionId: int|null, emptyLookupTables: list<string>}
     */
    private function createFixture(): array
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $permission = Permission::firstOrCreate(['name' => 'calendar', 'guard_name' => 'web']);
        $permissionId = $permission->wasRecentlyCreated ? (int) $permission->id : null;
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::factory()->create();
        $childUnit = Unit::factory()->create(['parent_id' => $unit->id]);
        $foreignUnit = Unit::factory()->create();
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo('calendar');
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        $this->token = $this->createApiToken($user, ['todos:read', 'todos:write']);

        return [
            'user' => $user,
            'person' => $person,
            'unit' => $unit,
            'childUnit' => $childUnit,
            'foreignUnit' => $foreignUnit,
            'permissionId' => $permissionId,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    /**
     * @param  array{user: User, person: Person, unit: Unit, childUnit: Unit, foreignUnit: Unit, permissionId: int|null, emptyLookupTables: list<string>}  $fixture
     * @param  list<int>  $todoIds
     */
    private function cleanUp(array $fixture, array $todoIds): void
    {
        $user = $fixture['user'];

        if ($todoIds !== []) {
            DB::table('todos')->whereIn('id', $todoIds)->delete();
        }

        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->id)
            ->delete();
        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->where('model_id', $user->id)
            ->delete();
        DB::table('user_units')->where('user_id', $user->id)->delete();
        DB::table('notifications')->where('user_id', $user->id)->delete();

        $user->forceDelete();
        $fixture['person']->delete();

        // `units_parent_fk` is RESTRICT: children go before their parent. The
        // store test's parent transaction may already have deleted childUnit.
        DB::table('units')->whereIn('id', [$fixture['childUnit']->id, $fixture['foreignUnit']->id])->delete();
        DB::table('units')->where('id', $fixture['unit']->id)->delete();

        if ($fixture['permissionId'] !== null) {
            DB::table('role_has_permissions')->where('permission_id', $fixture['permissionId'])->delete();
            DB::table('model_has_permissions')->where('permission_id', $fixture['permissionId'])->delete();
            DB::table('permissions')->where('id', $fixture['permissionId'])->delete();
        }

        foreach ($fixture['emptyLookupTables'] as $table) {
            DB::table($table)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
