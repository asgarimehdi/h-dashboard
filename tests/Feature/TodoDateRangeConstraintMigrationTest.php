<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #2297 (audit #2266 F-05): `todos` had no database constraint keeping
 * `end_at >= start_at`, so an inverted range was only stopped by application
 * validation. The migration repairs existing inverted rows (clamping `end_at`
 * to `start_at`) and adds `todos_date_range_check`, matching the one-shot
 * repair precedent in `DailyReportUniqueIndexMigrationTest` (#1760).
 */
class TodoDateRangeConstraintMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_16_000001_add_date_range_check_to_todos_table.php';

    private const CONSTRAINT = 'todos_date_range_check';

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    private function dropConstraint(): void
    {
        DB::statement('ALTER TABLE todos DROP CONSTRAINT IF EXISTS '.self::CONSTRAINT);
    }

    private function insertTodo(string $start, ?string $end): int
    {
        return DB::table('todos')->insertGetId([
            'title' => 'بازه تست',
            'start_at' => $start,
            'end_at' => $end,
            'is_completed' => false,
            'unit_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_migration_repairs_existing_inverted_rows_before_adding_the_constraint(): void
    {
        $this->dropConstraint();

        $inverted = $this->insertTodo('2026-12-10 10:00:00', '2026-12-01 10:00:00');
        $valid = $this->insertTodo('2026-12-01 10:00:00', '2026-12-02 10:00:00');
        $openEnded = $this->insertTodo('2026-12-01 10:00:00', null);

        $this->migration()->up();

        $this->assertDatabaseHas('todos', [
            'id' => $inverted,
            'start_at' => '2026-12-10 10:00:00',
            'end_at' => '2026-12-10 10:00:00',
        ]);
        $this->assertDatabaseHas('todos', [
            'id' => $valid,
            'start_at' => '2026-12-01 10:00:00',
            'end_at' => '2026-12-02 10:00:00',
        ]);
        $this->assertDatabaseHas('todos', [
            'id' => $openEnded,
            'start_at' => '2026-12-01 10:00:00',
            'end_at' => null,
        ]);
    }

    public function test_constraint_rejects_an_inverted_insert(): void
    {
        $this->expectException(QueryException::class);

        DB::transaction(function (): void {
            $this->insertTodo('2026-12-10 10:00:00', '2026-12-01 10:00:00');
        });
    }

    public function test_constraint_rejects_an_update_that_inverts_the_range(): void
    {
        $id = $this->insertTodo('2026-12-01 10:00:00', '2026-12-10 10:00:00');

        $this->expectException(QueryException::class);

        DB::transaction(function () use ($id): void {
            DB::table('todos')->where('id', $id)->update(['end_at' => '2026-12-05 10:00:00', 'start_at' => '2026-12-08 10:00:00']);
        });
    }

    public function test_constraint_allows_equal_and_null_end(): void
    {
        $equal = $this->insertTodo('2026-12-10 10:00:00', '2026-12-10 10:00:00');
        $openEnded = $this->insertTodo('2026-12-10 10:00:00', null);

        $this->assertDatabaseHas('todos', ['id' => $equal]);
        $this->assertDatabaseHas('todos', ['id' => $openEnded]);
    }

    public function test_rollback_drops_the_constraint_and_does_not_restore_inverted_rows(): void
    {
        $this->migration()->down();

        $inverted = $this->insertTodo('2026-12-10 10:00:00', '2026-12-01 10:00:00');

        $this->migration()->up();

        $this->assertDatabaseHas('todos', [
            'id' => $inverted,
            'start_at' => '2026-12-10 10:00:00',
            'end_at' => '2026-12-10 10:00:00',
        ]);
    }
}
