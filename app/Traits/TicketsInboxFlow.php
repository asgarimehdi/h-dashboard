<?php

namespace App\Traits;

use App\Models\Attachment;
use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Rules\TicketTargetUnit;
use App\Services\AccessService;
use App\Services\TicketTransitionFailure;
use App\Services\TicketTransitionService;
use App\Support\ActorLabel;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;

/**
 * The `tickets.inbox` detail-modal + assignment/forward/completion flow
 * (#1055, step 2).
 *
 * `⚡inbox.blade.php` carried the whole ticket lifecycle inline — the detail
 * modal, the destination-unit picker, forward/accept/reject, the
 * completion-or-forward modal and its attachments — on top of the list,
 * filters and bulk actions, in one 1064-line anonymous class. Every ticket
 * change landed in that file, and the assignment paths repeated the same
 * scaffolding (`accessibleUnitIds()` lookup, target-unit resolution, activity +
 * notification fan-out).
 *
 * The flow moves here as one unit of state: Livewire public properties cannot
 * be handed between components, so a trait keeps `$targetUnitId`,
 * `$completionNote`, `$completionFiles` and `$showingTicket` in the *same*
 * component instance, bound to the *same* Blade view. Only the state whose
 * owner is the flow lives here — the `#[Url]` filter properties (`search`,
 * `unitSearch`, `forwardNote`, the date window, `statusFilter`, `viewMode`,
 * `currentTab`) stay in the component so their URL binding and the
 * filter-handler methods remain in one place.
 *
 * The component keeps the list, the filters and the bulk actions; this trait
 * owns one ticket at a time.
 */
trait TicketsInboxFlow
{
    /**
     * Issue #818: the routing target is deliberately NOT a #[Url] property — it
     * was settable from the query string, so a crafted link pre-selected a unit
     * the user never picked. It is only ever set through selectTargetUnit(),
     * which resolves the name itself.
     */
    public ?int $targetUnitId = null;

    public string $targetUnitName = '';

    public bool $isCompletionModalOpen = false;

    public string $completionNote = '';

    public array $completionFiles = [];

    /**
     * #1176: the detail-modal ticket is no longer a public model prop. A
     * public `?Ticket` dehydrates by key, and Livewire re-fetches it WITHOUT
     * relations on the next update, so the modal's eager loads were gone
     * after every wire round-trip (activities, their attachments and their
     * actor lazy-loaded row by row). The id stays public; the model is the
     * `#[Computed]` below and is re-derived per request.
     */
    public ?int $showingTicketId = null;

    public bool $showModal = false;

    /**
     * #1176: how much of the activity history the detail modal pays for.
     * Long-lived tickets rendered their entire `task_activities` history on
     * every open, unbounded; the modal keeps the newest slice and the
     * newest-first display order sorts it.
     */
    private const ACTIVITY_HISTORY_LIMIT = 50;

