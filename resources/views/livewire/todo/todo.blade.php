<?php

use App\Models\Ticket;
use App\Models\Todo;
use App\Services\AccessService;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\JalaliDateFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Mary\Traits\Toast;

return new class extends Component
{
    use Toast;

    /**
     * Issue #2288 (#2265 audit, finding 1): the route gate
     * (`role_or_permission:calendar`) does not run on `/livewire/update`, so
     * `getEvents()` — rendered from `with()` — stayed reachable after a
     * mid-session revoke. `boot()` re-authorizes on mount AND hydrate.
     */
    public function boot(): void
    {
        $this->authorize('calendar');
    }

    public bool $showHelpModal = false;

    public bool $modal = false;

    public string $title = '';

    public $start_at;

    public $end_at;

    #[Locked]
    public ?int $editingId = null;

    public bool $is_completed = false;

    public ?int $unit_id = null;

    public $start_date_picker;

    public $start_time_picker;

    public $end_date_picker;

    public $end_time_picker;

    #[Locked]
    public ?string $calendarStart = null;

    #[Locked]
    public ?string $calendarEnd = null;

    public function mount(): void
    {
        // #2113: the session unit is the only source for this default. A
        // person's HR `u_id` is not a scope grant (#1830), so it must not seed
        // the form — `null` is the honest answer and `save()` treats it as the
        // creator-owned null-unit bucket (#838).
        $this->unit_id = session('current_unit_id');

        // Issue #1169: the first paint used to run `getEvents()` with a null
        // range — an unbounded query cached under the `:all:` key — and
        // FullCalendar's `datesSet` immediately discarded that payload for a
        // date-filtered one. Seed the window the month grid actually shows so
        // the first render costs the same as the second.
        [$this->calendarStart, $this->calendarEnd] = $this->calendarWindowFor(now());
    }

    /**
     * Issue #1169: the window FullCalendar's `dayGridMonth` really covers.
     * With `firstDay: 6` the grid starts on the Saturday on/before the 1st and
     * ends on the Saturday after the last day — `subWeek()` is not that
     * boundary for every month, which is why a `subWeek()` window never
     * matched `datesSet` and the redundant first refetch survived.
     *
     * Both bounds are ISO 8601 (`toIso8601String()`) so they compare exactly
     * with the `info.startStr` / `info.endStr` FullCalendar sends.
     *
     * `\Carbon\CarbonInterface` is spelled out on purpose: an import above the
     * anonymous class would shift it off line 14, and the PHPStan baseline is
     * keyed to that line.
     *
     * @return array{0: string, 1: string}
     */
    public function calendarWindowFor(\Carbon\CarbonInterface $date): array
    {
        $start = $date->copy()->startOfMonth()->startOfDay();
        $start->subDays(((int) $start->format('w') + 1) % 7);

        $end = $date->copy()->endOfMonth()->startOfDay();
        $daysToSaturday = (6 - (int) $end->format('w')) % 7;
        $end->addDays($daysToSaturday === 0 ? 7 : $daysToSaturday);

        return [$start->toIso8601String(), $end->toIso8601String()];
    }

    public function fetchEvents(mixed $start, mixed $end): void
    {
        // Issue #892/#975/#978: the route gate (`role_or_permission:calendar`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('calendar');

        // Issue #1811: Livewire methods are callable with arbitrary arguments
        // over `/livewire/update`. A non-string or unparseable bound must be a
        // friendly error, never a Postgres invalid-timestamp 500 from
        // `getEvents()`. `''` still means "no bound". The parsed value is
        // normalised because `Carbon::parse('2026-02-30')` overflows to
        // 2026-03-02 instead of throwing, while Postgres rejects it.
        // `toIso8601String()` (not the naive `format()`) keeps the seeded
        // `calendarWindowFor()` value byte-identical, so the first-paint cache
        // entry survives the first navigation (#1169/#982).
        $bounds = [];
        foreach ([$start, $end] as $value) {
            if (! is_string($value)) {
                $this->dispatch('swal', ['title' => 'تاریخ واردشده معتبر نیست.', 'icon' => 'error']);

                return;
            }
            if (trim($value) === '') {
                $bounds[] = '';

                continue;
            }
            try {
                $bounds[] = Carbon::parse($value)->toIso8601String();
            } catch (\Throwable) {
                $this->dispatch('swal', ['title' => 'تاریخ واردشده معتبر نیست.', 'icon' => 'error']);

                return;
            }
        }

        [$this->calendarStart, $this->calendarEnd] = $bounds;
        $this->dispatch('calendar-updated', events: $this->getEvents());
    }

    public function getEvents(): array
    {
        $user = auth()->user();
        $accessService = app(AccessService::class);
        $accessibleIds = $accessService->accessibleUnitIds($user);

        $ticketsEnabled = \App\Support\Features::ticketsEnabled();

        // Build cache key from accessible IDs + date range + user context (Issue #389).
        // Issue #1290: the service owns the version and hashes the extra axis.
        return app(CacheInvalidationServiceInterface::class)->remember('calendar', \App\Support\ScopeCacheKey::hash($accessibleIds), function () use ($accessibleIds, $ticketsEnabled) {
            // Base query with date range filtering for performance.
            // Null-unit contract (#838): a null-unit todo belongs to its creator —
            // listed only to the creator, never to every calendar holder.
            $userId = Auth::id();
            $todoQuery = Todo::query()
                ->where(function ($q) use ($accessibleIds, $userId) {
                    $q->whereIn('unit_id', $accessibleIds)
                        ->orWhere(fn ($qq) => $qq->whereNull('unit_id')->where('user_id', $userId));
                });

            // تیکت‌ها — #2411: bypass the ticket contribution in the preview
            // edition; the shared todo calendar keeps working unchanged.
            // #847: `task_title` leaked a todo the viewer cannot reach. This
            // page is gated by `calendar` alone — not a ticket permission at
            // all — so it was the cheapest read in the whole chain. The scope
            // goes on the eager-load itself, so an out-of-scope task arrives as
            // `null` and the title is never emitted. A null-unit todo belongs
            // to its creator (#838 contract).
            $ticketQuery = null;

            if ($ticketsEnabled) {
                $taskScope = fn ($q) => $q->whereIn('unit_id', $accessibleIds)
                    ->orWhere(fn ($q) => $q->whereNull('unit_id')->where('user_id', \Illuminate\Support\Facades\Auth::id()));

                $ticketQuery = Ticket::accessible()
                    ->whereHas('task')
                    ->with(['task' => $taskScope])
                    ->open();
            }

            // Apply date range filter when available
            if ($this->calendarStart) {
                $windowStart = $this->calendarStart;
                // Issue #1871: a todo is visible in every window its range
                // overlaps, not only the window it starts in. A todo with no
                // end is a point event and stays in its start window only —
                // without that arm it would leak into every later month.
                $todoQuery->where(function ($q) use ($windowStart) {
                    $q->where(fn ($point) => $point->whereNull('end_at')->where('start_at', '>=', $windowStart))
                        ->orWhere('end_at', '>=', $windowStart);
                });
                if ($ticketQuery !== null) {
                    $ticketQuery->where('created_at', '>=', $this->calendarStart);
                }
            }
            if ($this->calendarEnd) {
                $todoQuery->where('start_at', '<=', $this->calendarEnd);
                if ($ticketQuery !== null) {
                    $ticketQuery->where('created_at', '<=', $this->calendarEnd);
                }
            }

            // #1839: the unfiltered (or half-open) path has no date bound at
            // all. This is defense-in-depth against fabricated calls — mount()
            // seeds a month window and the only JS caller always sends one.
            // `orderBy` keeps the capped rows deterministic (both columns are
            // indexed); the windowed path is untouched.
            if (! $this->calendarStart || ! $this->calendarEnd) {
                $todoQuery->orderBy('start_at')->take(500);
                if ($ticketQuery !== null) {
                    $ticketQuery->orderBy('created_at')->take(500);
                }
            }

            // وظایف
            $todoEvents = $todoQuery
                // #1839: only the mapped columns; unit_id/user_id are WHERE-only.
                ->select(['id', 'title', 'start_at', 'end_at', 'is_completed'])
                ->get()
                ->map(function ($todo) {
                    return [
                        'id' => 'todo-'.$todo->id,
                        'title' => $todo->title,
                        'start' => $todo->start_at,
                        'end' => $todo->end_at,
                        'color' => $todo->is_completed ? '#10b981' : '#3b82f6',
                        'allDay' => false,
                        'extendedProps' => [
                            'type' => 'todo',
                            'is_completed' => $todo->is_completed,
                        ],
                    ];
                })->toArray();

            // تیکت‌ها
            $ticketEvents = $ticketQuery === null
                ? []
                : $ticketQuery
                    // #1839: only the mapped columns; `content` (TEXT up to 20000)
                    // is never read. `created_at` feeds `start`; `task_id` matches
                    // the eager load above.
                    ->select(['id', 'subject', 'ticket_code', 'status', 'priority', 'task_id', 'created_at'])
                    ->get()
                    ->map(function ($ticket) {
                        $priorityColors = ['urgent' => '#ef4444', 'normal' => '#f59e0b', 'low' => '#6b7280'];
                        $priorityLabels = Ticket::PRIORITY_LABELS;

                        return [
                            'id' => 'ticket-'.$ticket->id,
                            'title' => '🎫 '.$ticket->subject,
                            'start' => $ticket->created_at,
                            'color' => $priorityColors[$ticket->priority] ?? '#f59e0b',
                            'allDay' => false,
                            'extendedProps' => [
                                'type' => 'ticket',
                                'ticket_code' => $ticket->ticket_code,
                                'status' => $ticket->status_name,
                                'priority' => $priorityLabels[$ticket->priority] ?? 'عادی',
                                'task_id' => $ticket->task?->id,
                                'task_title' => $ticket->task?->title,
                            ],
                        ];
                    })->toArray();

            return array_merge($todoEvents, $ticketEvents);
        }, 2, [
            'user' => $user->id,
            'start' => $this->calendarStart ?? 'all',
            'end' => $this->calendarEnd ?? 'all',
            'tickets' => $ticketsEnabled,
        ]);
    }

    public function openModal()
    {
        // Issue #892/#975/#978: the route gate (`role_or_permission:calendar`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('calendar');

        $this->reset(['title', 'editingId', 'is_completed', 'start_date_picker', 'start_time_picker', 'end_date_picker', 'end_time_picker']);
        // #2113: no person-unit fallback (see mount()).
        $this->unit_id = session('current_unit_id');
        $this->modal = true;
    }

    public function openCreateModal($start, $end)
    {
        // Issue #892/#975/#978: the route gate (`role_or_permission:calendar`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('calendar');

        // Issue #1811: Livewire methods are callable with arbitrary arguments
        // over `/livewire/update`, so the dates are untrusted. Validate BEFORE
        // any assignment: the old order wrote `start_at`/`end_at` first, which
        // would leave garbage in state even with a try/catch around the parse.
        if (($start !== null && ! is_string($start)) || ($end !== null && ! is_string($end))) {
            $this->dispatch('swal', ['title' => 'تاریخ واردشده معتبر نیست.', 'icon' => 'error']);

            return;
        }

        try {
            $startCarbon = ($start !== null && trim($start) !== '') ? Carbon::parse($start) : null;
            $endCarbon = ($end !== null && trim($end) !== '') ? Carbon::parse($end) : null;
        } catch (\Throwable) {
            $this->dispatch('swal', ['title' => 'تاریخ واردشده معتبر نیست.', 'icon' => 'error']);

            return;
        }

        $this->reset(['title', 'editingId', 'is_completed', 'start_date_picker', 'start_time_picker', 'end_date_picker', 'end_time_picker']);
        // #2113: no person-unit fallback (see mount()).
        $this->unit_id = session('current_unit_id');
        $this->start_at = $start;
        $this->end_at = $end;

        if ($startCarbon) {
            $this->start_date_picker = JalaliDateFormatter::format($startCarbon);
            $this->start_time_picker = $startCarbon->format('H:i');
        }
        if ($endCarbon) {
            $this->end_date_picker = JalaliDateFormatter::format($endCarbon);
            $this->end_time_picker = $endCarbon->format('H:i');
        }

        $this->modal = true;
    }

    public function updateTodoDates(string $todoId, string $startDate, ?string $endDate = null): void
    {
        // Issue #892/#975/#978: the route gate (`role_or_permission:calendar`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('calendar');

        $todo = Todo::find($todoId);

        if (! $todo || ! $this->isTodoAccessible($todo)) {
            return;
        }

        // #1659: FullCalendar sends `endStr === ''` for an event with no end.
        // `'' ?? $startDate` is still '' and Eloquent's datetime cast parses ''
        // as now(), so blank must be normalised to null BEFORE the range is
        // resolved — otherwise this path itself can store end < start.
        // #1822: "no end supplied" means "no end", never "end = start".
        // FullCalendar's endStr is '' for an event without an end (re-checked
        // on v7.1.5 for #2081), so a pure drag must not fabricate a deadline.
        $endDate = $endDate !== null && trim($endDate) !== '' ? $endDate : null;

        try {
            $start = Carbon::parse($startDate);
            $end = $endDate !== null ? Carbon::parse($endDate) : null;
        } catch (\Exception) {
            $this->dispatch('swal', ['title' => 'تاریخ واردشده معتبر نیست.', 'icon' => 'error']);
            $this->dispatch('calendar-updated', events: $this->getEvents());

            return;
        }

        if ($end !== null && $end->lt($start)) {
            $this->dispatch('swal', ['title' => 'تاریخ پایان نمی‌تواند قبل از تاریخ شروع باشد.', 'icon' => 'error']);
            $this->dispatch('calendar-updated', events: $this->getEvents());

            return;
        }

        $todo->update(['start_at' => $start, 'end_at' => $end]);

        app(CacheInvalidationServiceInterface::class)->increment('calendar');

        $this->dispatch('swal', ['title' => 'تاریخ وظیفه به‌روزرسانی شد', 'icon' => 'success']);
        $this->dispatch('calendar-updated', events: $this->getEvents());
    }

    public function editEvent($id): void
    {
        // Issue #892/#975/#978: the route gate (`role_or_permission:calendar`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('calendar');

        $todo = Todo::find($id);

        if (! $this->isTodoAccessible($todo)) {
            $this->error('شما دسترسی به این تسک را ندارید');

            return;
        }

        $this->editingId = $id;
        $this->title = $todo->title;
        $this->is_completed = $todo->is_completed;
        $this->unit_id = $todo->unit_id;
        $this->start_at = $todo->start_at;
        $this->end_at = $todo->end_at;

        if ($todo->start_at) {
            $carbon = Carbon::parse($todo->start_at);
            $this->start_date_picker = JalaliDateFormatter::format($carbon);
            $this->start_time_picker = $carbon->format('H:i');
        }
        if ($todo->end_at) {
            $carbon = Carbon::parse($todo->end_at);
            $this->end_date_picker = JalaliDateFormatter::format($carbon);
            $this->end_time_picker = $carbon->format('H:i');
        }

        $this->modal = true;
    }

    public function save(): void
    {
        // Issue #892/#975/#978: the route gate (`role_or_permission:calendar`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('calendar');

        $this->validate([
            'title' => 'required|string|min:3|max:255',
            'start_date_picker' => ['required', 'string', $this->jalaliDateRule()],
            'end_date_picker' => ['nullable', 'string', $this->jalaliDateRule()],
            'start_time_picker' => ['nullable', 'string', 'date_format:H:i'],
            'end_time_picker' => ['nullable', 'string', 'date_format:H:i'],
        ]);

        // Validate unit_id is accessible
        $accessibleIds = app(AccessService::class)->accessibleUnitIds(auth()->user());
        if ($this->unit_id !== null && ! in_array($this->unit_id, $accessibleIds, true)) {
            $this->error('شما مجاز به ایجاد/ویرایش تسک در این واحد نیستید');

            return;
        }

        // #838: scope-check the TARGET row, not just the submitted unit_id.
        // Without this, editingId can point at a foreign-unit todo and
        // updateOrCreate rewrites + relocates it into the actor's unit.
        if ($this->editingId) {
            $stored = Todo::find($this->editingId);

            if (! $this->isTodoAccessible($stored)) {
                $this->error('شما دسترسی به این تسک را ندارید');

                return;
            }

            // Relocation-safe: an edit must not park a unit-scoped row into
            // the ownerless null-unit bucket.
            if ($this->unit_id === null && $stored->unit_id !== null) {
                $this->error('شما مجاز به ایجاد/ویرایش تسک در این واحد نیستید');

                return;
            }
        }

        $startMildadi = $this->convertToMiladi($this->start_date_picker, $this->start_time_picker);

        if ($startMildadi === null) {
            $this->addError('start_date_picker', 'تاریخ واردشده معتبر نیست.');

            return;
        }

        $endMildadi = null;
        if ($this->end_date_picker) {
            $endMildadi = $this->convertToMiladi($this->end_date_picker, $this->end_time_picker);

            if ($endMildadi === null) {
                $this->addError('end_date_picker', 'تاریخ واردشده معتبر نیست.');

                return;
            }
        }

        if ($endMildadi !== null && $endMildadi->lt($startMildadi)) {
            $this->addError('end_date_picker', 'تاریخ پایان نمی‌تواند قبل از تاریخ شروع باشد.');

            return;
        }

        if ($this->editingId) {
            // #2345: an edit must never create a row. `updateOrCreate` used to
            // insert an ownerless replacement when the todo was deleted between
            // edit-load and save (resurrection), and the scope check above ran
            // outside any lock. Re-read the target under `FOR UPDATE`, re-check
            // access against the locked row, and fail cleanly when it is gone.
            $updated = \Illuminate\Support\Facades\DB::transaction(function () use ($startMildadi, $endMildadi): bool {
                $todo = Todo::query()->whereKey($this->editingId)->lockForUpdate()->first();

                if ($todo === null || ! $this->isTodoAccessible($todo)) {
                    return false;
                }

                // `is_completed` is deliberately absent: completion is owned by
                // the locked toggle, and writing the modal's stale copy here
                // undid a concurrent (correct) toggle.
                $todo->update([
                    'title' => $this->title,
                    'start_at' => $startMildadi,
                    'end_at' => $endMildadi,
                    'unit_id' => $this->unit_id,
                ]);

                return true;
            });

            if (! $updated) {
                $this->error('این تسک دیگر وجود ندارد');

                return;
            }
        } else {
            // #2345: `user_id` belongs in the INSERT itself. A separate
            // follow-up update left an ownerless row behind when it failed.
            Todo::create([
                'title' => $this->title,
                'start_at' => $startMildadi,
                'end_at' => $endMildadi,
                'is_completed' => $this->is_completed,
                'unit_id' => $this->unit_id,
                'user_id' => Auth::id(),
            ]);
        }

        $this->success('با موفقیت ذخیره شد');
        $this->modal = false;

        $this->reset(['title', 'editingId', 'is_completed', 'start_date_picker', 'start_time_picker', 'end_date_picker', 'end_time_picker']);

        $this->invalidateEventCache();
        $this->dispatch('calendar-updated', events: $this->getEvents());
    }

    /**
     * Strict Jalali `Y/m/d` rule for the pickers (issue #1655).
     *
     * The inputs are readonly pickers, but Livewire properties are
     * server-trusted, so `/livewire/update` can carry an impossible date.
     * `parseStrict()` rejects it instead of letting morilog normalise it.
     * Empty values pass — `end_date_picker` is optional.
     */
    private function jalaliDateRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            if (\App\Support\JalaliDateRange::parseStrict($value) === null) {
                $fail('تاریخ واردشده معتبر نیست.');
            }
        };
    }

    private function convertToMiladi(mixed $date, mixed $time): ?Carbon
    {
        if (! is_string($date)) {
            return null;
        }

        $parsed = \App\Support\JalaliDateRange::parseStrict($date);

        if ($parsed === null) {
            return null;
        }

        $time = is_string($time) && $time !== '' ? $time : '00:00';

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            return null;
        }

        [$hour, $minute] = array_map('intval', explode(':', $time));

        return $parsed->setTime($hour, $minute);
    }

    /**
     * Invalidate calendar event cache for current user
     */
    private function invalidateEventCache(): void
    {
        // Version-based invalidation covers all users and date ranges (Issue #389)
        app(CacheInvalidationServiceInterface::class)->increment('calendar');
    }

    public function delete(): void
    {
        // Issue #892/#975/#978: the route gate (`role_or_permission:calendar`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('calendar');

        if ($this->editingId) {
            $todo = Todo::find($this->editingId);

            if (! $this->isTodoAccessible($todo)) {
                $this->error('شما دسترسی به این تسک را ندارید');

                return;
            }

            try {
                $todo->delete();
                $this->success('تسک حذف شد');
                $this->modal = false;

                $this->reset(['title', 'editingId', 'is_completed', 'start_date_picker', 'start_time_picker', 'end_date_picker', 'end_time_picker']);

                $this->invalidateEventCache();
                $this->dispatch('calendar-updated', events: $this->getEvents());
            } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
                // Issue #892/#975/#978: defence in depth. The `authorize()` above sits
                // OUTSIDE this try, so the 403 never actually reaches here today —
                // this clause exists so that a later edit which moves the check
                // inside the try cannot turn a revoked holder's delete back into a
                // friendly toast, and so the #892/#975 static scan keeps a handle on
                // the ordering.
                throw $e;
            } catch (\Exception $e) {
                $this->error('امکان حذف وجود ندارد', position: 'toast-bottom');
            }
        }
    }

    public function closeModal()
    {
        $this->modal = false;
        $this->reset(['title', 'editingId', 'is_completed', 'start_date_picker', 'start_time_picker', 'end_date_picker', 'end_time_picker']);
    }

    public function toggleComplete(int $id): void
    {
        // Issue #892/#975/#978: the route gate (`role_or_permission:calendar`)
        // does not run on `/livewire/update`, so this mutator re-checks it here.
        // It must come FIRST — nothing below is scoped by anything a later
        // check could undo.
        $this->authorize('calendar');

        $todo = Todo::find($id);

        if ($todo === null || ! $this->isTodoAccessible($todo)) {
            $this->error('شما دسترسی به این تسک را ندارید');

            return;
        }

        // #1634: read-then-write lost updates — two concurrent toggles read the
        // same value and both write its inverse, so one toggle vanishes. Same
        // shape as the API path: lock the row, derive the new value from the
        // LOCKED read, write inside the same transaction. The write goes through
        // the model so `Todo::updated` still invalidates report_todos +
        // dashboard (AppServiceProvider). FQCN on purpose: no new `use` here.
        $toggled = \Illuminate\Support\Facades\DB::transaction(function () use ($todo): bool {
            $rows = \Illuminate\Support\Facades\DB::select(
                'SELECT id, is_completed FROM todos WHERE id = ? FOR UPDATE',
                [$todo->id],
            );

            if ($rows === []) {
                return false;
            }

            $todo->update(['is_completed' => ! (bool) $rows[0]->is_completed]);

            return true;
        });

        if (! $toggled) {
            $this->error('این تسک دیگر وجود ندارد');

            return;
        }

        $this->invalidateEventCache();
        $this->dispatch('calendar-updated', events: $this->getEvents());
    }

    public function with(): array
    {
        return [
            'events' => $this->getEvents(),
            // Issue #1169: the window the client compares its first `datesSet`
            // callback against. It resolves no todo/ticket data, so it needs no
            // `calendar` gate of its own.
            'calendarWindow' => [
                'start' => $this->calendarStart,
                'end' => $this->calendarEnd,
            ],
        ];
    }

    private function isTodoAccessible(?Todo $todo): bool
    {
        if (! $todo) {
            return false;
        }
        // Null-unit contract (#838): a null-unit todo belongs to its creator.
        if ($todo->unit_id === null) {
            return $todo->user_id === Auth::id();
        }
        $accessibleIds = app(AccessService::class)->accessibleUnitIds(auth()->user());

        return in_array($todo->unit_id, $accessibleIds);
    }
}; ?>
@php
    $ticketsEnabled = \App\Support\Features::ticketsEnabled();
