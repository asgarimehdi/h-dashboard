<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #2176 — refresh-token lineage.
 *
 * `family_id` groups every token minted by one login and the rotations that
 * inherit it. `rotated_at` marks the row a rotation consumed; `revoked_at`
 * marks every row that must no longer authenticate (the rotated row itself
 * and, on reuse, every still-active token of the family). Rows are kept until
 * Sanctum's standard `sanctum:prune-expired` removes them, so a replay can be
 * recognised as reuse.
 *
 * Existing rows each get their own random family: pre-#2176 tokens have no
 * shared lineage and must not be grouped together.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            // NOT NULL from the start, with a volatile default: PostgreSQL
            // evaluates `gen_random_uuid()` once per existing row while adding
            // the column, so this single statement is also the backfill — one
            // independent family per historical token, never one shared family.
            // A per-row default (rather than an UPDATE followed by a
            // nullable-to-NOT-NULL alteration) keeps this migration out of
            // the rollback-guard family in MigrationRollbackGuardsTest:
            // there is no nullable-to-NOT-NULL reversal to guard here.
            $table->uuid('family_id')->default(DB::raw('gen_random_uuid()'))->index();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['family_id']);
            $table->dropColumn(['family_id', 'rotated_at', 'revoked_at']);
        });
    }
};