    /**
     * The detail-modal ticket, re-derived per request.
     *
     * Same access shape as the load it replaces (#1055): the scope predicate
     * is an UNCONDITIONAL `whereIn('unit_id', $accessibleIds)` — an empty
     * accessible set compiles to `0 = 1`, in scope of nothing, never
     * unrestricted — plus the #847 gate on the `task` relation below. For the
     * same request the result is cached by `#[Computed]`; after a mutation
     * the request closes the modal anyway, and any explicit re-read invalidates
     * with `unset($this->showingTicket)`.
     */
    #[Computed]
    public function showingTicket(): ?Ticket
    {
        if (! $this->showingTicketId) {
            return null;
        }

        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        // #906: soft-deleted users are kept in the result so their creator
        // renders «کاربر غیرفعال» instead of collapsing into the «سیستم» a
        // truly ownerless ticket gets. Column list on `attachments` keeps the
        // payload to what the modal renders (#1176). `with()` leads the chain
        // and the IN-filter sits inside `where(Closure)` — a bare whereIn
        // re-types the rest through `Query\Builder`'s `@mixin` (AGENTS.md).
        /** @var Ticket|null $ticket */
        $ticket = Ticket::query()
            ->with([
                'attachments:id,ticket_id,file_path,file_name,file_size,activity_id',
                // #1176: the 50-activity cap constrains the activities query;
                // its own eager loads ride nested dot-notation keys on the
                // same relation query. Chaining `->with()` inside this
                // closure trips phpstan — a Relation-typed param only has
                // `Query\Builder`'s methods via `@mixin`.
                'activities' => fn ($q) => $q->latest('id')->limit(self::ACTIVITY_HISTORY_LIMIT),
                'activities.attachments',
                'activities.user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'user' => fn ($q) => ActorLabel::eagerLoadActor($q),
                'unit',
            ])
            ->where(fn ($q) => $q->whereIn('unit_id', $accessibleIds))
            ->find($this->showingTicketId);

        if (! $ticket) {
            return null;
        }

        // #847: the ticket is scoped, but its `task` relation was not — so a
        // ticket linked to an out-of-scope todo leaked that todo's title,
        // dates and status here. Legacy rows predating validation still
        // exist, so the read side is gated independently of the write side.
        // A null-unit task is in scope for its own creator (#838 contract).
        //
        // `setRelation()`, not `$ticket->task = …`: a plain assignment would go
        // through `setAttribute()` and park the Todo in `$attributes`, from
        // where any later `save()` tries to write a non-existent `task`
        // column. The `@var` above is what lets PHPStan see the model here —
        // without it the chain resolves to `Query\Builder` via `@mixin`.
        $ticket->setRelation('task', $this->taskIfInScope($ticket->task_id, $accessibleIds));

        return $ticket;
    }

    /**
     * The permission the ticket mutations that move or close a ticket need
     * (#1055, step 3).
     *
     * Four call sites wrote `$this->authorize('manage_unit_tickets')` inline,
     * so the gate could be forgotten by the next method that mutates a ticket.
     * One named helper makes the shared gate explicit and greppable; the bulk
     * `complete` branch in the component routes through it too.
     *
     * `acceptTicket()` deliberately does NOT route through it (#1029): accepting
     * does not move the ticket out of its unit — it only hands it to its current
     * assignee — so it carries `create_ticket`, exactly like the API
     * (`POST /tickets/{ticket}/accept`, routes/api.php:153-154). The `expert`
     * role holds `create_ticket` but no `manage_unit_tickets`, and is meant to
     * accept tickets referred to it
     * (`test_accept_ticket_still_allowed_for_expert_without_manage_unit_tickets`).
     */
    private function authorizeMutation(): void
    {
        $this->authorize('manage_unit_tickets');
    }

    /**
     * #2467: completing a ticket is assignee-only in the transition service, and
     * the assigned expert holds `create_ticket` (not `manage_unit_tickets`).
     * Gate completion on either permission; forward/reject stay on
     * `authorizeMutation()`.
     */
    private function authorizeCompletion(): void
    {
        $user = Auth::user();

        if ($user instanceof User
            && $user->canAny(['create_ticket', 'manage_unit_tickets'])) {
            return;
        }

        $this->authorize('create_ticket');
    }

    /**
     * Issue #818: one validation shape for the destination unit, shared by
     * `forward()` and `submitAction()`.
     *
     * `submitAction()` had no `targetUnitId` rule at all — the branch it
     * chose, the `unit_id` it wrote and the notification it fanned out all came
     * straight from a client property, and the FK's ON DELETE RESTRICT turned a
     * bogus id into a generic error toast instead of a validation message.
     *
     * The target is NOT constrained to `accessibleUnitIds()`: forwarding across
     * units is legitimate. Permission + eligibility is the contract.
     *
     * @return array<int, ValidationRule|string>
     */
    protected function targetUnitRule(bool $required): array
    {
        return [
            $required ? 'required' : 'nullable',
            new TicketTargetUnit,
        ];
    }

