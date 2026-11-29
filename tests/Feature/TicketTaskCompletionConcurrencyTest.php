<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #1990: completing the last open tickets of one parent task used to leave the
 * task incomplete for good.
 *
 * `TicketTransitionService::complete()` counted the open siblings without any
 * lock, and so did the bulk branch of the inbox. Under READ COMMITTED each
 * transaction reads its own snapshot: two concurrent completions of the last
 * two open tickets both read `openSiblings = 1` and NEITHER completes the
 * task — the opposite of what the #1609 comment claimed ("both complete it,
 * same benign outcome"). No later event ever re-checks the task.
 *
 * Sequential calls cannot show that: the reproduction needs two real PHP
 * processes whose transactions overlap. The fixture is committed (the class
 * opts out of transaction wrapping), so it cleans up after itself.
 */
class TicketTaskCompletionConcurrencyTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /**
     * The child process runs one real transition and signals the parent test
     * once it holds its locks. `signal` = the first process: it completes,
     * drops a marker and keeps its transaction open, so the second process
     * blocks on the parent-task lock. `wait` = the second process: it starts
     * its transition only after the first one holds the lock.
     *
     * Both processes are real, so the interleaving does not depend on a fixed
     * sleep winning a race on a slow machine.
     */
    private const CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$ticketId = (int) $argv[2];
$actorId = (int) $argv[3];
$marker = (string) $argv[4];
$hold = (int) $argv[5];
$mode = (string) $argv[6];

if ($mode === 'wait') {
    $deadline = microtime(true) + 15;

    while (! is_file($marker) && microtime(true) < $deadline) {
        usleep(50_000);
    }

    if (! is_file($marker)) {
        fwrite(STDERR, 'marker timeout');

        exit(3);
    }
}

Illuminate\Support\Facades\DB::transaction(function () use ($ticketId, $actorId, $marker, $hold, $mode): void {
    app(App\Services\TicketTransitionService::class)->complete(
        App\Models\Ticket::findOrFail($ticketId),
        $actorId,
    );

    if ($mode === 'signal') {
        file_put_contents($marker, '1');
        usleep($hold);
    }
});
PHP;

    /**
     * The bulk branch of `executeBulkAction()` in `⚡inbox.blade.php`: the
     * ticket mass-update, the service's decision, then the todo mass-update.
     * The two writes are copies of production; the race-critical part
     * (`completableTaskIds()`) is the production method, so this is not a
     * tautology.
     */
    private const BULK_CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$ticketId = (int) $argv[2];
$taskId = (int) $argv[3];
$marker = (string) $argv[4];
$hold = (int) $argv[5];
$mode = (string) $argv[6];

if ($mode === 'wait') {
    $deadline = microtime(true) + 15;

    while (! is_file($marker) && microtime(true) < $deadline) {
        usleep(50_000);
    }

    if (! is_file($marker)) {
        fwrite(STDERR, 'marker timeout');

        exit(3);
    }
}

