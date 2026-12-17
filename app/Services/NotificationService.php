<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Notification as NotificationModel;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationService
{
    /**
     * Create a notification for a user.
     *
     * `$dedupeKey` is the identity of the event that produced the notification,
     * not a hash of its content: every retry (or duplicate delivery) of the same
     * event must pass the same key, and different events must pass different
     * keys. A second send with the same key on the same user returns the row
     * that already exists instead of inserting another one.
     *
     * Rules:
     * - Empty string is treated as "no key" (falls back to a plain insert).
     * - The key is at most 191 characters; longer keys are rejected with an
     *   InvalidArgumentException rather than silently truncated.
     * - There is no separate TTL: the key lives exactly as long as its
     *   notification row (CleanNotificationsJob deletes both together), so any
     *   time window belongs in the key itself.
     */
    public static function send(
        int $userId,
        string $type,
        string $title,
        ?string $body = null,
        string $icon = 'o-bell',
        string $color = 'text-info',
        ?string $url = null,
        ?array $data = null,
        ?string $dedupeKey = null,
    ): NotificationModel {
        if ($dedupeKey === '') {
            $dedupeKey = null;
        }

        if ($dedupeKey !== null && mb_strlen($dedupeKey) > 191) {
            throw new \InvalidArgumentException('Notification dedupe key must be 191 characters or fewer.');
        }

        $attributes = [
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'icon' => $icon,
            'color' => $color,
            'url' => $url,
            'data' => $data,
        ];

        if ($dedupeKey === null) {
            $notification = NotificationModel::create($attributes);
        } else {
            $notification = NotificationModel::query()->firstOrCreate(
                ['user_id' => $userId, 'dedupe_key' => $dedupeKey],
                $attributes,
            );
        }

        // Issue #393: invalidate the bell component cache for the recipient.
        // Deliberately unconditional (also on the deduped path) and deliberately
        // not made non-fatal: a failed invalidation throws, and the retry hits
        // the existing row again and repairs the stale cache. Issue #1348:
        // the invalidation is a version bump on the `notifications` namespace
        // the bell reads, not a key forget — and on `tools_stats`, whose
        // counts include this row. #2305: defer the bumps to afterCommit so
        // callers can write a comment/reaction and its notifications in one
        // transaction (and a rollback leaves the bell cache untouched).
        DB::afterCommit(function (): void {
            $cache = app(CacheInvalidationServiceInterface::class);
            $cache->increment('notifications');
            $cache->increment('tools_stats');
        });

        return $notification;
    }

    public static function notifyUnit(int $unitId, string $type, string $title, ?string $body = null, ?string $url = null): void
    {
        // #1927: resolve recipients with the same base scope definition as
        // AccessService::accessibleUnitIds() — a pivot row for this unit, or,
        // only when the user has no pivot row at all, the person's HR unit.
        // The two halves MUST stay grouped: an ungrouped orWhere would break
        // precedence and drop the whereDoesntHave('units') condition.
        $userIds = User::query()
            ->where(function ($q) use ($unitId): void {
                $q->whereHas('units', fn ($q) => $q->where('units.id', $unitId))
                    ->orWhere(function ($q) use ($unitId): void {
                        $q->whereDoesntHave('units')
                            ->whereHas('person', fn ($q) => $q->where('u_id', $unitId));
                    });
            })
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        // Batch insert for better performance (must include UUID since insert()
        // bypasses model boot). It also bypasses Eloquent events entirely — no
        // model is instantiated, so no observer/listener/broadcast fires after
        // it; if Notification ever gains one, this path silently skips it and
        // needs its own review.
        $notifications = $userIds->map(fn ($userId) => [
            'id' => Str::uuid(),
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'icon' => 'o-ticket',
            'color' => 'text-info',
            'url' => $url,
            'created_at' => now(),
            'updated_at' => now(),
        ])->toArray();

        Notification::insert($notifications);

        // Issue #393: invalidate the bell cache for all recipients. Issue #1304:
        // defer the Redis round-trips behind afterCommit so they never run while
        // a transaction is open (and are dropped on rollback). Outside a
        // transaction afterCommit runs immediately, keeping the old behaviour.
        // Issue #1348: one version bump covers every recipient — the
        // `notifications` namespace is global, not per-user — and the
        // `tools_stats` counts move with these rows too.
        DB::afterCommit(function () {
            $cache = app(CacheInvalidationServiceInterface::class);
            $cache->increment('notifications');
            $cache->increment('tools_stats');
        });
    }
}