    public function showTicket($id): void
    {
        // Same access gate as before #1176 — an out-of-scope id stays a
        // silent no-op and the modal never opens. This lookup is the GATE;
        // the capped, relation-bearing load itself happens in the
        // `showingTicket` computed below, so no eager load happens here,
        // only the scope decision.
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        $inScope = Ticket::query()
            ->whereKey($id)
            ->where(fn ($q) => $q->whereIn('unit_id', $accessibleIds))
            ->exists();

        if (! $inScope) {
            return;
        }

        $this->showingTicketId = (int) $id;
        $this->showModal = true;
    }

    /**
     * The ticket's task, or null when it is outside the viewer's scope.
     *
     * Returns the row with a null relation when it is not visible, so every
     * `@if($this->showingTicket->task)` block in the detail modal simply
     * hides itself instead of rendering a foreign todo.
     *
     * @param  array<int>  $accessibleIds
     */
    private function taskIfInScope(?int $taskId, array $accessibleIds): ?Todo
    {
        if (! $taskId) {
            return null;
        }

        return Todo::query()
            ->whereKey($taskId)
            ->where(fn ($q) => $q->whereIn('unit_id', $accessibleIds)
                ->orWhere(fn ($q) => $q->whereNull('unit_id')->where('user_id', Auth::id())))
            ->first();
    }

    public function closeDetail(): void
    {
        $this->showingTicketId = null;
        // The computed cache holds the just-displayed row for the rest of this
        // request; dropping it keeps the id and the re-render in lockstep.
        unset($this->showingTicket);
        $this->reset(['targetUnitId', 'targetUnitName', 'unitSearch', 'forwardNote']);
        // #1768: the completion modal used to outlive the detail modal that
        // opened it — closing detail must take it down and clear its form.
        $this->closeCompletionModal();
        $this->showModal = false;
    }

    /**
     * #1768: the completion/forward modal's own exit path.
     *
     * The cancel button and CspModal's client-side closes (✕/backdrop/Escape,
     * which only `$wire.set('isCompletionModalOpen', false)` — see
     * resources/js/mary-components.js) used to leave the note, the attachments
     * and the picked destination behind, so the next open — or the next ticket
     * — inherited them.
     *
     * `showingTicketId` is deliberately NOT reset: cancel returns to whatever
     * the detail modal was showing, and nulling the id would blank an open
     * detail modal (`@if($this->showingTicket)` in the view) while
     * `showModal` is still true. The success paths in `submitAction()` reset
     * the id because they close the whole flow.
     */
    public function closeCompletionModal(): void
    {
        $this->reset([
            'isCompletionModalOpen', 'completionNote', 'completionFiles',
            'targetUnitId', 'targetUnitName', 'unitSearch',
        ]);
    }

    /**
     * #1768: CspModal's ✕/backdrop/Escape only write the boolean through
     * `$wire.set()`; this hook is the one server-side point every such close
     * passes through, so the reset cannot be bypassed by dismissing the modal
     * instead of pressing انصراف.
     */
    public function updatedIsCompletionModalOpen(bool $value): void
    {
        if (! $value) {
            $this->closeCompletionModal();
        }
    }

    public function selectTargetUnit($id): void
    {
        // Issue #818: the name is resolved here, never taken from the client —
        // it is written verbatim into activity descriptions and notifications,
        // so a client-supplied name was attacker-controlled audit-trail text.
        // The eligibility check still happens in forward()/submitAction(); an
        // unknown id simply resolves to an empty name here.
        $this->targetUnitId = $id === null ? null : (int) $id;
        $this->targetUnitName = (string) (Unit::query()->whereKey($this->targetUnitId)->value('name') ?? '');
        $this->unitSearch = '';
    }

