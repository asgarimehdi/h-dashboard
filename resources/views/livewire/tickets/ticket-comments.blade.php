<?php
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Services\AccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Ticket comments & threaded discussion (issue #222).
 * Used inside the ticket inbox page via a modal.
 */
return new class extends Component
{
    use \Mary\Traits\Toast;
    use WithPagination;

    /**
     * Issue #2288 (#2265 audit, finding 1): this component has no route of its
     * own — it is rendered inside `tickets.inbox`, whose gate is
     * `view_assigned_tickets`. Without this guard its `ticket()`/`comments()`
     * computeds stayed readable on `/livewire/update` after a mid-session
     * revoke. `boot()` runs on mount AND hydrate, before every public method.
     */
    public function boot(): void
    {
        \App\Support\Features::ensureTicketsEnabled();
        $this->authorize('view_assigned_tickets');
    }

    /**
     * #2072: roots are paginated 20 per page (API parity,
     * Api\TicketCommentController::index default per_page) and every reply
     * level is capped at REPLY_CAP per parent. COMMENT_LIST_COLUMNS mirrors
     * the API's list columns: `body_html` is deliberately absent (#1521/#1189)
     * so the retired longText column is never hydrated by the modal.
     */
    private const ROOT_PAGE_SIZE = 20;

    private const REPLY_CAP = 10;

    private const COMMENT_LIST_COLUMNS = [
        'id',
        'ticket_id',
        'parent_id',
        'user_id',
        'body',
        'is_system',
        'system_event',
        'created_at',
        'updated_at',
    ];

    private const REPLY_AUTHOR_COLUMNS = 'id,n_code';

    private const REPLY_AUTHOR_PERSON_COLUMNS = 'id,n_code,f_name,l_name';

    public ?int $ticketId = null;

    /**
     * #2072: how many replies each parent currently exposes. Starts at
     * REPLY_CAP, grows by that step on "نمایش پاسخ‌های بیشتر", and is
     * widened to the target parent's reply count by addReply() (#2107) so a
     * freshly posted reply is never left outside the visible window.
     */
    public int $replyLimit = self::REPLY_CAP;

    public string $body = '';

    public ?int $replyToId = null;

    public string $replyBody = '';

    public bool $showModal = false;

    public bool $editing = false;

    public ?int $editCommentId = null;

    public string $editBody = '';

    protected $listeners = ['openComments' => 'openForTicket'];

    public function openForTicket(int $ticketId): void
    {
        $this->ticketId = $ticketId;
        $this->body = '';
        $this->replyToId = null;
        $this->replyBody = '';
        $this->editing = false;
        $this->editCommentId = null;
        $this->replyLimit = self::REPLY_CAP;
        $this->resetPage('commentsPage');
        $this->loadTicket();
        $this->showModal = true;
    }

    public function close(): void
    {
        $this->showModal = false;
        $this->ticketId = null;
    }

    /**
     * #1176: the comment thread's ticket is no longer a public model prop —
     * hydration re-fetched a public prop by key WITHOUT relations, so any
     * update unrelated to comments dropped `user.person`/`children` and the
     * template lazy-loaded them per comment. The id stays public; the model
     * is the computed one request behind it. Fully qualified attribute — a
     * top-of-file import would shift this anonymous class's identity line
     * and break its line-keyed PHPStan baseline entries.
     */
    #[\Livewire\Attributes\Computed]
    public function ticket(): ?Ticket
    {
        if (! $this->ticketId) {
            return null;
        }

        $accessibleIds = app(AccessService::class)->accessibleUnitIds();

        // #2072: this computed is now the ticket HEADER only. The thread used
        // to be eager-loaded here with no pagination and no child cap, so
        // opening the modal (and every write afterwards) loaded the whole
        // thread. The roots live in the paginated `comments()` computed below.
        return Ticket::query()
            ->whereKey($this->ticketId)
            ->where(fn ($q) => $q->whereIn('unit_id', $accessibleIds))
            ->first();
    }

    /**
     * #2072: the paginated root thread. Roots are newest-first at
     * ROOT_PAGE_SIZE per page; every reply level is capped at `replyLimit`
     * per parent. A plain `limit()` on an eager load is rewritten by Laravel
     * into a window function (`ROW_NUMBER() OVER (PARTITION BY parent_id)`),
     * so the cap really is per parent — one busy thread cannot starve another
     * root (the failure mode of a global limit, #1687). `withCount('children')`
     * lets the template tell a truncated level apart from a complete one.
     *
     * Only COMMENT_LIST_COLUMNS are selected at every depth, so `body_html`
     * is never hydrated.
     *
     * @return \Illuminate\Pagination\LengthAwarePaginator<int, TicketComment>
     */
    #[\Livewire\Attributes\Computed]
    public function comments(): \Illuminate\Pagination\LengthAwarePaginator
    {
        // Scoped current-state lookup: the same fail-closed query as the
        // header computed, without touching the magic computed property
        // (PHPStan cannot see #[Computed] members on an anonymous class).
        $ticket = $this->accessibleThreadTicket();

        if (! $ticket) {
            return new \Illuminate\Pagination\LengthAwarePaginator([], 0, self::ROOT_PAGE_SIZE, 1, ['pageName' => 'commentsPage']);
        }

        // #1705: the top-level loop renders ROOTS only (a reply used to render
        // twice — once as a top-level card and once under its parent). The
        // thread is capped at depth 3 by both writers, so three `children`
        // levels are eager-loaded and rendered recursively; roots newest-first,
        // children oldest-first (API parity).
        return TicketComment::query()
            ->where('ticket_id', $ticket->id)
            ->select(self::COMMENT_LIST_COLUMNS)
            ->withCount('children')
            ->whereNull('parent_id')
            ->with([
                'user:'.self::REPLY_AUTHOR_COLUMNS,
                'user.person:'.self::REPLY_AUTHOR_PERSON_COLUMNS,
                'children' => fn ($c) => $c
                    ->select(self::COMMENT_LIST_COLUMNS)
                    ->withCount('children')
                    ->orderBy('id')
                    ->limit($this->replyLimit)
                    ->with([
                        'user:'.self::REPLY_AUTHOR_COLUMNS,
                        'user.person:'.self::REPLY_AUTHOR_PERSON_COLUMNS,
                        'children' => fn ($g) => $g
                            ->select(self::COMMENT_LIST_COLUMNS)
                            ->withCount('children')
                            ->orderBy('id')
                            ->limit($this->replyLimit)
                            ->with([
                                'user:'.self::REPLY_AUTHOR_COLUMNS,
                                'user.person:'.self::REPLY_AUTHOR_PERSON_COLUMNS,
                                'children' => fn ($gg) => $gg
                                    ->select(self::COMMENT_LIST_COLUMNS)
                                    ->withCount('children')
                                    ->orderBy('id')
                                    ->limit($this->replyLimit)
                                    ->with([
                                        'user:'.self::REPLY_AUTHOR_COLUMNS,
                                        'user.person:'.self::REPLY_AUTHOR_PERSON_COLUMNS,
                                    ]),
                            ]),
                    ]),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::ROOT_PAGE_SIZE, ['*'], 'commentsPage');
    }

    /**
     * Invalidate the computed thread so the next read reloads it. Kept as its
     * own public method (`->call('loadTicket')` in the tests plus the open
     * path) — the query itself lives in the `#[Computed] ticket()` above.
     */
    public function loadTicket(): void
    {
        unset($this->ticket, $this->comments);
    }

    public function addComment(): void
    {
        // #1662: the same write on the API is gated on
        // `permission:create_ticket` (routes/api.php:180-181). Livewire does
        // not re-apply route middleware on POST /livewire/update, so the
        // mutator re-checks it itself — before validation, like #892.
        $this->authorize('create_ticket');

        $this->validate(['body' => 'required|string|min:1|max:5000']);

        $ticket = $this->accessibleThreadTicket();
        if (! $ticket) {
            return;
        }

        // #1521: `body` is the single source of truth; the thread renders it
        // escaped. `body_html` is retired and no longer mass-assigned.
        // #2284: a closed ticket is immutable — same locked guard as the API.
        if (! $this->writeOnOpenTicket($ticket, 'body', function () use ($ticket): void {
            TicketComment::create([
                'ticket_id' => $ticket->id,
                'user_id' => auth()->id(),
                'parent_id' => null,
                'body' => $this->body,
            ]);
        })) {
            return;
        }

        $this->body = '';
        // #2072: the new root is the newest comment, so it lands on page 1 of
        // the paginated `commentsPage` list.
        $this->resetPage('commentsPage');
        $this->refreshComments();
    }

    public function refreshComments(): void
    {
        // Reload the ticket and its paginated thread so the comments list
        // reflects the latest data immediately (no need to close & reopen the
        // modal).
        // #1176/#2072: binding constraint — this method must NOT be deleted;
        // as computeds the reload IS the unset: the next read re-runs the query.
        unset($this->ticket, $this->comments);
    }

    /**
     * #2072: reveal the next REPLY_CAP replies per parent. The cap is a
     * per-parent `limit()` (groupLimit), so raising it only lets truncated
     * parents render more. #2107 may set the same window higher (to a busy
     * parent's reply count) so a freshly posted reply stays visible — the
     * owner accepted that global widening over hiding the new reply.
     */
    public function loadMoreReplies(): void
    {
        $this->replyLimit += self::REPLY_CAP;

        unset($this->comments);
    }

    public function addReply(int $commentId): void
    {
        // #1662: API parity — the reply write is gated on `create_ticket` too.
        $this->authorize('create_ticket');

        $this->validate(['replyBody' => 'required|string|min:1|max:5000']);

        $ticket = $this->accessibleThreadTicket();
        if (! $ticket) {
            return;
        }

        $replyBody = $this->replyBody;
        $parent = null;
        $depthExceeded = false;

        // #2284 + #2305: the closed-ticket guard and the parent row lock share
        // one transaction. A closed ticket refuses replies too, and a
        // concurrent deleteWithReplies() serializes on the parent row; once it
        // commits, lockActive() returns null and the reply is refused instead
        // of becoming a live orphan beneath a trashed parent.
        if (! $this->writeOnOpenTicket($ticket, 'replyBody', function () use ($commentId, $ticket, $replyBody, &$parent, &$depthExceeded): void {
            $parent = TicketComment::lockActive($commentId);

            // والد باید متعلق به همین تیکت باشد (ایشو #814) — وگرنه پاسخ به
            // کامنتِ تیکتِ دیگری گره می‌خورد.
            if (! $parent || $parent->ticket_id !== $ticket->id) {
                throw new AuthorizationException;
            }

            // #1662: the API refuses a reply whose parent is already at depth 3
            // (TicketCommentController:135-139 → 422
            // `Maximum thread depth reached (3).`); a direct Livewire call must
            // not be able to grow the thread without bound.
            if ($this->getThreadDepth($parent) >= 3) {
                $depthExceeded = true;

                return;
            }

            TicketComment::create([
                'ticket_id' => $ticket->id,
                'user_id' => auth()->id(),
                'parent_id' => $parent->id,
                'body' => $replyBody,
            ]);
        })) {
            return;
        }

        if ($depthExceeded) {
            $this->addError('replyBody', 'حداکثر عمق پاسخ ۳ سطح است.');

            return;
        }

        // #2107: replies render oldest-first and are capped at `replyLimit`
        // per parent, so a reply appended to a parent already at the cap lands
        // past the visible window. Widen the window to this parent's full
        // reply count (never shrink it) so the new reply is visible in the
        // same round-trip instead of looking like a failed post.
        if ($parent instanceof TicketComment) {
            $this->replyLimit = max($this->replyLimit, $parent->children()->count());
        }

        $this->replyBody = '';
        $this->replyToId = null;
        $this->refreshComments();

        $this->success('پاسخ با موفقیت ثبت شد', position: 'toast-bottom');
    }

    public function startReply(int $commentId): void
    {
        $this->replyToId = $commentId;
        $this->replyBody = '';
    }

    public function cancelReply(): void
    {
        $this->replyToId = null;
        $this->replyBody = '';
    }

    public function startEdit(int $commentId): void
    {
        // فقط وضعیت UI؛ قاعله‌ی مالکیت/پنجره‌ی ۱۵ دقیقه‌ای در
        // TicketCommentPolicy زندگی می‌کند (ایشو #814) — اینجا کپی نمی‌شود.
        // عبور از findTicketComment لازم است: editBody state عمومیِ Livewire
        // است و سپردن بدنه‌ی کامنتِ تیکتِ دیگر به آن = نشت خواندنی.
        $comment = $this->findTicketComment($commentId);

        $this->editCommentId = $commentId;
        $this->editBody = $comment->body;
        $this->editing = true;
    }

    public function saveEdit(): void
    {
        $this->validate(['editBody' => 'required|string|min:1|max:5000']);

        if (! $this->editCommentId) {
            return;
        }

        $editCommentId = $this->editCommentId;
        $editBody = $this->editBody;

        $ticket = $this->accessibleThreadTicket();
        if (! $ticket) {
            return;
        }

        // #2284 + #2305: the closed-ticket guard and the row lock share one
        // transaction; a concurrent soft-delete committed while we waited
        // makes the row disappear.
        if (! $this->writeOnOpenTicket($ticket, 'editBody', function () use ($editCommentId, $editBody): void {
            $comment = $this->lockTicketComment($editCommentId);
            $this->authorize('update', $comment);

            $comment->update([
                'body' => $editBody,
            ]);
        })) {
            return;
        }

        $this->editing = false;
        $this->editCommentId = null;
        $this->editBody = '';
    }

    public function cancelEdit(): void
    {
        $this->editing = false;
        $this->editCommentId = null;
        $this->editBody = '';
    }

    public function deleteComment(int $commentId): void
    {
        $comment = $this->findTicketComment($commentId);
        $this->authorize('delete', $comment);

        $ticket = $this->accessibleThreadTicket();
        if (! $ticket) {
            return;
        }

        if (! $this->writeOnOpenTicket($ticket, 'body', function () use ($comment): void {
            $comment->deleteWithReplies();
        })) {
            return;
        }

        $this->refreshComments();

        // #2072: deleting the last root on the open page must not leave the
        // modal on an empty page. Clamp to the last page that still has rows
        // (owner decision — clamp, not reset to page 1).
        $lastPage = max(1, (int) ceil($this->rootCommentCount() / self::ROOT_PAGE_SIZE));
        if ((int) $this->getPage('commentsPage') > $lastPage) {
            $this->setPage($lastPage, 'commentsPage');
            unset($this->comments);
        }
    }

    /**
     * Load a comment only if it belongs to the ticket whose modal is open.
     * Anything else (missing comment, no open ticket, a comment from another
     * ticket) is refused — that is the cross-ticket IDOR of issue #814; the
     * API already enforces the same `$comment->ticket_id === $ticket->id`.
     */
    private function findTicketComment(int $commentId): TicketComment
    {
        $comment = TicketComment::find($commentId);

        if (! $comment) {
            throw new AuthorizationException;
        }

        return $this->assertCommentInThread($comment);
    }

    /**
     * Lock a live comment that belongs to the open ticket. Must be called
     * inside a transaction (#2305). Throws AuthorizationException for a
     * missing/trashed/cross-ticket comment, matching findTicketComment.
     */
    private function lockTicketComment(int $commentId): TicketComment
    {
        $comment = TicketComment::lockActive($commentId);

        if (! $comment) {
            throw new AuthorizationException;
        }

        return $this->assertCommentInThread($comment);
    }

    private function assertCommentInThread(TicketComment $comment): TicketComment
    {
        $threadTicket = $this->accessibleThreadTicket();

        if (! $threadTicket || $comment->ticket_id !== $threadTicket->id) {
            throw new AuthorizationException;
        }

        return $comment;
    }

    /**
     * Depth of a comment in its thread (root = 0), mirroring
     * Api\TicketCommentController::getThreadDepth() — the API rejects a reply
     * whose parent is already at depth 3 ("Maximum thread depth reached (3).",
     * 422), so a thread never grows past four levels.
     *
     * The API reads the chain with a recursive CTE over the raw table, which
     * does not apply the SoftDeletes scope — a soft-deleted ancestor still
     * counts there. `withTrashed()` below keeps the two paths in agreement.
     *
     * Walks at most 3 ancestors: the caller only needs the `>= 3` decision,
     * which also bounds the query count.
     */
    private function getThreadDepth(TicketComment $comment): int
    {
        $depth = 0;
        $node = $comment;

        while ($node->parent_id !== null && $depth < 3) {
            $node = TicketComment::withTrashed()->find($node->parent_id);

            if (! $node) {
                break;
            }

            $depth++;
        }

        return $depth;
    }

    /**
     * #2284: run a comment write under the same locked closed-ticket guard
     * every API/ticket/attachment write uses (#929/#1633/#2140). The row lock
     * and the write share one transaction so a concurrent complete()/reject()
     * cannot land between the check and the mutation.
     *
     * @param  callable(): void  $write
     */
    private function writeOnOpenTicket(Ticket $ticket, string $errorField, callable $write): bool
    {
        $outcome = \Illuminate\Support\Facades\DB::transaction(function () use ($ticket, $write): string {
            $row = \App\Services\TicketTransitionService::lockTicket($ticket->id);

            if ($row === null) {
                return 'missing';
            }

            if (\App\Services\TicketTransitionService::isClosed($row)) {
                return 'closed';
            }

            $write();

            return 'ok';
        });

        if ($outcome === 'ok') {
            return true;
        }

        $this->addError(
            $errorField,
            $outcome === 'closed'
                ? 'تیکت بسته است و امکان ثبت تغییر وجود ندارد.'
                : 'تیکت یافت نشد.',
        );

        return false;
    }

    /**
     * #1176: the open thread's ticket, re-derived from the public id with the
     * same fail-closed scope shape as the load — null when nothing is open or
     * the ticket has left the viewer's scope. The WRITE paths rule on this
     * current-state lookup instead of introspecting the computed model.
     */
    private function accessibleThreadTicket(): ?Ticket
    {
        if (! $this->ticketId) {
            return null;
        }

        return Ticket::query()
            ->whereKey($this->ticketId)
            ->where(fn ($q) => $q->whereIn('unit_id', app(AccessService::class)->accessibleUnitIds()))
            ->first();
    }

    /**
     * #2072: number of root comments currently in the thread — used only to
     * clamp the page after a delete, not to render anything.
     */
    private function rootCommentCount(): int
    {
        $ticket = $this->accessibleThreadTicket();

        if (! $ticket) {
            return 0;
        }

        return $ticket->comments()->whereNull('parent_id')->count();
    }
};
?>

<div>
    <x-modal wire:model="showModal" title="کامنت‌ها و گفتگو" separator class="max-w-2xl">
        @if ($this->ticket)
            @php
                $ticketIsOpen = ! in_array($this->ticket->status, \App\Models\Ticket::CLOSED_STATUSES, true)
                    && $this->ticket->archived_at === null;
            @endphp
            <div class="space-y-4 text-right" dir="rtl">
                {{-- Ticket header --}}
                <div class="p-3 bg-base-200/60 rounded-lg">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-sm">{{ $this->ticket->ticket_code }}</span>
                        <span class="badge badge-sm">{{ $this->ticket->status_name }}</span>
                    </div>
                    <p class="text-sm mt-1">{{ $this->ticket->subject }}</p>
                </div>

                {{-- Issue #2347 (F-6): show the form only to a holder who can submit on an open ticket. --}}
                @if (! $ticketIsOpen)
                    <p class="text-xs text-base-content/60">این تیکت بسته است و امکان ثبت کامنت وجود ندارد.</p>
                @elseif (! auth()->user()?->can('create_ticket'))
                    <p class="text-xs text-base-content/60">شما مجوز ثبت کامنت و پاسخ را ندارید.</p>
                @endif

                @can('create_ticket')
                    @if ($ticketIsOpen)
                        {{-- New comment form --}}
                        <div class="flex gap-2 items-start">
                            <x-input wire:model="body" placeholder="نظر خود را بنویسید..." class="flex-1" />
                            <x-ui.icon-button name="ارسال کامنت" icon="o-paper-airplane" wire:click="addComment" class="btn-primary btn-sm" spinner />
                        </div>
                        @error('body') <p class="text-error text-xs">{{ $message }}</p> @enderror
                    @endif
                @endcan

                {{-- Comments list (roots paginated 20/page, #2072) --}}
                <div class="space-y-3 max-h-96 overflow-y-auto pr-1">
                    @forelse ($this->comments as $comment)
                        @include('livewire.tickets._comment-node', [
                            'comment' => $comment,
                            'depth' => 0,
                            'replyToId' => $this->replyToId,
                            'editing' => $this->editing,
                            'editCommentId' => $this->editCommentId,
                            'ticketIsOpen' => $ticketIsOpen,
                        ])
                    @empty
                        <p class="text-center text-sm text-base-content/50 py-8">هنوز کامنتی ثبت نشده است.</p>
                    @endforelse
                </div>

                {{-- #2072: roots are paginated; "show more" walks to the next
                     (older) page instead of loading the whole thread. --}}
                @if ($this->comments->hasPages())
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs text-base-content/60">{{ $this->comments->total() }} کامنت</span>
                        <div class="flex gap-2">
                            @if (! $this->comments->onFirstPage())
                                <x-button label="کامنت‌های جدیدتر" wire:click="previousPage('commentsPage')" class="btn-ghost btn-xs" />
                            @endif
                            @if ($this->comments->hasMorePages())
                                <x-button label="نمایش بیشتر" wire:click="nextPage('commentsPage')" class="btn-primary btn-xs" />
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        @endif

        <x-slot:actions>
            <x-button label="بستن" wire:click="close" class="btn-ghost" />
        </x-slot:actions>
    </x-modal>
</div>
