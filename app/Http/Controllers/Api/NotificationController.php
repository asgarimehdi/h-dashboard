<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use App\Rules\PerPage;
use App\Rules\StrictInteger;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class NotificationController extends Controller
{
    /**
     * Notifications older than this are swept by CleanNotificationsJob, so a
     * `since` cursor below the window can no longer be trusted: the client is
     * told to resync from the newest page instead (issue #2141).
     */
    private const RETENTION_DAYS = 7;

    /**
     * Default rows returned per poll; `?per_page=` may lower or raise it up to
     * the API-wide cap of 100 (T4, #2211).
     */
    private const POLL_LIMIT = 20;

    #[QueryParameter('per_page', type: 'integer', description: 'Number of results per page (1-100). Defaults to 20.', default: 20, infer: false)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $userId = Auth::id();

        $validated = $request->validate([
            // ISO8601 (or any strtotime-parseable) timestamp. Rejecting the
            // future keeps a clock-skewed cursor from pinning the window open.
            'since' => ['nullable', 'date', 'before_or_equal:now'],
            // T4 (#2211): strict positive integer, capped at 100.
            'per_page' => ['sometimes', new StrictInteger, new PerPage(100)],
        ]);

        $perPage = min($request->integer('per_page', self::POLL_LIMIT), 100);

        $since = isset($validated['since'])
            ? Carbon::parse($validated['since'])->setTimezone(config('app.timezone'))
            : null;

        // A cursor older than the retention window points at rows the sweep may
        // already have deleted. Answer with a full resync (newest-first page 1)
        // and flag it, so the client resets instead of silently missing rows.
        if ($since !== null && $since->lt(now()->subDays(self::RETENTION_DAYS))) {
            $notifications = Notification::where('user_id', $userId)
                ->orderByDesc('created_at')
                ->paginate($perPage)
                // The cursor is what triggered the resync, so it must not ride
                // along on the generated page links: following `next` would
                // re-enter this branch and replay page 1 forever. Everything
                // else (notably `per_page`) is preserved.
                ->appends($request->except('since'));

            return NotificationResource::collection($notifications)
                ->additional(['meta' => ['resync' => true]]);
        }

        // Without `since` keep the historical contract untouched: newest first,
        // paginated, so old clients and the existing docs stay valid.
        if ($since === null) {
            $notifications = Notification::where('user_id', $userId)
                ->orderByDesc('created_at')
                ->paginate($perPage)
                ->withQueryString();

            return NotificationResource::collection($notifications);
        }

        // `since` mode: ascending so a client walking the cursor forward never
        // skips rows that were older than the first page. `>=` is inclusive;
        // created_at has second precision, so the client dedupes same-second
        // rows by `id` (contract in references/api-endpoints.md).
        $rows = Notification::where('user_id', $userId)
            ->where('created_at', '>=', $since)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($perPage + 1)
            ->get();

        $hasMore = $rows->count() > $perPage;
        $rows = $rows->take($perPage)->values();

        $nextSince = $rows->last()->created_at ?? $since;

        return NotificationResource::collection($rows)
            ->additional([
                'meta' => [
                    'next_since' => $nextSince->toISOString(),
                    'has_more' => $hasMore,
                ],
            ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $userId = Auth::id();

        // count alone is an unsafe validator: reading one row while another
        // arrives keeps the number identical while the payload changed. Fold in
        // MAX(created_at) of the unread set (issue #2141). The user id salts the
        // hash so two users can never share a validator and steal a 304.
        $stats = Notification::where('user_id', $userId)
            ->where('is_read', false)
            ->selectRaw('COUNT(*) AS aggregate, MAX(created_at) AS latest')
            ->first();

        $count = (int) ($stats?->getAttribute('aggregate') ?? 0);
        $latest = (string) ($stats?->getAttribute('latest') ?? '');
        $etag = sha1($userId.'|'.$count.'|'.$latest);

        $response = response()
            ->json(['count' => $count])
            ->setEtag($etag)
            // Per-user payload: never let a shared proxy hand one caller's
            // 200/304 to another. A 304 still spends the caller's 60/min
            // budget — this is a payload optimisation, not a rate-limit fix.
            ->header('Cache-Control', 'private, must-revalidate')
            ->header('Vary', 'Authorization');

        // Symfony flips the status to 304 and drops the body when the
        // If-None-Match validator matches; callers get a cheap empty response.
        $response->isNotModified($request);

        return $response;
    }

    public function markAsRead(string $id): JsonResponse
    {
        $userId = Auth::id();
        $notification = Notification::where('id', $id)
            ->where('user_id', $userId)
            ->firstOrFail();

        $notification->markAsRead();

        return response()->json(['success' => true]);
    }

    public function markAllRead(): JsonResponse
    {
        Notification::markAllAsRead();

        return response()->json(['success' => true]);
    }
}
