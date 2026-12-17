<?php

namespace Tests\Feature;

use App\Models\Unit;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #2330 (audit #2266 F6): two concurrent first-population saves both missed
 * the SELECT inside `updateOrCreate()`, both INSERTed, and the second one died
 * on the `(unit_id, year)` unique index — after its unit update had already
 * committed.
 *
 * Sequential calls cannot show that: the second write has to run its SELECT
 * while the first INSERT is still uncommitted. Two real PostgreSQL sessions are
 * used (the fixture is committed — the class opts out of transaction wrapping).
 *
 * The "signal" process opens a transaction, runs the real
 * `UnitPopulationService::sync()` (uncommitted INSERT), writes a marker, holds
 * the transaction open, then commits. The "wait" process runs `sync()` right
 * after the marker appears while the signal transaction is still open: it
 * blocks on the unique index, and with the atomic upsert it then takes the
 * DO UPDATE branch and both processes succeed with exactly one row. With the
 * old read-then-`updateOrCreate()` it raises 23505 and exits non-zero.
 */
class UnitPopulationConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * Long enough for the waiting process to reach the unique-index wait while
     * the signalling process is still uncommitted.
     */
    private const HOLD_MICROSECONDS = 1_500_000;

    private const CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mode = (string) $argv[2];
$unitId = (int) $argv[3];
$year = (int) $argv[4];
$population = (int) $argv[5];
$dir = (string) $argv[6];
$hold = (int) $argv[7];

$locked = $dir.'/locked';
$result = $dir.'/result-'.$mode;

$awaitFile = function (string $path): void {
    $deadline = microtime(true) + 30;

    while (! is_file($path) && microtime(true) < $deadline) {
        usleep(10_000);
    }

    if (! is_file($path)) {
        fwrite(STDERR, 'timeout waiting for '.$path);

        exit(3);
    }
};

// Boot both processes BEFORE the race starts, so process startup can never
// decide who wins: the waiting child is already running and only needs to
// call sync() once the asking child holds its uncommitted write.
touch($dir.'/ready-'.$mode);
$awaitFile($dir.'/go');

$unit = App\Models\Unit::query()->findOrFail($unitId);

// The waiter only starts once the signal's INSERT is uncommitted (marker
// written before commit), so its upsert must hit the unique index and wait.
if ($mode === 'wait') {
    $awaitFile($locked);
}

Illuminate\Support\Facades\DB::beginTransaction();

try {
    $changed = app(App\Services\UnitPopulationService::class)->sync($unit, $year, $population);
} catch (Throwable $e) {
    Illuminate\Support\Facades\DB::rollBack();
    file_put_contents($result, json_encode([
        'error' => get_class($e),
        'message' => $e->getMessage(),
    ]));

    exit(5);
}

if ($mode === 'signal') {
    file_put_contents($locked, json_encode(['changed' => $changed]));
    usleep($hold);
}

Illuminate\Support\Facades\DB::commit();

file_put_contents($result, json_encode(['changed' => $changed]));

exit(0);
PHP;

    public function test_concurrent_first_population_saves_both_succeed_with_one_row(): void
    {
        $dir = storage_path('framework/testing/unit-population-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $unit = null;

        try {
            $unit = Unit::create(['name' => 'واحد مسابقه جمعیت '.Str::random(6)]);
            $year = now()->year;

            $signal = $this->startChild('signal', $unit->id, $year, 12345, $dir, self::HOLD_MICROSECONDS);
            $wait = $this->startChild('wait', $unit->id, $year, 67890, $dir, 0);

            $this->awaitFile($dir.'/ready-signal');
            $this->awaitFile($dir.'/ready-wait');

            // Both children are booted and parked; release them together.
            touch($dir.'/go');

            $signalResult = $signal->wait();
            $this->assertSame(
                0,
                $signalResult->exitCode(),
                'signal population write failed: '.$signalResult->errorOutput()
                .$signalResult->output().' result='.(string) @file_get_contents($dir.'/result-signal'),
            );

            $waitResult = $wait->wait();
            $this->assertSame(
                0,
                $waitResult->exitCode(),
                'the concurrent first-population save failed instead of upserting: '
                .$waitResult->errorOutput().$waitResult->output().' result='
                .(string) @file_get_contents($dir.'/result-wait'),
            );

            $signalOutcome = json_decode((string) file_get_contents($dir.'/locked'), true);
            $waitOutcome = json_decode((string) file_get_contents($dir.'/result-wait'), true);

            $this->assertTrue($signalOutcome['changed']);
            $this->assertTrue($waitOutcome['changed']);

            // Exactly one row survives the race, keyed on (unit_id, year).
            $rows = DB::table('unit_populations')
                ->where('unit_id', $unit->id)
                ->where('year', $year)
                ->get();

            $this->assertCount(1, $rows);
            // The waiter committed second, so its value is the last write.
            $this->assertSame(67890, (int) $rows->first()->population);
        } finally {
            if ($unit !== null) {
                DB::table('unit_populations')->where('unit_id', $unit->id)->delete();
                DB::table('units')->where('id', $unit->id)->delete();
            }

            $this->removeDirectory($dir);
        }
    }

    private function startChild(
        string $mode,
        int $unitId,
        int $year,
        int $population,
        string $dir,
        int $hold,
    ): InvokedProcess {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(60)
            ->start([
                PHP_BINARY,
                '-r',
                self::CHILD_SCRIPT,
                base_path(),
                $mode,
                (string) $unitId,
                (string) $year,
                (string) $population,
                $dir,
                (string) $hold,
            ]);
    }

    private function awaitFile(string $path): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) < $deadline) {
            if (is_file($path)) {
                return;
            }

            usleep(10_000);
        }

        $this->fail('Timed out waiting for child barrier file '.$path);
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

    private function removeDirectory(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