    public function forward(): void
    {
        // Issue #818: /tickets/inbox is gated only on view_assigned_tickets
        // (which `expert` holds), so without this the web path could move a
        // ticket to any unit while the API required manage_unit_tickets for
        // the same operation. Match the API (routes/api.php:110-119).
        $this->authorizeMutation();

        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        // #1176: the actionable ticket is re-derived here from the id instead
        // of reading the computed model — the computed serves the VIEW; a
        // write path rules on its own scoped lookup (#1055: same
        // UNCONDITIONAL `whereIn`, compiled fail-closed), on current data.
        $ticket = Ticket::query()
            ->where(fn ($q) => $q->whereIn('unit_id', $accessibleIds))
            ->find($this->showingTicketId);

        if (! $ticket) {
            $this->dispatch('swal', ['title' => 'شما مجاز به ارجاع این تیکت نیستید.', 'icon' => 'error']);

            return;
        }

        $this->validate([
            'targetUnitId' => $this->targetUnitRule(required: true),
            'forwardNote' => 'nullable|string|max:500',
        ]);

        // #2143: the lock, the closed guard, the activity row and the
        // destination notification live in TicketTransitionService. This
        // adapter keeps validation, the scoped lookup and the user-facing
        // messages.
        try {
            $transition = app(TicketTransitionService::class)->forward(
                $ticket,
                (int) Auth::id(),
                (int) $this->targetUnitId,
                $this->forwardNote,
                accessibleUnitIds: $accessibleIds,
            );
        } catch (\Exception $e) {
            // #1980: a failed forward used to vanish — no report, no log. The
            // operator keeps the generic toast; the details go to log + Sentry.
            report($e);
            Log::error('TicketsInboxFlow::forward failed', [
                'ticket_id' => $ticket->id,
                'action' => 'forward',
                'user_id' => auth()->id(),
                'target_unit_id' => $this->targetUnitId,
                'exception' => $e,
            ]);

            $this->dispatch('swal', ['title' => 'خطا در انجام عملیات', 'icon' => 'error']);

            return;
        }

        if (! $transition->ok) {
            // #2378: a concurrent forward moved the ticket out of this
            // caller's scope before the lock was acquired.
            if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                $this->dispatch('swal', ['title' => 'شما مجاز به ارجاع این تیکت نیستید.', 'icon' => 'error']);

                return;
            }

            if ($transition->has(TicketTransitionFailure::Missing)) {
                $this->dispatch('swal', ['title' => 'تیکت یافت نشد.', 'icon' => 'error']);

                return;
            }

            // #2307: the destination changed between validation and the locked
            // re-check inside the transition transaction.
            if ($transition->has(TicketTransitionFailure::MissingTargetUnit)) {
                $this->dispatch('swal', ['title' => TicketTargetUnit::MISSING_REFUSAL, 'icon' => 'error']);

                return;
            }

            if ($transition->has(TicketTransitionFailure::IneligibleTarget)) {
                $this->dispatch('swal', ['title' => TicketTargetUnit::INELIGIBLE_REFUSAL, 'icon' => 'error']);

                return;
            }

            $this->dispatch('swal', ['title' => 'تیکت بسته قابل ارجاع مجدد نیست.', 'icon' => 'error']);

            return;
        }

