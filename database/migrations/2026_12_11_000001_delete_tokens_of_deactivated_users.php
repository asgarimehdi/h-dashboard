<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Issue #2210 — backfill for accounts deactivated before the fix.
 *
 * `users.index::delete()` now deletes the user's API tokens in the same
 * transaction as the soft delete. Accounts trashed before that change still
 * hold live `personal_access_tokens` rows, so a later `restore()` would
 * silently re-arm the tokens minted before deactivation. This one-off sweep
 * removes those rows; it is a no-op when no user is trashed.
 *
 * This is a data migration: revoked credentials must never be resurrected by
 * a rollback, so `down()` is deliberately empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('personal_access_tokens')
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn(
                'tokenable_id',
                DB::table('users')->whereNotNull('deleted_at')->select('id'),
            )
            ->delete();
    }

    public function down(): void
    {
        // Intentionally empty: deleted credentials are not recoverable.
    }
};