@endphp

<div>
    <x-header title="تقویم سازمانی" separator progress-indicator>
        <x-slot:actions>
            <x-help:button section="todos" wireModel="showHelpModal" />
            <x-theme-selector />
            <x-button icon="o-plus" label="تسک جدید" class="btn-primary" wire:click="openModal" />
        </x-slot:actions>
    </x-header>

    {{-- لگند رنگ‌ها --}}
    <div class="flex flex-wrap gap-3 mb-4 px-2">
        <div class="flex items-center gap-1.5">
            <div class="w-3 h-3 rounded-full bg-[#3b82f6]"></div>
            <span class="text-xs">وظیفه در انتظار</span>
        </div>
        <div class="flex items-center gap-1.5">
            <div class="w-3 h-3 rounded-full bg-[#10b981]"></div>
            <span class="text-xs">وظیفه انجام شده</span>
        </div>
        @if($ticketsEnabled)
        <div class="flex items-center gap-1.5">
            <div class="w-3 h-3 rounded-full bg-[#ef4444]"></div>
            <span class="text-xs">تیکت فوری</span>
        </div>
        <div class="flex items-center gap-1.5">
            <div class="w-3 h-3 rounded-full bg-[#f59e0b]"></div>
            <span class="text-xs">تیکت عادی</span>
        </div>
        <div class="flex items-center gap-1.5">
            <div class="w-3 h-3 rounded-full bg-[#6b7280]"></div>
            <span class="text-xs">تیکت کم‌اهمیت</span>
        </div>
        @endif
    </div>

    <x-card shadow>
        <div wire:ignore>
            <div id="calendar" class="min-h-[600px]"></div>
        </div>
    </x-card>

    {{-- Inert data for the FullCalendar setup in todo-calendar.js.
         Must sit INSIDE the root element: Livewire drops trailing
         content after the root close tag (chunk-5 lesson). --}}
    <script type="application/json" nonce="{{ Vite::cspNonce() }}" id="todo-calendar-data">@json(['events' => $events, 'window' => $calendarWindow])</script>

    <x-modal wire:model="modal" title="جزئیات تسک" separator>
        <x-form wire:submit="save">
            <x-input label="عنوان فعالیت" wire:model="title" placeholder="مثلاً: جلسه فنی" maxlength="255" />

            <div class="space-y-4">
                <div class="form-control">
                    <label class="label">
                        <span class="label-text">تاریخ و ساعت شروع</span>
                    </label>
                    <div class="grid grid-cols-2 gap-2">
                        <input
                            type="text"
                            wire:model.live="start_date_picker"
                            class="input input-bordered w-full cursor-pointer"
                            placeholder="انتخاب تاریخ"
                            readonly
                            data-jdp
                            data-jdp-time="false"
                            data-jdp-format="YYYY/MM/DD"
                        />
                        <input
                            type="time"
                            wire:model.live="start_time_picker"
                            class="input input-bordered w-full"
                        />
                    </div>
                </div>

                <div class="form-control">
                    <label class="label">
                        <span class="label-text">تاریخ و ساعت پایان</span>
                    </label>
                    <div class="grid grid-cols-2 gap-2">
                        <input
                            type="text"
                            wire:model.live="end_date_picker"
                            class="input input-bordered w-full cursor-pointer"
                            placeholder="انتخاب تاریخ"
                            readonly
                            data-jdp
                            data-jdp-time="false"
                            data-jdp-format="YYYY/MM/DD"
                        />
                        <input
                            type="time"
                            wire:model.live="end_time_picker"
                            class="input input-bordered w-full"
                        />
                    </div>
                </div>
            </div>

            <x-toggle label="انجام شده" wire:model="is_completed" />

            <x-slot:actions>
                @if($editingId)
                    <x-ui.icon-button name="حذف کار" icon="o-trash" class="btn-error" wire:click="delete" wire:confirm="مطمئنی؟" />
                @endif
                <x-button label="لغو" wire:click="closeModal" />
                <x-button label="ذخیره" icon="o-check" class="btn-primary" type="submit" spinner="save" />
            </x-slot:actions>
        </x-form>
    </x-modal>

@assets
    {{-- Issue #984 / #1182: jalalidatepicker is used by this calendar page's
         date fields and ships here instead of in the global layout. `@assets`
         (not `@push('scripts')`) — the tag belongs in <head>, ahead of the page
         scripts, and Livewire evaluates new head assets before completing a
         `wire:navigate` swap.

         Issue #2081: FullCalendar 7.x is ESM-only (no `.global.min.js`), so it
         is no longer a vendored <script>. `resources/js/todo-calendar.js`
         dynamically imports `./todo-calendar-fullcalendar` only when this
         page's `#calendar` element exists, and Vite emits that chunk plus the
         classic theme CSS on demand — the page split survives. --}}
    <script src="{{ asset('js/other/jalalidatepicker.min.js') }}"></script>
@endassets

    <x-help:modal wireModel="showHelpModal" section="todos" />
</div>