        $this->dispatch('swal', ['title' => 'تیکت با موفقیت ارجاع شد', 'icon' => 'success']);
        $this->closeDetail();
    }

    /**
     * Issue #818: the unit name is display state that travels through the
     * request, so it is re-read from the database before it is written into an
     * activity description or a notification body.
     */
    protected function resolveTargetUnitName(): string
    {
        $name = $this->targetUnitId
            ? Unit::query()->whereKey($this->targetUnitId)->value('name')
            : null;

        return (string) ($name ?? '');
    }

    public function acceptTicket($ticketId): void
    {
        // Issue #1029: accepting is a `create_ticket` mutation, mirroring the
        // API (`POST /tickets/{ticket}/accept`, routes/api.php:153-154) — not
        // `manage_unit_tickets`, which the `expert` role deliberately lacks.
        // The /inbox route only requires `view_assigned_tickets`, so the
        // component authorizes the write itself, before any query or change.
        $this->authorize('create_ticket');

        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        $ticket = Ticket::whereIn('unit_id', $accessibleIds)->find($ticketId);

        if (! $ticket) {
            return;
        }

        // #1699: the guards, the locked-row re-check, the TaskActivity and the
        // audit row all live in TicketTransitionService. The adapter only keeps
        // this path's message order (#1029 / #529): an assignee failure is an
        // error, every other loss (status moved, row gone, archived) is the
        // "already accepted" warning.
        $transition = app(TicketTransitionService::class)->accept(
            $ticket,
            (int) Auth::id(),
            audit: true,
            accessibleUnitIds: $accessibleIds,
        );

        if (! $transition->ok) {
            // #2378: out-of-scope under the lock matches the pre-lock scoped
            // lookup's silent return.
            if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                return;
            }

            if ($transition->has(TicketTransitionFailure::AssigneeMismatch)) {
                $this->dispatch('swal', [
                    'title' => 'فقط کارشناس ارجاع‌شده می‌تواند این تیکت را بپذیرد.',
                    'icon' => 'error',
                ]);

                return;
            }

            $this->dispatch('swal', [
                'title' => 'تیکت قبلاً پذیرفته شده است',
                'icon' => 'warning',
            ]);

            return;
        }

        $this->dispatch('swal', ['title' => 'تیکت پذیرفته شد', 'icon' => 'success']);
        $this->closeDetail();
    }

    public function rejectTicket($ticketId): void
    {
        // Issue #818: no API counterpart exists, so manage_unit_tickets is the
        // right proxy — rejecting is the same class of state change as
        // completing, and the route gate alone never checked it.
        $this->authorizeMutation();

        $accessibleIds = app(AccessService::class)->accessibleUnitIds();
        $ticket = Ticket::whereIn('unit_id', $accessibleIds)->find($ticketId);

        if (! $ticket) {
            $this->dispatch('swal', ['title' => 'تیکت یافت نشد.', 'icon' => 'error']);

            return;
        }

        // #2143: the lock, the terminal-state guard, the #1990 parent-task
        // decision and the TaskActivity all live in TicketTransitionService.
        // The web path sends no reason (that parameter is API-only).
        $transition = app(TicketTransitionService::class)->reject(
            $ticket,
            (int) Auth::id(),
            accessibleUnitIds: $accessibleIds,
        );

        // A lost transition keeps the existing single warning: the pre-service
        // path did not distinguish a vanished row from a closed one either.
        if (! $transition->ok) {
            if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                $this->dispatch('swal', ['title' => 'تیکت یافت نشد.', 'icon' => 'error']);

                return;
            }

            $this->dispatch('swal', [
                'title' => 'تیکت قابل رد شدن نیست',
                'icon' => 'warning',
            ]);

            return;
        }

        $this->dispatch('swal', ['title' => 'تیکت با موفقیت رد شد', 'icon' => 'info']);
        $this->closeDetail();
    }

    public function openCompletionModal($id): void
    {
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        $ticket = Ticket::whereIn('unit_id', $accessibleIds)->find($id);

        if (! $ticket) {
            $this->dispatch('swal', ['title' => 'شما مجاز به مشاهده این تیکت نیستید.', 'icon' => 'error']);

            return;
        }

        // #1768: a previous ticket's note/files/destination must never ride
        // into this open. Reset only after the scope gate, so a refused open
        // does not destroy an in-progress form.
        $this->closeCompletionModal();

        // The scoped find above is still the gate (#1055); the completion
        // modal reads its data from the scoped `showingTicket` computed, so
        // only the id is remembered here (#1176).
        $this->showingTicketId = (int) $id;
        $this->isCompletionModalOpen = true;
    }

    public function submitAction($id = null): void
    {
        // #2467: decide the branch before authorizing — a forward keeps the
        // manage_unit_tickets gate, while completing accepts create_ticket too
        // (the service remains assignee-only, scope-checked and accepted-only).
        $actionType = $this->targetUnitId ? 'forwarded' : 'completed';

        if ($actionType === 'forwarded') {
            $this->authorizeMutation();
        } else {
            $this->authorizeCompletion();
        }

        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        $finalId = $id ?? $this->showingTicketId;

        // #1768: closeDetail() nulls the id, and a submit from a stale form
        // used to reach findOrFail(null) → 404. There is no field to attach
        // this to, so use the flow's "cannot act" channel and close the
        // stranded modal; the ticket itself must not be touched.
        if (! $finalId) {
            $this->dispatch('swal', [
                'title' => 'تیکتی برای ثبت این عملیات انتخاب نشده است.',
                'icon' => 'warning',
            ]);
            $this->closeCompletionModal();

            return;
        }

        $ticket = Ticket::whereIn('unit_id', $accessibleIds)->findOrFail($finalId);

        if ($ticket->status !== 'accepted' && ! $this->targetUnitId) {
            $this->addError('completionNote', 'تیکت تایید نشده را نمی‌توان مختومه کرد. ابتدا ارجاع دهید یا تایید کنید.');

            return;
        }

        $this->validate([
            // Issue #818: this rule did not exist here — only completionNote and
            // completionFiles were validated, while the branch, the unit_id and
            // the notification all came from targetUnitId.
            'targetUnitId' => $this->targetUnitRule(required: false),
            'completionNote' => $actionType === 'completed' ? 'required|min:5' : 'nullable|max:1000',
            'completionFiles' => 'nullable|array|max:5',
            'completionFiles.*' => 'file|mimes:jpg,jpeg,png,pdf,zip,rar,docx,xlsx|max:5120',
        ]);

        // Issue #818: never write the client-supplied name into the audit trail
        // or the notification body.
        $targetUnitName = $this->resolveTargetUnitName();

        // #1615: files are written BEFORE the service transition, off the row
        // lock — the same split #1303 made in `saveTicket()`. The `finally`
        // below deletes them on every exit path that does not commit: an early
        // refusal return before the attachment rows are written would otherwise
        // orphan a file. The loop stays inside the `try` on purpose — a failure
        // while storing the Nth file must still delete the N-1 files already
        // written to disk.
        /** @var list<array{path: string, file_name: string, file_size: int}> $storedFiles */
        $storedFiles = [];

        $committed = false;

        try {
            foreach ($this->completionFiles ?: [] as $file) {
                $storedFiles[] = [
                    'path' => $file->store('attachments', 'local'),
                    'file_name' => Attachment::normalizeFileName($file->getClientOriginalName()),
                    'file_size' => $file->getSize(),
                ];
            }

            // #1699: completion is the shared TicketTransitionService path. This
            // adapter still owns file storage and the user-facing messages; the
            // service owns the lock, the guards, the activity and the
            // sibling-ticket scan that may complete the linked todo.
            if ($actionType === 'completed') {
                $transition = app(TicketTransitionService::class)->complete(
                    $ticket,
                    (int) Auth::id(),
                    $this->completionNote,
                    $storedFiles,
                    $accessibleIds,
                );

                if (! $transition->ok) {
                    if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                        $this->addError('completionNote', 'تیکت یافت نشد.');
                    } elseif ($transition->has(TicketTransitionFailure::Closed, TicketTransitionFailure::Missing)) {
                        $this->addError('completionNote', 'تیکت بسته را نمی‌توان مجدداً ارجاع داد یا مختومه کرد.');
                    } elseif ($transition->has(TicketTransitionFailure::StatusMismatch)) {
                        $this->addError('completionNote', 'تیکت تایید نشده را نمی‌توان مختومه کرد. ابتدا ارجاع دهید یا تایید کنید.');
                    } else {
                        $this->addError('completionNote', 'فقط کارشناس ارجاع‌شده می‌تواند این تیکت را مختومه کند.');
                    }

                    return;
                }

                // Only a committed service transition makes the files permanent;
                // every failing path above falls through to the `finally`, which
                // deletes them.
                $committed = true;

                // #1176: `showingTicket` became a computed — resetting it meant
                // writing to a computed and blowing up. The id reset covers the
                // state; the unset drops the stale per-request model cache so any
                // read in the same request re-derives (and finds nothing).
                $this->reset(['isCompletionModalOpen', 'showingTicketId', 'completionNote', 'completionFiles', 'targetUnitId', 'targetUnitName', 'unitSearch']);
                unset($this->showingTicket);

                $message = 'تیکت با موفقیت مختومه و بسته شد.';
                if ($transition->todoCompleted) {
                    $message .= ' وظیفه مرتبط نیز تکمیل شد.';
                }

                $this->dispatch('swal', [
                    'title' => 'عملیات موفق',
                    'text' => $message,
                    'icon' => 'success',
                ]);

                return;
            }

            // #2143: the forward write — locked closed guard, unit/status/
            // assignee update, TaskActivity, destination notification and
            // attachment rows — is owned by TicketTransitionService. This
            // adapter still stores the files and owns the messages; the
            // service's own transaction rolls the write back on failure, so
            // the `finally` deletes the already-stored files.
            $transition = app(TicketTransitionService::class)->forward(
                $ticket,
                (int) Auth::id(),
                (int) $this->targetUnitId,
                $this->completionNote,
                $storedFiles,
                $accessibleIds,
            );

            if (! $transition->ok) {
                if ($transition->has(TicketTransitionFailure::OutOfScope)) {
                    $this->addError('completionNote', 'تیکت یافت نشد.');
                } elseif ($transition->has(TicketTransitionFailure::Missing)) {
                    $this->addError('completionNote', 'تیکت یافت نشد.');
                } elseif ($transition->has(TicketTransitionFailure::MissingTargetUnit)) {
                    // #2307: destination changed between validation and the
                    // locked re-check inside the transition transaction.
                    $this->addError('completionNote', TicketTargetUnit::MISSING_REFUSAL);
                } elseif ($transition->has(TicketTransitionFailure::IneligibleTarget)) {
                    $this->addError('completionNote', TicketTargetUnit::INELIGIBLE_REFUSAL);
                } else {
                    $this->addError('completionNote', 'تیکت بسته را نمی‌توان مجدداً ارجاع داد یا مختومه کرد.');
                }

                return;
            }

            // Only a committed service transition makes the files permanent.
            $committed = true;

            $message = "تیکت با موفقیت به واحد {$targetUnitName} ارجاع شد.";

            // #1176: `showingTicket` became a computed — resetting it meant
            // writing to a computed and blowing up. The id reset covers the
            // state; the unset drops the stale per-request model cache so any
            // read in the same request re-derives (and finds nothing).
            $this->reset(['isCompletionModalOpen', 'showingTicketId', 'completionNote', 'completionFiles', 'targetUnitId', 'targetUnitName', 'unitSearch']);
            unset($this->showingTicket);

            $this->dispatch('swal', [
                'title' => 'عملیات موفق',
                'text' => $message,
                'icon' => 'success',
            ]);
        } catch (\Throwable $e) {
            // #1615: \Throwable, not \Exception — a PHP `Error` (TypeError,
            // ErrorException) is not an \Exception, so it escaped the old catch
            // and left the write open. Both transition branches now run their
            // own service transaction, so this method never rolls one back: a
            // rollback here would hit RefreshDatabase's outer transaction in
            // tests and erase the fixtures.
            // #1980: report + a structured log; the user gets a generic message.
            // `committed` tells a lost write apart from a post-commit UI failure
            // (the dispatch below runs inside this try).
            report($e);
            Log::error('TicketsInboxFlow::submitAction failed', [
                'ticket_id' => $ticket->id,
                'action' => $actionType, // completed | forwarded
                'user_id' => auth()->id(),
                'committed' => $committed,
                'exception' => $e,
            ]);

            $this->addError('completionNote', 'خطایی در ثبت عملیات رخ داد. لطفاً دوباره تلاش کنید.');
        } finally {
            // Every non-committing exit — the early returns, the catch, and a
            // future `throw` — lands here. One cleanup point, not many.
            if (! $committed) {
                Storage::disk('local')->delete(array_column($storedFiles, 'path'));
            }
        }
    }

    public function removeFile($index): void
    {
        array_splice($this->completionFiles, $index, 1);
    }
}
