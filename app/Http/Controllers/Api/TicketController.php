<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UnitScopedRequest;
use App\Http\Resources\TicketDetailResource;
use App\Http\Resources\TicketResource;
use App\Jobs\SendNotificationJob;
use App\Models\Attachment;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use App\Rules\PerPage;
use App\Rules\StrictInteger;
use App\Rules\TicketTargetUnit;
use App\Services\AccessService;
use App\Services\ActivityLogService;
use App\Services\NotificationService;
use App\Services\TicketTransitionFailure;
use App\Services\TicketTransitionService;
use App\Support\ActorLabel;
use App\Traits\TicketsQueryScopes;
use Closure;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TicketController extends Controller
{
    use TicketsQueryScopes;

    /**
     * #1608: outcomes of atomicTransition(). The caller maps them to the
     * existing 403/422 responses — the Flutter app depends on those codes and
     * messages, so the helper must not collapse assignee drift into status
     * drift.
     */
    private const TRANSITION_OK = 'ok';

    private const TRANSITION_NOOP = 'noop';

    private const TRANSITION_ASSIGNEE_MISMATCH = 'assignee-mismatch';

    private const TRANSITION_STATUS_MISMATCH = 'status-mismatch';

    private const TRANSITION_CLOSED = 'closed';

    private const TRANSITION_MISSING = 'missing';

    private const TRANSITION_OUT_OF_SCOPE = 'out-of-scope';

    /**
     * #2483: the assignee lost eligibility between the pre-lock check and the
     * locked write — mapped by assign() to the same 403 as the pre-check.
     */
    private const TRANSITION_ASSIGNEE_INELIGIBLE = 'assignee-ineligible';

    /**
     * #1751: explicit column list for the ticket LIST payload. `content` is a
     * TEXT column (up to 20000 chars on write) that `TicketResource` never
     * returns — the list resource deliberately omits it (#1189). `task_id`,
     * `schedule_id` and `archived_at` are internal bookkeeping and equally
     * unread here. Field names in the payload are unchanged.
     *
     * Must stay in sync with TicketResource::toArray() and keep every key an
     * eager load matches on (`user_id`, `unit_id`, `current_assignee_id`) —
     * a missing FK column silently nulls the relation.
     */
    private const TICKET_LIST_COLUMNS = [
        'id', 'ticket_code', 'subject', 'priority', 'status',
        'user_id', 'unit_id', 'current_assignee_id',
        'deadline', 'accepted_at', 'completed_at', 'created_at', 'updated_at',
    ];

    /**
     * #1965: mirrors the web detail modals' activity cap (#1176).
     * TicketsInboxFlow's constant is private and PHP forbids accessing a trait
     * constant through the trait name, so the value is duplicated here on
     * purpose; hoisting it to a shared class is a follow-up, not this fix.
     */
    private const ACTIVITY_HISTORY_LIMIT = 50;

    /**
     * #2139: the destination picker for a token that cannot call
     * `GET /api/units` (a `user`-role token holds `create_ticket` only).
     *
     * Eligibility only — the same shared predicate as `TicketTargetUnit`, NOT
     * the caller's scope — because forwarding is deliberately cross-unit
     * (#818). The caller's own unit is hidden exactly as the web picker hides
     * it, and `store()` rejects it for the same reason. The compatibility test
     * pins that every id this returns is accepted by `POST /api/tickets`.
     */
    public function targetUnits(UnitScopedRequest $request): JsonResponse
    {
        $ownUnitId = $request->user()->person?->u_id;

        $query = TicketTargetUnit::eligibleUnits();

        if ($ownUnitId) {
            $query->whereKeyNot($ownUnitId);
        }

        $units = $query
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => $unit->name,
            ])
            ->values();

        return response()->json(['data' => $units]);
    }

    /**
     * #2139: the assignable-user picker for `POST /api/tickets/{ticket}/assign`.
     *
     * Membership is `user_units` only (#1830). An id is listed only when it
     * satisfies BOTH halves of the shared assign predicate that `assign()`
     * applies (owner decision on #2240, option A), evaluated over the whole
     * membership set and not necessarily one unit row:
     *
     * - one membership falls inside the caller's scope (#205/#2139), AND
     * - one membership lets the assignee act on the ticket's unit — i.e. the
     *   ticket unit is in `AccessService::freshAccessibleUnitIds($assignee)`.
     *
     * Without the second half the picker offered dead-end assignees: the
     * recipient's own `show()`/`accept()`/`complete()` gates rejected the
     * ticket. The two conditions may be met by different membership rows, so
     * they stay two separate `whereHas('units')` clauses.
     * `Unit::baseUnitIdsCovering()` is the exact inverse of `descendantIds()`'s
     * `is_active` semantics, so this list and `assigneeCanActOnTicket()` cannot
     * drift apart on the inactive-seed / inactive-intermediate cases.
     *
     * Person rows are eager-loaded and the display name is built from
     * `f_name`/`l_name` — never `User::name`, which caches into the caller's
     * session and costs one query per user.
     */
    public function assignees(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        // Read path: out-of-scope is a 404 (API audit), never a 403 that
        // confirms the ticket exists.
        $result = $request->assertVisibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        $accessibleIds = $request->accessibleIds();
        $actionUnitIds = Unit::baseUnitIdsCovering((int) $ticket->unit_id);

        $users = User::query()
            ->select(['users.id', 'users.n_code'])
            ->whereHas('units', fn (Builder $query) => $query->whereIn('units.id', $accessibleIds))
            ->whereHas('units', fn (Builder $query) => $query->whereIn('units.id', $actionUnitIds))
            // A user row without a Person cannot produce a display name; it is
            // not a usable assignee either (the name would be a placeholder).
            ->whereHas('person')
            ->with(['person:id,n_code,f_name,l_name', 'permissions', 'roles.permissions'])
            ->orderBy('users.id')
            ->get()
            ->filter(fn (User $user): bool => $this->assigneeHasRequiredPermissions($user))
            ->values()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => trim($user->person->f_name.' '.$user->person->l_name) ?: 'کاربر بدون پروفایل',
            ])
            ->values();

        return response()->json(['data' => $users]);
    }

    /**
     * #2139: the canonical priority and status vocabularies with their Persian
     * labels, so the app does not hard-code either list. Both maps live on the
     * model, next to the values they label.
     */
    public function meta(): JsonResponse
    {
        return response()->json([
            'priorities' => $this->labelOptions(Ticket::PRIORITY_LABELS),
            'statuses' => $this->labelOptions(Ticket::STATUS_LABELS),
        ]);
    }

    /**
     * @param  array<string, string>  $labels
     * @return array<int, array{value: string, label: string}>
     */
    private function labelOptions(array $labels): array
    {
        $options = [];

        foreach ($labels as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * #2240: the write-side half of the assign predicate — can this assignee
     * act on the ticket's unit at all? The recipient's action gates
     * (`show()`/`accept()`/`complete()`) all require the ticket unit in their
     * scope, so an assignee who fails this would receive a dead-end ticket.
     *
     * `freshAccessibleUnitIds()`, never `accessibleUnitIds()`: the latter uses
     * the CALLER's `session('current_unit_id')` as its base and would answer
     * for the wrong user in a queue/other-user context. Membership is
     * `user_units` only (#1830); `[]` means "in scope of nothing" and the
     * check stays unconditional (fail-closed).
     */
    private function assigneeCanActOnTicket(User $assignee, int $unitId): bool
    {
        return in_array(
            $unitId,
            app(AccessService::class)->freshAccessibleUnitIds($assignee),
            true,
        );
    }

    /**
     * #2483: the one definition of assignee eligibility, shared by the pre-lock
     * pre-check and the under-lock re-check so the two cannot drift. The unit
     * is explicit: pre-lock callers pass the bound ticket's unit, the locked
     * re-check passes the locked row's unit. Membership reads from `user_units`
     * on the passed instance; Spatie's permission check reads freshly when the
     * instance is fresh (no eager `roles`/`permissions` loaded).
     *
     * @param  array<int|string>  $accessibleUnitIds
     */
    private function assigneeIsEligibleForUnit(User $assignee, int $unitId, array $accessibleUnitIds): bool
    {
        if ($assignee->trashed()) {
            return false;
        }

        $assigneeUnitIds = $assignee->units()->pluck('units.id')->toArray();

        return ! empty(array_intersect($assigneeUnitIds, $accessibleUnitIds))
            && $this->assigneeCanActOnTicket($assignee, $unitId)
            && $this->assigneeHasRequiredPermissions($assignee);
    }

    /**
     * #2467: the shared permission half of the assign predicate — the same
     * two gates the recipient needs to see and finish the ticket:
     * `view_assigned_tickets|view_all_tickets` AND
     * `create_ticket|manage_unit_tickets`. Spatie's `hasAnyPermission()` checks
     * direct and role-granted permissions alike.
     */
    private function assigneeHasRequiredPermissions(User $assignee): bool
    {
        return $assignee->hasAnyPermission(['view_assigned_tickets', 'view_all_tickets'])
            && $assignee->hasAnyPermission(['create_ticket', 'manage_unit_tickets']);
    }

    #[QueryParameter('per_page', type: 'integer', description: 'Number of results per page (1-100). Defaults to 20.', default: 20, infer: false)]
    public function index(UnitScopedRequest $request): AnonymousResourceCollection
    {
        // #2145: `assigned_to_me` is validated as a boolean so `?assigned_to_me=0`
        // means "off" — the old filled() check treated the string "0" as
        // present and activated "only mine". `unit_id` stays a raw filter on the
        // fail-closed scope below (empty page, never a 403), matching
        // PersonController. `search` reuses the web ticket search.
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(Ticket::STATUSES)],
            'priority' => ['sometimes', Rule::in(Ticket::PRIORITIES)],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'unit_id' => ['sometimes', 'nullable', 'integer'],
            'assigned_to_me' => ['sometimes', 'nullable', 'boolean'],
            // T4 (#2211): strict positive integer, capped at 100. `StrictInteger`
            // rejects booleans/floats/decimal strings; `PerPage` owns the
            // 1..100 bound (422 rather than a silent clamp).
            'per_page' => ['sometimes', new StrictInteger, new PerPage(100)],
        ]);

        $user = $request->user();

        // #2144: actor relations go through ActorLabel so every row carries a
        // flat display name and a soft-deleted account still resolves (with its
        // real name + `is_active: false`). Both eager loads are column-bounded
        // and stay a constant number of queries regardless of the row count.
        $query = Ticket::whereIn('unit_id', $request->accessibleIds())
            ->select(self::TICKET_LIST_COLUMNS)
            ->with([
                'unit:id,name',
                'user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'assignee' => fn ($q) => ActorLabel::eagerLoadActor($q),
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->priority);
        }

        if ($request->filled('search')) {
            // #2145: exactly the web inbox arms — `applyTicketSearch()` folds
            // both the term and the stored columns (ZWNJ, Arabic yeh/kaf,
            // Persian digits) and escapes LIKE wildcards. `content` is
            // deliberately not searched: it is not in the list payload, and
            // the web monitoring page does not search it either. Case stays
            // byte-sensitive like the web search, so a lowercase code misses.
            $this->applyTicketSearch($query, (string) $validated['search'], ['subject', 'ticket_code']);
        }

        if ($request->filled('unit_id')) {
            $query->where('unit_id', $validated['unit_id']);
        }

        if ($request->boolean('assigned_to_me')) {
            $query->where('current_assignee_id', $user->id);
        }

        $perPage = min($request->integer('per_page', 20), 100);
        $tickets = $query->latest()->paginate($perPage)->withQueryString();

        return TicketResource::collection($tickets);
    }

    /**
     * @response array{data: TicketDetailResource}
     */
    public function show(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        // Read path: out-of-scope is a 404 (API audit).
        $result = $request->assertVisibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        return response()->json([
            'data' => new TicketDetailResource($ticket->load([
                'unit:id,name',
                'user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'assignee' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'activities' => fn ($q) => $q->latest('id')->limit(self::ACTIVITY_HISTORY_LIMIT),
                'activities.user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'attachments',
            ])),
        ]);
    }

    // #2281: Scramble cannot infer a type from the custom StrictInteger rule,
    // so keep the request schema `integer` instead of falling back to string.
    /**
     * @response array{success: true, data: TicketDetailResource}
     */
    #[BodyParameter('unit_id', type: 'integer')]
    public function store(UnitScopedRequest $request): JsonResponse
    {
        $ownUnitId = $request->user()?->person?->u_id;

        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'content' => 'required|string|max:20000',
            'priority' => ['required', Rule::in(Ticket::PRIORITIES)],
            'unit_id' => [
                // #2173: the type rule must stop validation before the custom
                // rule runs; without `bail` Laravel runs every rule and the
                // custom rule used to reach the DB with the raw value.
                // #2281: `StrictInteger` rejects JSON `true` (which `integer`
                // accepted as id=1) before `TicketTargetUnit`.
                'bail',
                'required',
                new StrictInteger,
                new TicketTargetUnit,
                // #2139: same rule as the web picker — you cannot open a
                // ticket on your own unit. Sending to another eligible unit
                // is intentional and cross-unit (#818).
                function (string $attribute, mixed $value, Closure $fail) use ($ownUnitId): void {
                    if ($ownUnitId && (int) $value === (int) $ownUnitId) {
                        $fail('شما نمی‌توانید به واحد خودتان تیکت ارسال کنید.');
                    }
                },
            ],
            'deadline' => 'nullable|date',
            // #2140: the reporter's only path to send a photo. Same allowlist
            // and 5MB cap as the web create form; a new ticket has no existing
            // attachments, so `max:5` on the array is also the per-ticket total.
            'files' => 'nullable|array|max:'.Attachment::MAX_PER_TICKET,
            'files.*' => 'file|mimes:jpg,jpeg,png,pdf,zip,rar|max:5120',
        ]);

        // #2139: `assertAccessibleUnit()` was removed from this write.
        // Eligibility (the shared `TicketTargetUnit` rule) is the only gate, so
        // `GET /api/tickets/target-units` and this endpoint agree: forwarding
        // is intentionally cross-unit (#818), and the web path never scoped it.

        $files = $request->file('files') ?? [];
        unset($validated['files']);

        // #1303/#1615: files are written BEFORE the transaction (off the DB
        // lock) and deleted on every failure path, so a rollback never leaves
        // an orphan on the private disk.
        $storedFiles = [];

        try {
            foreach ($files as $file) {
                $fileName = Attachment::normalizeFileName($file->getClientOriginalName());
                $path = $file->store('attachments', 'local');

                if ($path === false) {
                    Storage::disk('local')->delete(array_filter(array_column($storedFiles, 'path')));
                    Log::error('Failed to store ticket attachment on disk.', [
                        'user_id' => $request->user()->id,
                        'file_name' => $fileName,
                    ]);

                    return response()->json(['message' => 'Failed to store the uploaded file.'], 500);
                }

                $storedFiles[] = [
                    'path' => $path,
                    'file_name' => $fileName,
                    'file_size' => $file->getSize(),
                ];
            }

            $ticket = DB::transaction(function () use ($validated, $request, $storedFiles): Ticket {
                // #2344 (F10): re-check destination eligibility on the locked
                // row inside the create transaction, mirroring #2307 forward.
                $targetUnit = TicketTransitionService::lockTargetUnit((int) $validated['unit_id']);

                if ($targetUnit === null) {
                    throw ValidationException::withMessages(['unit_id' => TicketTargetUnit::MISSING_REFUSAL]);
                }

                if (! TicketTargetUnit::isEligible($targetUnit)) {
                    throw ValidationException::withMessages(['unit_id' => TicketTargetUnit::INELIGIBLE_REFUSAL]);
                }

                $ticket = Ticket::create([
                    ...$validated,
                    'ticket_code' => 'T-'.strtoupper(Str::random(8)),
                    'user_id' => $request->user()->id,
                    'status' => 'created',
                ]);

                // #2140: mirror the web create form — files sent WITH the
                // ticket belong to the `created` activity, never
                // `activity_id = null`. #2242: the activity is unconditional,
                // so an attachment-less API ticket still starts its timeline.
                $activity = $ticket->activities()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'created',
                    'description' => 'تیکت ایجاد شد و به واحد '.$ticket->unit->name.' اختصاص یافت.',
                    'to_unit_id' => $ticket->unit_id,
                    'is_internal' => false,
                ]);

                foreach ($storedFiles as $stored) {
                    $ticket->attachments()->create([
                        'user_id' => $request->user()->id,
                        'activity_id' => $activity->id,
                        'file_path' => $stored['path'],
                        'file_name' => $stored['file_name'],
                        'file_size' => $stored['file_size'],
                    ]);
                }

                // #2242: mirror the web create path inside the transaction —
                // a failed notification fan-out must roll the ticket back
                // instead of leaving it created silently (#818/#2143).
                ActivityLogService::created(
                    $ticket,
                    "ایجاد تیکت {$ticket->ticket_code} به واحد ".$ticket->unit->name
                );

                NotificationService::notifyUnit(
                    $ticket->unit_id,
                    'ticket_created',
                    'تیکت جدید دریافت شد',
                    "تیکت #{$ticket->ticket_code} با موضوع: {$ticket->subject}",
                    '/tickets/inbox'
                );

                return $ticket;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete(array_filter(array_column($storedFiles, 'path')));
            throw $e;
        }

        $ticket->load(['unit:id,name']);

        if ($storedFiles !== []) {
            $ticket->load('attachments');
        }

        return response()->json([
            'success' => true,
            'data' => new TicketDetailResource($ticket->load([
                'user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'assignee' => fn ($q) => ActorLabel::eagerLoadActor($q),
            ])),
        ], 201);
    }

    /**
     * @response array{success: true, data: TicketDetailResource}
     */
    public function update(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        $result = $request->assertAccessibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        $validated = $request->validate([
            'subject' => 'sometimes|required|string|max:255',
            'content' => 'sometimes|required|string|max:20000',
            'priority' => ['sometimes', 'required', Rule::in(Ticket::PRIORITIES)],
            'deadline' => 'nullable|date',
        ]);

        // #1633: a closed ticket is immutable. Same locked-row guard as assign()
        // (#1608) — a pre-check on the bound model would leave the same
        // check-then-act window a concurrent complete()/reject() can slip through.
        //
        // #2453: the diff against the validated payload is taken on the locked
        // row BEFORE any write, so a same-value or empty retry is a true no-op
        // (no updated_at bump, Activity or notification) and a real edit's
        // before/after cannot come from the stale pre-lock bound model.
        $actorId = (int) $request->user()->id;
        $activityId = 0;
        /** @var int|null $creatorId */
        $creatorId = null;
        /** @var int|null $assigneeId */
        $assigneeId = null;
        $changedFieldsText = '';

        $transition = $this->atomicTransition(
            $ticket,
            [],
            $validated,
            rejectClosed: true,
            accessibleUnitIds: $request->accessibleIds(),
            noopWhen: fn (object $row): bool => $this->ticketUpdateChanges($row, $validated) === [],
            afterWrite: function (object $lockedRow) use (
                $ticket,
                $actorId,
                $validated,
                &$activityId,
                &$creatorId,
                &$assigneeId,
                &$changedFieldsText,
            ): void {
                $changes = $this->ticketUpdateChanges($lockedRow, $validated);
                $changedFieldsText = implode('، ', $this->ticketUpdateFieldLabels($changes));

                $creatorId = ($lockedRow->user_id ?? null) === null ? null : (int) $lockedRow->user_id;
                $assigneeId = ($lockedRow->current_assignee_id ?? null) === null
                    ? null
                    : (int) $lockedRow->current_assignee_id;

                $activity = $ticket->activities()->create([
                    'user_id' => $actorId,
                    'action' => 'updated',
                    'description' => $this->ticketUpdateDescription($changes),
                ]);

                $activityId = (int) $activity->id;
            },
        );

        if ($transition === self::TRANSITION_OUT_OF_SCOPE) {
            return response()->json(['message' => 'Unit not accessible.'], 403);
        }

        if ($transition === self::TRANSITION_MISSING) {
            return response()->json(['message' => 'Ticket no longer exists.'], 422);
        }

        if ($transition !== self::TRANSITION_OK && $transition !== self::TRANSITION_NOOP) {
            return response()->json(['message' => 'Closed tickets cannot be edited.'], 422);
        }

        // #2453: creator + current assignee, both from the locked row, exclude
        // the actor, dedupe and skip nulls. The dedupe key is the update
        // Activity (one per real edit), like #2434 assign. atomicTransition()
        // has already committed here; a dispatch failure must not turn the
        // committed edit into a 500.
        if ($transition === self::TRANSITION_OK && $activityId > 0) {
            $recipientIds = [];

            foreach ([$creatorId, $assigneeId] as $recipientId) {
                if ($recipientId === null
                    || $recipientId === $actorId
                    || in_array($recipientId, $recipientIds, true)) {
                    continue;
                }

                $recipientIds[] = $recipientId;
            }

            foreach ($recipientIds as $recipientId) {
                try {
                    SendNotificationJob::dispatch(
                        $recipientId,
                        'ticket_updated',
                        'تیکت ویرایش شد',
                        "تیکت #{$ticket->ticket_code} ویرایش شد - فیلدهای تغییرکرده: {$changedFieldsText}",
                        'o-ticket',
                        'text-info',
                        route('tickets.inbox', $ticket->id),
                        ['ticket_id' => (int) $ticket->id],
                        "ticket_updated:{$ticket->id}:{$activityId}",
                    );
                } catch (\Throwable $e) {
                    Log::error('Ticket update notification dispatch failed', [
                        'ticket_id' => (int) $ticket->id,
                        'recipient_id' => $recipientId,
                        'activity_id' => $activityId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return response()->json([
            'success' => true,
            'data' => new TicketDetailResource($ticket->fresh()->load([
                'unit:id,name',
                'user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'assignee' => fn ($q) => ActorLabel::eagerLoadActor($q),
            ])),
        ]);
    }

    /**
     * @response array{success: true}
     */
    public function destroy(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        $result = $request->assertAccessibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        // #1683: a closed ticket is not deletable — the same one-way rule (#929)
        // every other ticket write enforces (#1608, #1633). The check and the
        // delete share ONE transaction on the locked row; a pre-check followed
        // by a delete outside the lock would reopen the check-then-act window a
        // concurrent complete()/reject()/archive can slip through.
        $outcome = $this->atomicDelete($ticket, $request->accessibleIds());

        if ($outcome === self::TRANSITION_OUT_OF_SCOPE) {
            return response()->json(['message' => 'Unit not accessible.'], 403);
        }

        if ($outcome === self::TRANSITION_MISSING) {
            return response()->json(['message' => 'Ticket no longer exists.'], 422);
        }

        if ($outcome !== self::TRANSITION_OK) {
            return response()->json(['message' => 'Closed tickets cannot be deleted.'], 422);
        }

        return response()->json(['success' => true]);
    }

    /**
     * @response array{success: true, data: TicketDetailResource}
     */
    public function assign(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        $result = $request->assertAccessibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        // #2192: the type rule gates `exists` (the raw value used to reach the
        // verifier and 500); `bail` keeps the 422 to one message.
        // #2281: `StrictInteger` rejects JSON `true` (which `integer` accepted
        // as user id=1) before `exists`.
        $validated = $request->validate([
            'assignee_id' => ['bail', 'required', new StrictInteger, Rule::exists('users', 'id')->whereNull('deleted_at')],
        ]);

        $assignee = User::with('person:n_code,f_name,l_name')->find($validated['assignee_id']);

        // #1857: defense in depth. Step 1 already rejects a deactivated id, but a
        // soft delete landing between the validation query and this lookup would
        // leave $assignee null and turn the #205 scope check below into a 500.
        if ($assignee === null) {
            return response()->json(['message' => 'Assignee is deactivated or does not exist.'], 422);
        }

        // Issue #205: the assignee must belong to the caller's organizational
        // scope. #2139: `user_units` is the only source (#1830) — a person's HR
        // `u_id` is not a grant.
        // #2240: that intersection alone is not enough — the assignee must also
        // be able to act on THIS ticket's unit (`show()`/`accept()`/`complete()`
        // all require it), otherwise the assignment is a silent dead end. Same
        // conjunction `GET /tickets/{ticket}/assignees` lists, evaluated over
        // the assignee's whole membership set. Both rejection kinds share the
        // one 403 message so the response contract is unchanged.
        // #2467: plus both permission halves (`view_*` and create/manage) so the
        // recipient can actually run the ticket through its lifecycle.
        // #2483: the under-lock re-check in atomicTransition() repeats this
        // exact predicate on the LOCKED row's unit and a fresh, freshly-locked
        // assignee row, after the no-op early return and before any write.
        if (! $this->assigneeIsEligibleForUnit($assignee, (int) $ticket->unit_id, $request->accessibleIds())) {
            return response()->json(['message' => 'Assignee is not in an accessible unit.'], 403);
        }

        // #1608: this write sets status = 'forwarded' unconditionally, so on a
        // closed ticket it silently resurrects it and leaves the stale
        // completed_at / accepted_at / archived_at behind. Archiving is one-way
        // (#929), so the guard runs on the locked row — a pre-check on the
        // bound model would leave the same check-then-act window.
        //
        // #2434: the no-op check, the accepted_at reset and the assignment
        // Activity all happen under the same lock, so a repeated assign to the
        // same assignee on a forwarded ticket writes nothing and a real
        // transition's Activity rolls back with it.
        $actorId = (int) $request->user()->id;
        $assigneeId = (int) $validated['assignee_id'];
        $activityId = 0;

        $transition = $this->atomicTransition(
            $ticket,
            [],
            [
                'current_assignee_id' => $assigneeId,
                'status' => 'forwarded',
                'accepted_at' => null,
            ],
            rejectClosed: true,
            accessibleUnitIds: $request->accessibleIds(),
            noopOnSameAssigneeForwarded: true,
            assigneeEligibilityId: $assigneeId,
            afterWrite: function (object $lockedRow) use ($ticket, $actorId, $assigneeId, $assignee, &$activityId): void {
                $previousAssigneeId = $lockedRow->current_assignee_id === null
                    ? null
                    : (int) $lockedRow->current_assignee_id;

                $newName = ActorLabel::name($assignee) ?? 'کاربر بدون پروفایل';

                if ($previousAssigneeId === null) {
                    $description = "تیکت به {$newName} تخصیص یافت.";
                } else {
                    $previousName = $this->userDisplayName($previousAssigneeId);
                    $description = "تیکت از {$previousName} به {$newName} تخصیص یافت.";
                }

                $activity = $ticket->activities()->create([
                    'user_id' => $actorId,
                    'action' => 'assigned',
                    'description' => $description,
                    'to_user_id' => $assigneeId,
                ]);

                $activityId = (int) $activity->id;
            },
        );

        if ($transition === self::TRANSITION_OUT_OF_SCOPE) {
            return response()->json(['message' => 'Unit not accessible.'], 403);
        }

        if ($transition === self::TRANSITION_MISSING) {
            return response()->json(['message' => 'Ticket no longer exists.'], 422);
        }

        // #2483: same 403/message as the pre-lock check; must be mapped before
        // the catch-all 422 below.
        if ($transition === self::TRANSITION_ASSIGNEE_INELIGIBLE) {
            return response()->json(['message' => 'Assignee is not in an accessible unit.'], 403);
        }

        if ($transition !== self::TRANSITION_OK && $transition !== self::TRANSITION_NOOP) {
            return response()->json(['message' => 'Closed tickets cannot be reassigned.'], 422);
        }

        // #1909: the assignee is the only party this hand-off never told.
        // No afterCommit wrapper: atomicTransition() has already committed here.
        // #2434: the dedupe key is the assignment Activity (one per real
        // transition), so retries of one event collapse while a later
        // reassignment to the same person still notifies. A push/queue failure
        // must not turn the committed assignment into a 500.
        if ($transition === self::TRANSITION_OK && $assigneeId !== $actorId) {
            try {
                SendNotificationJob::dispatch(
                    $assigneeId,
                    'ticket_assigned',
                    'تیکت به شما ارجاع شد',
                    "تیکت #{$ticket->ticket_code} به شما ارجاع شد - موضوع: {$ticket->subject}",
                    'o-ticket',
                    'text-info',
                    route('tickets.inbox', $ticket->id),
                    ['ticket_id' => (int) $ticket->id],
                    "ticket_assigned:{$ticket->id}:{$activityId}",
                );
            } catch (\Throwable $e) {
                Log::error('Ticket assignment notification dispatch failed', [
                    'ticket_id' => (int) $ticket->id,
                    'assignee_id' => $assigneeId,
                    'activity_id' => $activityId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => new TicketDetailResource($ticket->fresh()->load([
                'unit:id,name',
                'user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'assignee' => fn ($q) => ActorLabel::eagerLoadActor($q),
            ])),
        ]);
    }

    /**
     * @response array{success: true, data: TicketDetailResource}
     */
    public function accept(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        $result = $request->assertAccessibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        // #1699: the guards, the locked-row re-check and the TaskActivity
        // fan-out live in TicketTransitionService. This adapter only decides
        // which existing 403/422 the Flutter app receives.
        $transition = app(TicketTransitionService::class)->accept(
            $ticket,
            (int) $request->user()->id,
            accessibleUnitIds: $request->accessibleIds(),
        );

        if (! $transition->ok) {
            // #2378: the concurrent forward race moved the ticket out of scope.
            if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                return response()->json(['message' => 'Unit not accessible.'], 403);
            }

            // Issue #529: only the assigned user can accept the ticket. The
            // assignee verdict wins over the status one (#1608 ordering).
            if ($transition->has(TicketTransitionFailure::AssigneeMismatch, TicketTransitionFailure::AssigneeRaced)) {
                return response()->json(['message' => 'Only the assigned user can accept this ticket.'], 403);
            }

            // Issue #1000: accepting only makes sense from an open status.
            return response()->json(['message' => 'Only created or forwarded tickets can be accepted.'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => new TicketDetailResource($ticket->fresh()->load([
                'unit:id,name',
                'user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'assignee' => fn ($q) => ActorLabel::eagerLoadActor($q),
            ])),
        ]);
    }

    /**
     * @response array{success: true, data: TicketDetailResource}
     */
    public function complete(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        $result = $request->assertAccessibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        $transition = app(TicketTransitionService::class)->complete(
            $ticket,
            (int) $request->user()->id,
            accessibleUnitIds: $request->accessibleIds(),
        );

        if (! $transition->ok) {
            if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                return response()->json(['message' => 'Unit not accessible.'], 403);
            }

            // Issue #530: only the assigned user can complete the ticket.
            if ($transition->has(TicketTransitionFailure::AssigneeMismatch, TicketTransitionFailure::AssigneeRaced)) {
                return response()->json(['message' => 'Only the assigned user can complete this ticket.'], 403);
            }

            return response()->json(['message' => 'Ticket must be accepted before completing.'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => new TicketDetailResource($ticket->fresh()->load([
                'unit:id,name',
                'user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'assignee' => fn ($q) => ActorLabel::eagerLoadActor($q),
            ])),
        ]);
    }

    /**
     * #2143: reject an open ticket. `reason` is API-only; the web path sends
     * null. Failures keep the accept/complete 422 style: vanished row and
     * closed/terminal status. The source unit's scope check is the 403.
     */
    public function reject(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        $result = $request->assertAccessibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $transition = app(TicketTransitionService::class)->reject(
            $ticket,
            (int) $request->user()->id,
            $validated['reason'] ?? null,
            $request->accessibleIds(),
        );

        if (! $transition->ok) {
            if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                return response()->json(['message' => 'Unit not accessible.'], 403);
            }

            if ($transition->has(TicketTransitionFailure::Missing)) {
                return response()->json(['message' => 'Ticket no longer exists.'], 422);
            }

            return response()->json(['message' => 'Only open tickets can be rejected.'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => new TicketDetailResource($ticket->fresh()->load(['unit:id,name', 'assignee:id,n_code'])),
        ]);
    }

    // #2281: Scramble cannot infer a type from the custom StrictInteger rule,
    // so keep the request schema `integer` instead of falling back to string.
    /**
     * #2143: forward a ticket to another unit. `unit_id` uses the same
     * `TicketTargetUnit` eligibility rule as the web inbox (its validation
     * messages are Persian and land under `errors.unit_id`); `note` is
     * optional. Failures are the 422 accept/complete style, and the source
     * unit's scope check is the 403. #2307: the destination is re-checked on
     * its locked row inside the transition transaction, so a destination that
     * stops being eligible between validation and the lock is still a 422.
     */
    #[BodyParameter('unit_id', type: 'integer')]
    public function forward(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        $result = $request->assertAccessibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        // #2173: `forward()` had no type rule at all. `bail` keeps the 422 to a
        // single message and the type rule rejects an array before the raw value
        // can reach `TicketTargetUnit`/`whereKey()`. #2281: `StrictInteger`
        // also rejects JSON `true` (which `integer` accepted as id=1). Keep
        // this note above `validate()`: Scramble exports a comment sitting on
        // a rule array as that field's OpenAPI description.
        $validated = $request->validate([
            'unit_id' => ['bail', 'required', new StrictInteger, new TicketTargetUnit],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $transition = app(TicketTransitionService::class)->forward(
            $ticket,
            (int) $request->user()->id,
            (int) $validated['unit_id'],
            $validated['note'] ?? null,
            accessibleUnitIds: $request->accessibleIds(),
        );

        if (! $transition->ok) {
            if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                return response()->json(['message' => 'Unit not accessible.'], 403);
            }

            if ($transition->has(TicketTransitionFailure::Missing)) {
                return response()->json(['message' => 'Ticket no longer exists.'], 422);
            }

            // #2307: the destination changed between validation and the
            // locked re-check inside the transition transaction.
            if ($transition->has(TicketTransitionFailure::MissingTargetUnit)) {
                return response()->json(['message' => TicketTargetUnit::MISSING_REFUSAL], 422);
            }

            if ($transition->has(TicketTransitionFailure::IneligibleTarget)) {
                return response()->json(['message' => TicketTargetUnit::INELIGIBLE_REFUSAL], 422);
            }

            return response()->json(['message' => 'Closed tickets cannot be forwarded.'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => new TicketDetailResource($ticket->fresh()->load(['unit:id,name', 'assignee:id,n_code'])),
        ]);
    }

    /**
     * #1608: perform a ticket write atomically.
     *
     * The controller validates the bound model first (fast path, and the source
     * of the 403/422 messages), then this helper re-reads the row under
     * `SELECT ... FOR UPDATE` inside a transaction and re-checks it against the
     * values the caller already validated. Anything that moved between the two
     * reads — a concurrent transition, an assignee change, a closed ticket, a
     * DELETEd row — is a loss, never a silent overwrite.
     *
     * Accept/complete no longer use this helper: they delegate to
     * TicketTransitionService (#1699). It stays for `update()`/`assign()`.
     *
     * @param  array{status?: string, current_assignee_id?: int}  $expected
     * @param  array<string, mixed>  $attributes
     * @param  array<int|string>|null  $accessibleUnitIds
     * @param  (Closure(object): bool)|null  $noopWhen
     * @param  int|null  $assigneeEligibilityId  #2483: assign() passes the future
     *                                           assignee id so the helper locks and re-checks that user under the
     *                                           ticket lock before writing
     * @return string one of the TRANSITION_* constants
     */
    private function atomicTransition(
        Ticket $ticket,
        array $expected,
        array $attributes,
        bool $rejectClosed = false,
        ?array $accessibleUnitIds = null,
        bool $noopOnSameAssigneeForwarded = false,
        ?Closure $noopWhen = null,
        ?Closure $afterWrite = null,
        ?int $assigneeEligibilityId = null,
    ): string {
        return DB::transaction(function () use ($ticket, $expected, $attributes, $rejectClosed, $accessibleUnitIds, $noopOnSameAssigneeForwarded, $noopWhen, $afterWrite, $assigneeEligibilityId): string {
            // #2140: the raw `SELECT ... FOR UPDATE` lives in one shared helper
            // (TicketTransitionService::lockTicket) so the attachment upload
            // path does not copy a third spelling of it.
            $row = TicketTransitionService::lockTicket($ticket->id);

            // The row was DELETEd between route-model binding and the lock.
            if ($row === null) {
                return self::TRANSITION_MISSING;
            }

            // #2378: a concurrent forward can move the ticket out of the
            // caller's scope before we acquire the lock.
            if ($accessibleUnitIds !== null && ! $this->rowUnitInScope($row, $accessibleUnitIds)) {
                return self::TRANSITION_OUT_OF_SCOPE;
            }

            if (array_key_exists('current_assignee_id', $expected)
                && (int) $row->current_assignee_id !== (int) $expected['current_assignee_id']) {
                return self::TRANSITION_ASSIGNEE_MISMATCH;
            }

            // #929: archiving is one-way — a closed ticket stays closed unless a
            // human reopens it deliberately. Checked on the locked row so a
            // concurrent complete() cannot land after a stale pre-check.
            if ($rejectClosed && $this->isClosedRow($row)) {
                return self::TRANSITION_CLOSED;
            }

            // #2434: a repeated assign to the same person on an already
            // forwarded ticket is a no-op — decided on the locked row and only
            // for the exact same assignee + forwarded combination. Assigning
            // to the same person on an `accepted` ticket still transitions back
            // to forwarded (and clears accepted_at).
            if ($noopOnSameAssigneeForwarded
                && (string) $row->status === 'forwarded'
                && $row->current_assignee_id !== null
                && (int) $row->current_assignee_id === (int) ($attributes['current_assignee_id'] ?? 0)) {
                return self::TRANSITION_NOOP;
            }

            // #2453: caller-supplied no-op predicate evaluated on the locked
            // row before any write (update() uses it for its field diff).
            if ($noopWhen !== null && $noopWhen($row)) {
                return self::TRANSITION_NOOP;
            }

            if (array_key_exists('status', $expected) && $row->status !== $expected['status']) {
                return self::TRANSITION_STATUS_MISMATCH;
            }

            // #2483: re-check assignee eligibility under lock, after the no-op
            // early return and before any write. Lock order is tickets -> users
            // (competing membership/role/permission paths lock users first and
            // never lock tickets). Eloquent `lockForUpdate()` on purpose, not
            // raw DB::select: the test harness answers every raw FOR UPDATE
            // probe with a fabricated ticket row. The fresh instance has no
            // eager roles/permissions/units, so every half is read fresh under
            // the lock; `trashed()` is rejected separately.
            if ($assigneeEligibilityId !== null) {
                $lockedAssignee = User::withTrashed()
                    ->whereKey($assigneeEligibilityId)
                    ->lockForUpdate()
                    ->first();

                if ($lockedAssignee === null
                    || ! $this->assigneeIsEligibleForUnit($lockedAssignee, (int) $row->unit_id, $accessibleUnitIds ?? [])) {
                    return self::TRANSITION_ASSIGNEE_INELIGIBLE;
                }
            }

            $ticket->update($attributes);

            if ($afterWrite !== null) {
                $afterWrite($row);
            }

            return self::TRANSITION_OK;
        });
    }

    /**
     * #1683: delete a ticket atomically.
     *
     * Same locked-row shape as atomicTransition() (#1608) — the raw
     * `DB::select(... FOR UPDATE)` is deliberate: the test harness
     * (TicketApiTest::fakeLockedTicketRow) only intercepts that spelling, and the
     * delete MUST happen inside the same transaction as the guard.
     *
     * @param  array<int|string>|null  $accessibleUnitIds
     * @return string one of the TRANSITION_* constants
     */
    private function atomicDelete(Ticket $ticket, ?array $accessibleUnitIds = null): string
    {
        return DB::transaction(function () use ($ticket, $accessibleUnitIds): string {
            $row = TicketTransitionService::lockTicket($ticket->id);

            if ($row === null) {
                return self::TRANSITION_MISSING;
            }

            // #2378: the ticket may have been forwarded to a unit outside the
            // caller's scope before this lock was acquired.
            if ($accessibleUnitIds !== null && ! $this->rowUnitInScope($row, $accessibleUnitIds)) {
                return self::TRANSITION_OUT_OF_SCOPE;
            }

            if ($this->isClosedRow($row)) {
                return self::TRANSITION_CLOSED;
            }

            $ticket->delete();

            // activity_logs has no FK to subject_id, so this row outlives the
            // ticket and its cascaded comments/attachments/task_activities.
            // Same order as DiseaseCaseService::delete(). The locked row now
            // carries unit_id, so the audit records the current unit.
            ActivityLogService::log(
                'deleted',
                $ticket,
                "حذف تیکت {$ticket->ticket_code}",
                ['status' => $row->status, 'unit_id' => (int) $row->unit_id],
                null,
            );

            return self::TRANSITION_OK;
        });
    }

    /**
     * #2378: strict int membership test against the caller's accessible set.
     * Null is treated as unrestricted by callers, who pass the set from the
     * request; this helper expects the non-null array.
     *
     * @param  array<int|string>  $accessibleUnitIds
     */
    private function rowUnitInScope(object $row, array $accessibleUnitIds): bool
    {
        return in_array(
            (int) $row->unit_id,
            array_map('intval', array_values($accessibleUnitIds)),
            true,
        );
    }

    /**
     * #2434: session-free display name for the previous assignee recorded in
     * the assignment activity (never a raw `n_code` or `User::name`).
     */
    private function userDisplayName(?int $userId): string
    {
        if ($userId === null) {
            return 'بدون مسئول';
        }

        $user = User::withTrashed()
            ->with('person:n_code,f_name,l_name')
            ->find($userId);

        if ($user === null) {
            return 'کاربر نامشخص';
        }

        if ($user->trashed()) {
            return ActorLabel::INACTIVE_USER;
        }

        return ActorLabel::name($user) ?? 'کاربر بدون پروفایل';
    }

    /**
     * #2453: fields that actually changed between the locked row snapshot and
     * the validated update payload. Only keys present in `$validated` count
     * (`deadline: null` clears; an absent key leaves the field untouched).
     * Deadlines compare by parsed timestamp so the API's `Y-m-d` and the
     * database's datetime spelling of the same moment are equal.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function ticketUpdateChanges(object $row, array $validated): array
    {
        $changes = [];

        foreach (['subject', 'content'] as $field) {
            $old = $row->{$field} ?? null;

            if (array_key_exists($field, $validated) && (string) $old !== (string) $validated[$field]) {
                $changes[$field] = ['from' => null, 'to' => null];
            }
        }

        if (array_key_exists('priority', $validated)) {
            $old = $row->priority ?? null;

            if ((string) $old !== (string) $validated['priority']) {
                $changes['priority'] = ['from' => $old, 'to' => $validated['priority']];
            }
        }

        if (array_key_exists('deadline', $validated)) {
            $old = $row->deadline ?? null;

            if ($this->deadlineTimestamp($old) !== $this->deadlineTimestamp($validated['deadline'])) {
                $changes['deadline'] = ['from' => $old, 'to' => $validated['deadline']];
            }
        }

        return $changes;
    }

    private function deadlineTimestamp(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value)->getTimestamp();
    }

    /**
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     * @return list<string>
     */
    private function ticketUpdateFieldLabels(array $changes): array
    {
        $labels = [];

        if (array_key_exists('subject', $changes)) {
            $labels[] = 'موضوع';
        }

        if (array_key_exists('content', $changes)) {
            $labels[] = 'محتوا';
        }

        if (array_key_exists('priority', $changes)) {
            $labels[] = 'اولویت';
        }

        if (array_key_exists('deadline', $changes)) {
            $labels[] = 'مهلت';
        }

        return $labels;
    }

    /**
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    private function ticketUpdateDescription(array $changes): string
    {
        $parts = [];

        if (array_key_exists('subject', $changes)) {
            $parts[] = 'موضوع';
        }

        if (array_key_exists('content', $changes)) {
            $parts[] = 'محتوا';
        }

        if (array_key_exists('priority', $changes)) {
            $parts[] = 'اولویت: '
                .$this->priorityLabel($changes['priority']['from'])
                .' ← '
                .$this->priorityLabel($changes['priority']['to']);
        }

        if (array_key_exists('deadline', $changes)) {
            $parts[] = 'مهلت: '
                .$this->deadlineLabel($changes['deadline']['from'])
                .' ← '
                .$this->deadlineLabel($changes['deadline']['to']);
        }

        return 'تیکت ویرایش شد. فیلدهای تغییرکرده: '.implode('، ', $parts).'.';
    }

    private function priorityLabel(mixed $value): string
    {
        $value = (string) $value;

        return Ticket::PRIORITY_LABELS[$value] ?? $value;
    }

    private function deadlineLabel(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'بدون مهلت';
        }

        return Carbon::parse((string) $value)->format('Y-m-d');
    }

    /**
     * #1683: the single closed-ticket definition shared by every ticket write
     * (#1608, #1633). #929: archiving is one-way — an `archived_at` timestamp
     * counts as closed even while the status still reads an open value.
     *
     * #1699: the definition now lives in TicketTransitionService, next to the
     * transitions that enforce it.
     */
    private function isClosedRow(object $row): bool
    {
        return TicketTransitionService::isClosed($row);
    }
}
