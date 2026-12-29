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

    /**
     * Cursor-mode reads ignore rows whose `created_at` is younger than this.
     * `seq` is handed out before commit, so a transaction that inserted with
     * seq=10 can commit after one that inserted seq=11; a poll in between
     * would otherwise store next_cursor=11 and never return seq=10. Waiting a
     * couple of seconds for inserts to settle removes that race for this
     * single-statement write path (issue #2232).
     */
    private const CURSOR_SAFETY_SECONDS = 2;

    #[QueryParameter('per_page', type: 'integer', description: 'Number of results per page (1-100). Defaults to 20.', default: 20, infer: false)]
    #[QueryParameter('cursor', type: 'integer', description: 'Forward cursor from meta.next_cursor (the notification seq). Wins over since when present. Only rows older than the 2-second safety window are returned.', infer: false)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $userId = Auth::id();

        $validated = $request->validate([
            // ISO8601 (or any strtotime-parseable) timestamp. Rejecting the
            // future keeps a clock-skewed cursor from pinning the window open.
            'since' => ['nullable', 'date', 'before_or_equal:now'],
            // #2232: strict positive integer, same 422 contract as per_page.
            // `numeric` is load-bearing: `min` only compares numerically when
            // a numeric/integer rule is present, otherwise "-1" passes as a
            // two-character string.
            'cursor' => ['nullable', new StrictInteger, 'numeric', 'min:1'],
            // T4 (#2211): strict positive integer, capped at 100.
            'per_page' => ['sometimes', new StrictInteger, new PerPage(100)],
        ]);

        $perPage = min($request->integer('per_page', self::POLL_LIMIT), 100);

        $since = isset($validated['since'])
            ? Carbon::parse($validated['since'])->setTimezone(config('app.timezone'))
            : null;

        $cursor = isset($validated['cursor']) ? (int) $validated['cursor'] : null;

        // A `since` older than the retention window points at rows the sweep
        // may already have deleted. A cursor whose row is gone for this user
        // (swept, or never theirs) cannot be replayed incrementally either.
        // Both answer with a full resync (newest-first page 1) and a flag, so
        // the client resets instead of silently missing rows.
        $resync = $since !== null && $since->lt(now()->subDays(self::RETENTION_DAYS));

        if (! $resync && $cursor !== null) {
            $resync = ! Notification::where('user_id', $userId)
                ->where('seq', $cursor)
                ->exists();
        }

        if ($resync) {
            $notifications = Notification::where('user_id', $userId)
                ->orderByDesc('created_at')
                // The resync contract is newest-first page 1: a stale `page`
                // must neither select this response's page nor ride along on
                // its links.
                ->paginate($perPage, ['*'], 'page', 1)
                // The cursor is what triggered the resync, so it must not ride
                // along on the generated page links: following `next` would
                // re-enter this branch and replay page 1 forever. Everything
                // else (notably `per_page`) is preserved.
                ->appends($request->except(['since', 'cursor', 'page']));

            return NotificationResource::collection($notifications)
                ->additional(['meta' => ['resync' => true]]);
        }

        // Without either cursor keep the historical contract untouched: newest
        // first, paginated, so old clients and the existing docs stay valid.
        if ($since === null && $cursor === null) {
            $notifications = Notification::where('user_id', $userId)
                ->orderByDesc('created_at')
                ->paginate($perPage)
                ->withQueryString();

            return NotificationResource::collection($notifications);
        }

        // Cursor mode: `seq` is the monotonic insertion order, so advancing on
        // it cannot get stuck on a same-second burst the way `created_at` alone
        // could (#2232). `cursor` wins over `since`, which then only fed the
        // retention guard above. The safety window keeps an insert that got a
        // seq but has not committed yet from being skipped forever.
        $query = Notification::where('user_id', $userId);

        if ($cursor !== null) {
            $query->where('seq', '>', $cursor)
                ->where('created_at', '<=', now()->subSeconds(self::CURSOR_SAFETY_SECONDS))
                ->orderBy('seq');
        } else {
            // Legacy `since` mode: ascending so a client walking the cursor
            // forward never skips rows older than the first page. `>=` stays
            // inclusive and same-second rows tie-break on `seq` (insertion
            // order), which is what makes next_cursor able to reach the rest
            // of a same-second page. The client still dedupes by `id`.
            $query->where('created_at', '>=', $since)
                ->orderBy('created_at')
                ->orderBy('seq');
        }

        $rows = $query->limit($perPage + 1)->get();

        $hasMore = $rows->count() > $perPage;
        $rows = $rows->take($perPage)->values();

        $nextSince = $rows->isNotEmpty() ? $rows->last()->created_at : $since;
        // An empty cursor page keeps the caller where it was; an empty legacy
        // page has nothing to advance to. Both guarantee `has_more = false`.
        $nextCursor = $rows->isNotEmpty() ? (int) $rows->last()->seq : $cursor;

        return NotificationResource::collection($rows)
            ->additional([
                'meta' => [
                    'next_since' => $nextSince?->toISOString(),
                    'next_cursor' => $nextCursor,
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
