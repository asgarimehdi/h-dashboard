<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Issue #2176 — refresh-token reuse detection needs lineage.
 *
 * Rotation used to hard-delete the old row (#2138/#2168), so a replayed
 * rotated token was indistinguishable from an expired or deleted one. The
 * old row now stays behind as a tombstone:
 *
 * - `family_id` is the id of the first token in the login chain (per-chain,
 *   never per-user). Rotation copies it to the next token.
 * - `rotated_at` marks a rotation tombstone. Only a rotated tombstone can
 *   trigger a family revoke; a legitimate logout/delete never does.
 * - `revoked_at` marks a row the guard must reject.
 *
 * `family_id` stays nullable at the database level on purpose: it equals the
 * row's own `id`, which does not exist until AFTER the INSERT. The custom
 * `App\Models\PersonalAccessToken` fills it in its `created` hook, so no
 * application path can mint a token without lineage. A raw insert that skips
 * the model is the only way to get NULL, and the reuse detector falls back to
 * the row id in that case.
 *
 * Existing tokens are backfilled as their own family (`family_id = id`) —
 * no heavy data migration, and unrelated pre-existing tokens never share a
 * family.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('family_id')->nullable()->index();
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
        });

        DB::table('personal_access_tokens')
            ->whereNull('family_id')
            ->update(['family_id' => DB::raw('id')]);
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['family_id']);
            $table->dropColumn(['family_id', 'rotated_at', 'revoked_at']);
        });
    }
};
