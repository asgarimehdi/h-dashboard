<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\TestCase;

/**
 * #2297 (audit #2266 F-05): two concurrent partial date updates used to both
 * validate against the same route-bound stale row. Request A (`start_at=08`)
 * saw the old `end_at=10` and request B (`end_at=05`) saw the old
 * `start_at=01`, so both passed and the two column updates committed an
 * inverted range (start 08, end 05).
 *
 * Two real PHP processes are parked at a shared barrier right after their
 * route-model SELECT, so both hold the same initial row before either one
 * writes. The fix must lock the row inside a transaction, validate the merged
 * values from that locked read, and let exactly one update win.
 *
 * The fixture is committed (the class opts out of transaction wrapping) so
 * the child connections can see it; cleanup is explicit.
 */
class TodoUpdateDateValidationConcurrencyTest extends TestCase
{
    use InteractsWithApiTokens;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Each child pauses once after the first todos SELECT (implicit route
     * binding). Both children have bound the stale row by the time the parent
     * touches the `go` marker; the second todos SELECT of the fixed code
     * (`FOR UPDATE`) is not paused.
     */
    private const CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$todoId = (int) $argv[2];
$token = (string) $argv[3];
$field = (string) $argv[4];
$value = (string) $argv[5];
$ready = (string) $argv[6];
$go = (string) $argv[7];

$paused = false;

Illuminate\Support\Facades\DB::listen(static function ($query) use (&$paused, $ready, $go): void {
    if ($paused) {
        return;
    }

    $sql = strtolower($query->sql);

    if (! str_starts_with($sql, 'select')
        || ! str_contains($sql, 'from "todos"')
        || str_contains($sql, 'exists')) {
        return;
    }

    $paused = true;
    touch($ready);

    $deadline = microtime(true) + 30;

    while (! is_file($go) && microtime(true) < $deadline) {
        usleep(20_000);
    }

    if (! is_file($go)) {
        fwrite(STDERR, 'go marker timeout');

        exit(3);
    }
});

$request = Illuminate\Http\Request::create(
    '/api/todos/'.$todoId,
    'PUT',
    [$field => $value],
    [],
    [],
    ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json'],
);

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo $response->getStatusCode()."\n".$response->getContent();
$kernel->terminate($request, $response);
PHP;

    public function test_two_concurrent_partial_updates_cannot_invert_the_date_range(): void
    {
        $fixture = $this->createFixture();
        $dir = storage_path('framework/testing/todo-date-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        /** @var list<InvokedProcess> $processes */
        $processes = [];
        $todo = null;

        try {
            $todo = Todo::create([
                'title' => 'وظیفه تست هم‌زمانی',
                'start_at' => '2026-12-01 10:00:00',
                'end_at' => '2026-12-10 10:00:00',
                'is_completed' => false,
                'unit_id' => $fixture['unit']->id,
                'user_id' => $fixture['user']->id,
            ]);
            $token = $this->createApiToken($fixture['user'], ['todos:read', 'todos:write']);
            $go = $dir.'/go';

            $processes[] = $this->startChild($todo->id, $token, 'start_at', '2026-12-08 10:00:00', $dir.'/ready-0', $go);
            $processes[] = $this->startChild($todo->id, $token, 'end_at', '2026-12-05 10:00:00', $dir.'/ready-1', $go);

            $this->awaitBarrier($dir, 2);
            touch($go);

            $statuses = [];

            foreach ($processes as $index => $process) {
                $result = $process->wait();

                $this->assertSame(
                    0,
                    $result->exitCode(),
                    "Update child {$index} failed: ".$result->errorOutput(),
                );

                $parts = explode("\n", trim($result->output()), 2);
                $statuses[] = (int) ($parts[0] ?? 0);
            }

            sort($statuses);

            $this->assertSame(
                [200, 422],
                $statuses,
                'Exactly one concurrent partial update must be rejected; got statuses '.implode(',', $statuses),
            );

            $fresh = $todo->fresh();
            $this->assertNotNull($fresh);
            $this->assertTrue(
                $fresh->end_at === null || $fresh->end_at->greaterThanOrEqualTo($fresh->start_at),
                "Concurrent partial updates inverted the range: start={$fresh->start_at}, end={$fresh->end_at}",
            );
        } finally {
            foreach ($processes as $process) {
                $process->stop(1);
            }

            $this->cleanUp($fixture, $todo);

            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function startChild(
        int $todoId,
        string $token,
        string $field,
        string $value,
        string $ready,
        string $go,
    ): InvokedProcess {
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
                (string) $todoId,
                $token,
                $field,
                $value,
                $ready,
                $go,
            ]);
    }

    private function awaitBarrier(string $dir, int $expected): void
    {
        $deadline = microtime(true) + 40;

        while (true) {
            $ready = count(glob($dir.'/ready-*') ?: []);

            if ($ready >= $expected) {
                return;
            }

            if (microtime(true) > $deadline) {
                $this->fail("Only {$ready}/{$expected} update children reached the barrier.");
            }

            usleep(20_000);
        }
    }

    /**
     * @return array{user: User, person: Person, unit: Unit, permissionId: int|null, emptyLookupTables: list<string>}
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
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo('calendar');
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);

        return [
            'user' => $user,
            'person' => $person,
            'unit' => $unit,
            'permissionId' => $permissionId,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    /**
     * @param  array{user: User, person: Person, unit: Unit, permissionId: int|null, emptyLookupTables: list<string>}  $fixture
     */
    private function cleanUp(array $fixture, ?Todo $todo): void
    {
        $user = $fixture['user'];

        if ($todo !== null) {
            DB::table('todos')->where('id', $todo->id)->delete();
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

        if (! Person::where('u_id', $fixture['unit']->id)->exists()) {
            $fixture['unit']->delete();
        }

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
