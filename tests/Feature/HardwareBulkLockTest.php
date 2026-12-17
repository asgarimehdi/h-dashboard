<?php

namespace Tests\Feature;

use App\Models\Hardware;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2303 (F-09): the bulk mark/delete writers preloaded the target hardware
 * rows OUTSIDE their transaction. A concurrent write between the preload and
 * the transaction left a stale audit `old` / an untracked flip, and the scope
 * join (`persons.u_id`) was evaluated on that stale snapshot too.
 *
 * Both the API controller and the Livewire index now load the targets with
 * `FOR UPDATE` inside the operation's own transaction. These tests pin that
 * shape on all four sites: the bulk preload SELECT must run above the test's
 * baseline transaction level and carry `FOR UPDATE`.
 */
covers(Hardware::class);

class HardwareBulkLockTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * @return array{user: User, unit: Unit, ids: list<int>}
     */
    private function createFixture(string $prefix): array
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_hardware']);

        $ids = [];
        for ($i = 1; $i <= 2; $i++) {
            $hardware = Hardware::create([
                'n_code' => $user->n_code,
                'pc_name' => "{$prefix}-{$i}",
                'type' => 'pc',
                'mark' => false,
            ]);
            $ids[] = $hardware->id;
        }

        return ['user' => $user, 'unit' => $unit, 'ids' => $ids];
    }

    /**
     * The bulk preload is the SELECT that loads the submitted hardware rows
     * together with the `persons` scope predicate (join or EXISTS).
     */
    private function isBulkPreload(string $sql): bool
    {
        $sql = strtolower($sql);

        return str_starts_with(ltrim($sql), 'select')
            && str_contains($sql, 'from "hardwares"')
            && str_contains($sql, 'persons')
            && (str_contains($sql, 'where "hardwares"."id" in') || str_contains($sql, 'where "id" in'));
    }

    /**
     * @return list<array{sql: string, level: int, baseline: int}>
     */
    private function capturedPreloads(callable $operation): array
    {
        $baseline = DB::transactionLevel();
        $captured = [];

        DB::listen(function ($query) use (&$captured, $baseline): void {
            if ($this->isBulkPreload($query->sql)) {
                $captured[] = [
                    'sql' => $query->sql,
                    'level' => DB::transactionLevel(),
                    'baseline' => $baseline,
                ];
            }
        });

        $operation();

        return $captured;
    }

    /**
     * @param  list<array{sql: string, level: int, baseline: int}>  $preloads
     */
    private function assertLockedInsideTransaction(array $preloads): void
    {
        $this->assertNotEmpty($preloads, 'The bulk action must preload the target hardware rows.');

        foreach ($preloads as $preload) {
            $this->assertStringContainsString(
                'for update',
                strtolower($preload['sql']),
                'The bulk preload must lock the target rows with FOR UPDATE: '.$preload['sql']
            );
            // #2344 F9: a multi-row FOR UPDATE without ORDER BY lets the
            // planner pick a scan order; two overlapping bulks can then lock
            // the same rows in opposite orders and deadlock (40P01).
            $this->assertStringContainsString(
                'order by "hardwares"."id"',
                strtolower($preload['sql']),
                'The bulk preload must lock target rows in deterministic id order: '.$preload['sql']
            );
            $this->assertGreaterThan(
                $preload['baseline'],
                $preload['level'],
                'The bulk preload must run inside the operation transaction: '.$preload['sql']
            );
        }
    }

    public function test_api_bulk_mark_locks_target_rows_inside_the_transaction(): void
    {
        $data = $this->createFixture('PC-Lock-ApiMark');
        $this->actingAs($data['user']);

        $preloads = $this->capturedPreloads(function () use ($data): void {
            $this->postJson('/api/hardware/bulk-mark', [
                'ids' => $data['ids'],
                'mark' => true,
            ])->assertOk();
        });

        $this->assertLockedInsideTransaction($preloads);

        foreach ($data['ids'] as $id) {
            $this->assertDatabaseHas('hardwares', ['id' => $id, 'mark' => true]);
        }
    }

    public function test_api_bulk_delete_locks_target_rows_inside_the_transaction(): void
    {
        $data = $this->createFixture('PC-Lock-ApiDelete');
        $this->actingAs($data['user']);

        $preloads = $this->capturedPreloads(function () use ($data): void {
            $this->postJson('/api/hardware/bulk-delete', [
                'ids' => $data['ids'],
            ])->assertOk();
        });

        $this->assertLockedInsideTransaction($preloads);

        foreach ($data['ids'] as $id) {
            $this->assertDatabaseMissing('hardwares', ['id' => $id]);
        }
    }

    public function test_web_bulk_mark_locks_target_rows_inside_the_transaction(): void
    {
        $data = $this->createFixture('PC-Lock-WebMark');
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $component = Livewire::test('hardware.index')->set('selected', $data['ids']);

        $preloads = $this->capturedPreloads(function () use ($component): void {
            $component->call('bulkMark', true);
        });

        $this->assertLockedInsideTransaction($preloads);

        foreach ($data['ids'] as $id) {
            $this->assertDatabaseHas('hardwares', ['id' => $id, 'mark' => true]);
        }
    }

    public function test_web_bulk_delete_locks_target_rows_inside_the_transaction(): void
    {
        $data = $this->createFixture('PC-Lock-WebDelete');
        $this->actingAs($data['user']);
        Session::put('current_unit_id', $data['unit']->id);

        $component = Livewire::test('hardware.index')->set('selected', $data['ids']);

        $preloads = $this->capturedPreloads(function () use ($component): void {
            $component->call('bulkDelete');
        });

        $this->assertLockedInsideTransaction($preloads);

        foreach ($data['ids'] as $id) {
            $this->assertDatabaseMissing('hardwares', ['id' => $id]);
        }
    }
}
