<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #2052: `User::setPrimaryUnit()` was a clear-then-set with no lock, so two
 * concurrent calls for the same user with different targets both read the old
 * primary and the loser's set hit `user_units_one_primary_per_user` (23505).
 * `UserPrimaryUnitInvariantTest` pins the single-threaded contract; this test
 * pins the concurrency contract with real processes, because sequential calls
 * can never overlap the read with the competing commit.
 *
 * The fixture is committed (no wrapping transaction), so the class opts out of
 * transaction wrapping and cleans up after itself.
 */
class UserPrimaryUnitConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /** Number of concurrent switches the owner's acceptance criterion requires. */
    private const PROCESSES = 50;

    /** Distinct target units, so every process has a real switch to make. */
    private const TARGET_UNITS = 5;

    /**
     * Every child boots, signals readiness, waits for the shared `go` marker,
     * then switches the same user's primary unit. The barrier makes the start
     * simultaneous instead of relying on process-startup jitter, and no
     * fixed `usleep` decides the winner.
     */
    private const CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$userId = (int) $argv[2];
$unitId = (int) $argv[3];
$ready = (string) $argv[4];
$go = (string) $argv[5];

touch($ready);

$deadline = microtime(true) + 30;
while (! is_file($go) && microtime(true) < $deadline) {
    usleep(20_000);
}

if (! is_file($go)) {
    fwrite(STDERR, 'go marker timeout');

    exit(3);
}

App\Models\User::findOrFail($userId)->setPrimaryUnit($unitId);

exit(0);
PHP;

    public function test_fifty_concurrent_primary_unit_switches_all_succeed_with_one_primary(): void
    {
        // The fixture is committed; remember what looked empty before it so
        // only rows this test caused are removed (a leftover lookup row
        // poisons SeederGuardTest, which expects empty reference tables).
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));
        $noUnitsBefore = Unit::query()->doesntExist();

        $dir = sys_get_temp_dir().'/primary-unit-race-'.Str::random(12);
        mkdir($dir, 0777, true);

        $user = null;
        /** @var list<Unit> $units */
        $units = [];

        try {
            $user = User::factory()->create();

            $initial = Unit::create(['name' => 'واحد اصلی اولیه']);
            $user->units()->attach($initial->id, ['role' => 'staff', 'is_primary' => true]);
            $units[] = $initial;

            for ($i = 0; $i < self::TARGET_UNITS; $i++) {
                $units[] = Unit::create(['name' => 'واحد هدف '.($i + 1)]);
            }

            $go = $dir.'/go';
            $processes = [];

            for ($i = 0; $i < self::PROCESSES; $i++) {
                $ready = $dir.'/ready-'.$i;
                $target = $units[1 + ($i % self::TARGET_UNITS)];
                $processes[] = $this->startChild($user->id, (int) $target->id, $ready, $go);
            }

            $this->awaitBarrier($dir);

            touch($go);

            foreach ($processes as $index => $process) {
                $result = $process->wait();
                $this->assertChildSucceeded($result, $index);
            }

            $primaries = DB::table('user_units')
                ->where('user_id', $user->id)
                ->where('is_primary', true)
                ->pluck('unit_id')
                ->all();

            $this->assertCount(
                1,
                $primaries,
                'After 50 concurrent switches exactly one primary row must remain, got: '.implode(',', $primaries),
            );
        } finally {
            $this->cleanUp($user, $units, $noUnitsBefore, $emptyLookupTables);

            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * Wait until every child has booted and parked at the barrier. A child
     * that died before signalling is reported instead of silently shrinking
     * the race.
     */
    private function awaitBarrier(string $dir): void
    {
        $deadline = microtime(true) + 40;

        while (true) {
            $ready = count(glob($dir.'/ready-*') ?: []);

            if ($ready >= self::PROCESSES) {
                return;
            }

            if (microtime(true) > $deadline) {
                $this->fail("Only {$ready}/".self::PROCESSES.' children reached the barrier.');
            }

            usleep(20_000);
        }
    }

    private function assertChildSucceeded(ProcessResult $result, int $index): void
    {
        $this->assertSame(
            0,
            $result->exitCode(),
            "Child {$index} failed (a 23505 escaping setPrimaryUnit means the race is still open): "
            .$result->errorOutput().$result->output(),
        );
    }

    private function startChild(int $userId, int $unitId, string $ready, string $go): InvokedProcess
    {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(90)
            ->start([
                PHP_BINARY,
                '-r',
                self::CHILD_SCRIPT,
                base_path(),
                (string) $userId,
                (string) $unitId,
                $ready,
                $go,
            ]);
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $connection = config('database.connections.pgsql');

        return [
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
        ];
    }

    /**
     * @param  list<Unit>  $units
     * @param  list<string>  $emptyLookupTables
     */
    private function cleanUp(?User $user, array $units, bool $noUnitsBefore, array $emptyLookupTables): void
    {
        $factoryUnitId = null;

        if ($user !== null) {
            DB::table('user_units')->where('user_id', $user->id)->delete();
            DB::table('notifications')->where('user_id', $user->id)->delete();

            $nCode = $user->n_code;
            $user->forceDelete();

            $person = Person::where('n_code', $nCode)->first();
            $factoryUnitId = $person?->u_id;
            $person?->delete();
        }

        foreach ($units as $unit) {
            if (
                ! Person::where('u_id', $unit->id)->exists()
                && ! DB::table('user_units')->where('unit_id', $unit->id)->exists()
            ) {
                DB::table('units')->where('id', $unit->id)->delete();
            }
        }

        if (
            $noUnitsBefore
            && $factoryUnitId !== null
            && ! Person::where('u_id', $factoryUnitId)->exists()
            && ! DB::table('user_units')->where('unit_id', $factoryUnitId)->exists()
        ) {
            DB::table('units')->where('id', $factoryUnitId)->delete();
        }

        foreach ($emptyLookupTables as $table) {
            DB::table($table)->delete();
        }
    }
}