Illuminate\Support\Facades\DB::transaction(function () use ($ticketId, $taskId, $marker, $hold, $mode): void {
    App\Models\Ticket::whereKey($ticketId)->update([
        'status' => 'completed',
        'completed_at' => now(),
    ]);

    $doneTaskIds = app(App\Services\TicketTransitionService::class)->completableTaskIds([$taskId]);

    if ($doneTaskIds !== []) {
        App\Models\Todo::query()->whereIn('id', $doneTaskIds)->update(['is_completed' => true]);
    }

    if ($mode === 'signal') {
        file_put_contents($marker, '1');
        usleep($hold);
    }
});
PHP;

    public function test_two_concurrent_completions_of_the_last_open_tickets_complete_the_parent_task(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $noUnitsBefore = Unit::query()->doesntExist();
        $marker = sys_get_temp_dir().'/ticket-completion-race-'.Str::random(12);

        $user = null;
        $todo = null;
        $tickets = [];

        try {
            ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit();

            $todo = $this->todo($unit);
            $tickets = [
                $this->acceptedTicket($user, $unit, $todo),
                $this->acceptedTicket($user, $unit, $todo),
            ];

            // A holds the parent lock; B only starts once that is true.
            [$firstResult, $secondResult] = $this->runConcurrent(
                self::CHILD_SCRIPT,
                [$tickets[0]->id, $user->id, $marker, 1_500_000, 'signal'],
                [$tickets[1]->id, $user->id, $marker, 0, 'wait'],
            );

            $this->assertSame(0, $firstResult->exitCode(), 'First completion failed: '.$firstResult->errorOutput());
            $this->assertSame(0, $secondResult->exitCode(), 'Second completion failed: '.$secondResult->errorOutput());

            $this->assertSame('completed', $tickets[0]->fresh()->status);
            $this->assertSame('completed', $tickets[1]->fresh()->status);
            $this->assertTrue(
                $todo->fresh()->is_completed,
                'Two concurrent completions of the last open tickets must still complete the parent task (#1990).',
            );
        } finally {
            $this->cleanUp(
                $user,
                array_map(static fn (Ticket $ticket): int => (int) $ticket->id, $tickets),
                $todo,
                $noUnitsBefore,
                $emptyLookupTables,
            );

            if (is_file($marker)) {
                unlink($marker);
            }
        }
    }

    public function test_two_concurrent_bulk_completions_of_the_last_open_tickets_complete_the_parent_task(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $noUnitsBefore = Unit::query()->doesntExist();
        $marker = sys_get_temp_dir().'/ticket-bulk-race-'.Str::random(12);

        $user = null;
        $todo = null;
        $tickets = [];

        try {
            ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit();

            $todo = $this->todo($unit);
            $tickets = [
                $this->acceptedTicket($user, $unit, $todo),
                $this->acceptedTicket($user, $unit, $todo),
            ];

            [$firstResult, $secondResult] = $this->runConcurrent(
                self::BULK_CHILD_SCRIPT,
                [$tickets[0]->id, $todo->id, $marker, 1_500_000, 'signal'],
                [$tickets[1]->id, $todo->id, $marker, 0, 'wait'],
            );

            $this->assertSame(0, $firstResult->exitCode(), 'First bulk completion failed: '.$firstResult->errorOutput());
            $this->assertSame(0, $secondResult->exitCode(), 'Second bulk completion failed: '.$secondResult->errorOutput());

            $this->assertSame('completed', $tickets[0]->fresh()->status);
            $this->assertSame('completed', $tickets[1]->fresh()->status);
            $this->assertTrue(
                $todo->fresh()->is_completed,
                'Two concurrent bulk completions of the last open tickets must still complete the parent task (#1990).',
            );
        } finally {
            $this->cleanUp(
                $user,
                array_map(static fn (Ticket $ticket): int => (int) $ticket->id, $tickets),
                $todo,
                $noUnitsBefore,
                $emptyLookupTables,
            );

            if (is_file($marker)) {
                unlink($marker);
            }
        }
    }

    private function todo(Unit $unit): Todo
    {
        return Todo::create([
            'title' => 'وظیفه تست هم‌زمانی',
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $unit->id,
        ]);
    }

    private function acceptedTicket(User $user, Unit $unit, Todo $todo): Ticket
    {
        return Ticket::create([
            'ticket_code' => 'T'.Str::upper(Str::random(10)),
            'user_id' => $user->id,
            'unit_id' => $unit->id,
            'subject' => 'تیکت هم‌زمانی',
            'content' => 'محتوای تست',
            'priority' => 'normal',
            'status' => 'accepted',
            'current_assignee_id' => $user->id,
            'task_id' => $todo->id,
        ]);
    }

    /**
     * @param  list<int|string>  $firstArgs
     * @param  list<int|string>  $secondArgs
     * @return array{0: ProcessResult, 1: ProcessResult}
     */
    private function runConcurrent(string $script, array $firstArgs, array $secondArgs): array
    {
        $first = $this->startChild($script, $firstArgs);

        usleep(300_000);

        $second = $this->startChild($script, $secondArgs);

        return [$first->wait(), $second->wait()];
    }

    /**
     * @param  list<int|string>  $args
     */
    private function startChild(string $script, array $args): InvokedProcess
    {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(25)
            ->start([
                PHP_BINARY,
                '-r',
                $script,
                base_path(),
                ...array_map(static fn (int|string $arg): string => (string) $arg, $args),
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
     * A leftover lookup row poisons SeederGuardTest, which resets sequences to
     * 1 and expects an empty reference table.
     *
     * @return list<string>
     */
    private function emptyLookupTables(): array
    {
        return array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));
    }

    /**
     * @param  list<int>  $ticketIds
     * @param  list<string>  $emptyLookupTables
     */
    private function cleanUp(
        ?User $user,
        array $ticketIds,
        ?Todo $todo,
        bool $noUnitsBefore,
        array $emptyLookupTables,
    ): void {
        if ($ticketIds !== []) {
            DB::table('task_activities')->whereIn('ticket_id', $ticketIds)->delete();
            DB::table('activity_logs')
                ->where('subject_type', 'App\Models\Ticket')
                ->whereIn('subject_id', $ticketIds)
                ->delete();
            DB::table('tickets')->whereIn('id', $ticketIds)->delete();
        }

        if ($todo !== null) {
            DB::table('todos')->where('id', $todo->id)->delete();
        }

        if ($user !== null) {
            DB::table('notifications')->where('user_id', $user->id)->delete();
            DB::table('user_units')->where('user_id', $user->id)->delete();

            $nCode = $user->n_code;
            $user->forceDelete();

            $person = Person::where('n_code', $nCode)->first();
            $unitId = $person?->u_id;
            $person?->delete();

            if ($noUnitsBefore && $unitId !== null && ! Person::where('u_id', $unitId)->exists()) {
                DB::table('units')->where('id', $unitId)->delete();
            }
        }

        foreach ($emptyLookupTables as $table) {
            DB::table($table)->delete();
        }
    }
}
