<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * #2297 (audit #2266 F-05) — `todos` had no database invariant keeping
 * `end_at >= start_at`; application validation could not stop two concurrent
 * partial updates from committing an inverted range.
 *
 * Existing inverted rows are repaired one-shot by clamping `end_at` to
 * `start_at` (same repair-then-constrain precedent as #1760). The repair is
 * not reversed by down(): only the constraint is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('UPDATE todos SET end_at = start_at WHERE end_at IS NOT NULL AND end_at < start_at');

        DB::statement('ALTER TABLE todos ADD CONSTRAINT todos_date_range_check CHECK (end_at IS NULL OR end_at >= start_at)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE todos DROP CONSTRAINT IF EXISTS todos_date_range_check');
    }
};
