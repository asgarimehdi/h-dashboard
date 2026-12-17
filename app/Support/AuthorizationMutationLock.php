<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Issue #2327 — one transaction-scoped serialization point for every write
 * that changes who holds a role/permission or what permissions a role carries.
 *
 * The revocation paths (`roles/index`, `permissions/index`) capture holder
 * sets to revoke, while the assignment path (`users/index`) rewrites the
 * pivots. Without a shared lock an assignment can commit between holder
 * capture and the revocation, leaving the new holder's token alive with an
 * ability that was just removed. Taking this lock in both directions closes
 * that window; holders are still re-read under the lock inside the mutation
 * transaction.
 *
 * The issue number is arbitrary but unique: the only other advisory lock in
 * the application is `UnitReparentService::HIERARCHY_LOCK_KEY` (2273) — grep
 * before reusing a key. Must be called inside a DB transaction; the lock is
 * released automatically on commit/rollback.
 */
final class AuthorizationMutationLock
{
    public const int KEY = 2327;

    public static function acquire(): void
    {
        DB::statement('SELECT pg_advisory_xact_lock(?)', [self::KEY]);
    }
}
