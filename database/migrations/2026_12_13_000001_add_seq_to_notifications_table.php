<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Issue #2232: `notifications.id` is a random UUID and `created_at` is written
 * with second precision, so a timestamp-only `since` cursor cannot advance
 * through a burst of more than `per_page` notifications created in one second.
 * This column gives the notification API a real monotonic ordering component.
 *
 * The backfill is explicit and ordered by `(created_at, id)` rather than left
 * to the physical scan order of a new identity column: the first `next_cursor`
 * a client stores must not sit above older rows that were backfilled after it.
 * Existing rows therefore get their row_number in the same order the legacy
 * `since` path returns them (same-second ties still break on the random UUID,
 * which is why the controller switches the tie-break to `seq` once available).
 *
 * A plain sequence (rather than an identity column) is deliberate: the values
 * have to be assigned only after the ordered backfill, otherwise the backfill
 * and the sequence could hand out overlapping ranges. `OWNED BY` ties the
 * sequence lifetime to the column so `down()` does not leave it behind.
 *
 * Locking note: `ADD COLUMN` (nullable, no default) is metadata-only, the
 * backfill is a single UPDATE and the index build takes a SHARE lock that
 * blocks writes for its duration. The notifications table is small (measured
 * at 48 kB / 0 rows on the dev database) and the retention job keeps it
 * bounded; if a deployment's table is large enough that the index build needs
 * a maintenance window, build it CONCURRENTLY in a separate transactionless
 * step first — do not widen this migration's scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE notifications ADD COLUMN seq BIGINT');

        DB::statement(<<<'SQL'
            UPDATE notifications AS n
            SET seq = ordered.rn
            FROM (
                SELECT id, row_number() OVER (ORDER BY created_at, id) AS rn
                FROM notifications
            ) AS ordered
            WHERE n.id = ordered.id
        SQL);

        DB::statement('CREATE SEQUENCE notifications_seq_seq');

        // `setval(..., false)` makes the next nextval() return exactly this
        // value: max(seq) + 1, or 1 on an empty table.
        DB::statement(<<<'SQL'
            SELECT setval(
                'notifications_seq_seq',
                COALESCE((SELECT MAX(seq) FROM notifications), 0) + 1,
                false
            )
        SQL);

        DB::statement('ALTER SEQUENCE notifications_seq_seq OWNED BY notifications.seq');
        DB::statement("ALTER TABLE notifications ALTER COLUMN seq SET DEFAULT nextval('notifications_seq_seq')");
        DB::statement('ALTER TABLE notifications ALTER COLUMN seq SET NOT NULL');

        // Serves both the cursor predicate (`seq > ?`) and the per-user scan.
        DB::statement('CREATE INDEX notifications_user_id_seq_index ON notifications (user_id, seq)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS notifications_user_id_seq_index');
        DB::statement('ALTER TABLE notifications DROP COLUMN IF EXISTS seq');
        // Dropping an owned column drops its sequence too; keep the explicit
        // statement so a partially applied `up()` still rolls back cleanly.
        DB::statement('DROP SEQUENCE IF EXISTS notifications_seq_seq');
    }
};
