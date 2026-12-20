<?php

use App\Models\Ticket;
use App\Models\Todo;
use App\Models\Unit;
use App\Rules\AccessibleTodo;
use App\Rules\TicketTargetUnit;
use App\Services\AccessService;
use App\Services\TicketTransitionService;
use App\Traits\PersianNormalizer;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;
use Mary\Traits\Toast;

new class extends Component
{
    use PersianNormalizer;
    use Toast;
    use WithFileUploads;

    /**
     * Issue #2288 (#2265 audit, finding 1): the route gate
     * (`role_or_permission:create_ticket`) does not run on `/livewire/update`,
     * so `loadData()` stayed reachable after a mid-session revoke. `boot()`
     * re-authorizes on mount AND hydrate, before every public method.
     */
    public function boot(): void
    {
        \App\Support\Features::ensureTicketsEnabled();
        $this->authorize('create_ticket');
    }

    public bool $showHelpModal = false;

    public string $search = '';

    public ?int $unit_id = null;

    public bool $showDropdown = false;

    public string $subject = '';

    public string $content = '';

    public string $priority = 'normal';

    public array $files = [];

    public ?int $task_id = null;

    public $todos = [];

    public array $units = [];

    public function mount(): void
    {
        $this->loadData();
    }

    public function loadData(): void
    {
        $units = [];

        if (mb_strlen($this->search) >= 2) {
            $userUnitId = auth()->user()->person?->u_id;

            $query = Unit::where('can_receive_tickets', true)->where('is_active', true);

            if ($userUnitId) {
                $query->where('id', '!=', $userUnitId);
            }

            $units = $query->where('name', 'like', '%'.self::escapeLikeWildcards($this->search).'%')->take(5)->get()->toArray();
        }

        // وظایف باز در اسکوپ سازنده — نه فقط واحد جاری (تصمیم #847، گزینهٔ ج).
        // `->accessible('unit_id')` یک `whereIn` بدون شرط است، پس اسکوپ خالی
        // به `0 = 1` تبدیل می‌شود و هیچ ردیف بی‌واحدی لو نمی‌رود؛ برخلاف
        // `where('unit_id', $currentUnitId)` که برای کاربر بدون واحد
        // به `unit_id IS NULL` کامپایل می‌شد و همهٔ todoهای orphan را
        // برمی‌گرداند.
        // Explicit `whereIn` rather than the `accessible()` scope: the scope lives on
        // a trait, so PHPStan cannot resolve `Builder::accessible()`, and this
        // form is also what keeps the empty scope failing closed (`0 = 1`)
        // instead of dropping the predicate. See `AccessibleTodo` for the same
        // reasoning on the write side.
        // Issue #917: null-unit contract — a unit-less todo belongs to its
        // creator, so the picker offers the creator's own null-unit rows too
        // (the same grouped predicate `AccessibleTodo` enforces, written out
        // for the same PHPStan reason as above). The owner constraint lives
        // INSIDE the group, so foreign null-unit rows stay hidden.
        $accessibleIds = app(AccessService::class)->accessibleUnitIds();
        $creatorId = auth()->id();

        $this->todos = Todo::query()
            ->where(function ($q) use ($accessibleIds, $creatorId): void {
                $q->whereIn('unit_id', $accessibleIds);

                if ($creatorId !== null) {
                    $q->orWhere(fn ($qq) => $qq->whereNull('unit_id')->where('user_id', $creatorId));
                }
            })
            ->where('is_completed', false)
            ->take(50)
            ->get()
            ->toArray();

        $this->units = $units;
    }

    public function selectUnit($id, $name): void
    {
        $this->unit_id = $id;
        $this->search = $name;
        $this->showDropdown = false;
    }

    public function updatedSearch(): void
    {
        $this->unit_id = null;
        $this->showDropdown = true;
        $this->loadData();
    }

    public function updatedFiles(): void
    {
        $this->resetErrorBag('files');
        if (count($this->files) > 5) {
            $this->addError('files', 'حداکثر ۵ فایل مجاز است.');
            $this->files = [];

            return;
        }
        $this->validate(['files.*' => 'mimes:jpg,jpeg,png,pdf,zip,rar|max:5120']);
    }

    public function removeFile($index): void
    {
        if (isset($this->files[$index])) {
            unset($this->files[$index]);
            $this->files = array_values($this->files);
        }
    }

    public function resetForm(): void
    {
        $this->reset(['subject', 'content', 'priority', 'files', 'unit_id', 'search', 'task_id']);
        $this->showDropdown = false;
    }

    public function saveTicket(): void
    {
        // Issue #892: the route gate (`role_or_permission:create_ticket`,
        // routes/web.php:174) runs once, on the page load. Livewire does NOT
        // re-apply route middleware on POST /livewire/update, so without this
        // a session that lost `create_ticket` while the tab stayed open could
        // still create a ticket — plus its linked todo, attachments and the
        // unit-wide notification fan-out below.
        // It must come FIRST, outside the `try` that starts at :174.
        $this->authorize('create_ticket');

        $this->validate([
            'unit_id' => [
                'required',
                new TicketTargetUnit,
                function ($attribute, $value, $fail) {
                    if ($value == auth()->user()->person?->u_id) {
                        $fail('شما نمی‌توانید به واحد خودتان تیکت ارسال کنید.');
                    }
                },
            ],
            'subject' => 'required|string|min:5|max:255',
            'content' => 'required|string|min:10|max:20000',
            // #847: priority was also unvalidated, so the web form stored
            // values (`medium`, `high`) the CHECK constraint allows but the
            // picker and the API both refuse — and anything outside the set
            // raised SQLSTATE[23514]. Same three values as `TicketController`.
            'priority' => 'required|in:'.implode(',', Ticket::PRIORITIES),
            // #847: the last unvalidated input on this form. Existence and
            // scope are both the rule's job, so a foreign todo and a missing
            // id are validation errors rather than a FK violation.
            'task_id' => ['nullable', new AccessibleTodo],
            // Issue #873: the allowlist and the size cap existed only in
            // `updatedFiles()`, which runs on the upload hook. That error is a
            // per-request artefact — `saveTicket()` is a separate POST with a
            // fresh error bag — so it never guarded the write loop below, and
            // any holder of `create_ticket` (the lowest role) could store a
            // file of any type, up to Livewire's 12MB temporary-upload
            // ceiling. Validate in the method that writes, same shape as
            // `⚡inbox.blade.php:676-677` (`submitAction()`). The allowlist and
            // the 5120KB cap are the ones this component already documents in
            // `updatedFiles()` — deliberately NOT widened to docx/xlsx (out of
            // scope for #873). The global temporary-upload allowlist lives in
            // `config/livewire.php` (#1907) and includes `xlsx,xls,csv`; this
            // component rule stays as the narrower write-path guard.
            // Issue #1276: the file lands on the private `local` disk now, not
            // `public/storage`.
            'files' => 'nullable|array|max:5',
            'files.*' => 'file|mimes:jpg,jpeg,png,pdf,zip,rar|max:5120',
        ]);

        $ticketCode = 'TK-'.strtoupper(\Illuminate\Support\Str::random(8));

        // #1303: هر نوشتنِ دیتابیس داخل یک تراکنش است، وگرنه شکستِ وسط زنجیره
        // تیکت را می‌گذاشت و ارسال دوباره تیکت دوم می‌ساخت. فایل‌ها عمداً بیرون
        // از تراکنش نوشته می‌شوند (I/O روی قفل نباشد) و در `catch` پاک می‌شوند.
        $storedFiles = [];

        try {
            foreach ($this->files as $file) {
                $storedFiles[] = [
                    'path' => $file->store('attachments', 'local'),
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => $file->getSize(),
                ];
            }

            \Illuminate\Support\Facades\DB::transaction(function () use ($ticketCode, $storedFiles) {
                // #2344 (F10): the adapter's TicketTargetUnit validation ran
                // before this transaction. Lock the destination and re-apply
                // the shared predicate, mirroring #2307 on forward, so a
                // concurrent deactivation/capability toggle cannot commit in
                // the window and route the ticket (plus todo and fan-out) into
                // a unit that no longer receives tickets.
                $targetUnit = TicketTransitionService::lockTargetUnit((int) $this->unit_id);

                if ($targetUnit === null) {
                    throw ValidationException::withMessages(['unit_id' => TicketTargetUnit::MISSING_REFUSAL]);
                }

                if (! TicketTargetUnit::isEligible($targetUnit)) {
                    throw ValidationException::withMessages(['unit_id' => TicketTargetUnit::INELIGIBLE_REFUSAL]);
                }

                $ticket = Ticket::create([
                    'ticket_code' => $ticketCode,
                    'user_id' => auth()->id(),
                    'unit_id' => $this->unit_id,
                    'subject' => $this->subject,
                    'content' => $this->content,
                    'priority' => $this->priority,
                    'status' => 'created',
                    'current_assignee_id' => null,
                    'task_id' => $this->task_id,
                ]);

                // اگر وظیفه‌ای انتخاب نشده، وظیفه جدید ایجاد کن.
                // #847 (تصمیم محصول، گزینهٔ ج): وظیفه باید در اسکوپ سازنده باشد.
                // رفتار قبلی همیشه واحد مقصد را می‌نوشت، حتی وقتی آن واحد در
                // `accessibleUnitIds()` سازنده نبود — یعنی تیکت به todoای در
                // واحدی لینک می‌شد که خودِ آن todo هم بلافاصله از اسکوپ خواننده
                // خارج می‌شد و در read-side مخفی می‌شد.
                if (! $this->task_id) {
                    $destinationInScope = in_array(
                        $this->unit_id,
                        app(\App\Services\AccessService::class)->accessibleUnitIds(),
                        true
                    );

                    $todo = Todo::create([
                        'title' => $this->subject,
                        'start_at' => now(),
                        'end_at' => now()->addWeek(),
                        'is_completed' => false,
                        // #2113: no implicit unit fallback. The destination is
                        // eligibility-checked, not accessibility-checked
                        // (TicketTargetUnit), so an out-of-scope destination
                        // leaves the auto-created todo unit-less — creator-owned
                        // per #838 — instead of parking it in a session/HR unit
                        // the creator may not hold.
                        'unit_id' => $destinationInScope ? $this->unit_id : null,
                        'user_id' => auth()->id(),
                    ]);
                    $ticket->update(['task_id' => $todo->id]);
                }

                // ثبت فعالیت
                \App\Services\ActivityLogService::created(
                    $ticket,
                    "ایجاد تیکت {$ticketCode} به واحد ".$ticket->unit->name
                );

                // ارسال اعلان به کاربران واحد مقصد
                \App\Services\NotificationService::notifyUnit(
                    $this->unit_id,
                    'ticket_created',
                    'تیکت جدید دریافت شد',
                    "تیکت #{$ticketCode} با موضوع: {$this->subject}",
                    '/tickets/inbox'
                );

                $initialActivity = $ticket->activities()->create([
                    'user_id' => auth()->id(),
                    'action' => 'created',
                    'description' => 'تیکت ایجاد شد و به واحد '.$ticket->unit->name.' اختصاص یافت.',
                    'to_unit_id' => $this->unit_id,
                    'is_internal' => false,
                ]);

                foreach ($storedFiles as $stored) {
                    $ticket->attachments()->create([
                        'user_id' => auth()->id(),
                        'activity_id' => $initialActivity->id,
                        'file_path' => $stored['path'],
                        'file_name' => $stored['file_name'],
                        'file_size' => $stored['file_size'],
                    ]);
                }
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete(array_filter(array_column($storedFiles, 'path')));
            throw $e;
        }

        $this->success(
            title: 'تیکت با موفقیت ثبت شد',
            description: "کد پیگیری شما: {$ticketCode}",
            position: 'toast-top toast-left',
            icon: 'o-check-circle',
            timeout: 5000,
            redirectTo: null
        );

        $this->reset(['subject', 'content', 'priority', 'files', 'unit_id', 'search', 'task_id']);
        $this->showDropdown = false;
    }
};
?>

<div>
    <x-header title="ایجاد تیکت جدید" separator progress-indicator>
            <x-slot:actions>
                <x-help:button section="tickets" wireModel="showHelpModal" />
                <x-theme-selector />
            </x-slot:actions>
        </x-header>

        <x-help:modal wireModel="showHelpModal" section="tickets" />

    <x-card shadow>
        {{-- #957: role="alert" تا خطای اعتبارسنجی تیکت واقعاً اعلام شود، نه فقط دیده. --}}
        <x-errors role="alert" :only="['unit_id', 'subject', 'content', 'files', 'task_id', 'priority']" title="خطا در ثبت تیکت" />
        <x-form wire:submit="saveTicket" class="grid grid-cols-2 gap-4">
            <div class="relative">
                <x-input
                    label="واحد گیرنده"
                    placeholder="جستجوی واحد..."
                    wire:model.live.debounce.300ms="search"
                    icon="o-magnifying-glass" />

                @if($this->showDropdown && !empty($units))
                <div class="absolute z-50 w-full mt-1 bg-base-100 border border-base-300 rounded-lg shadow-xl max-h-52 overflow-auto">
                    @foreach($units as $unit)
                    <div
                        wire:click="selectUnit({{ $unit['id'] }}, @js($unit['name']))"
                        class="p-3 text-sm hover:bg-primary hover:text-white cursor-pointer transition-colors border-b border-base-200 last:border-0">
                        {{ $unit['name'] }}
                    </div>
                    @endforeach
                </div>
                @endif
            </div>

            <x-select
                label="سطح فوریت"
                icon="o-bolt"
                :options="[
                    ['id' => 'low', 'name' => Ticket::PRIORITY_LABELS['low']],
                    ['id' => 'normal', 'name' => Ticket::PRIORITY_LABELS['normal']],
                    ['id' => 'urgent', 'name' => Ticket::PRIORITY_LABELS['urgent']]
                ]"
                wire:model="priority" />

            <x-input
                label="موضوع تیکت"
                placeholder="خلاصه‌ای از درخواست شما..."
                wire:model="subject"
                icon="o-pencil-square" />

            <div class="col-span-2">
                <x-textarea
                    label="شرح درخواست"
                    wire:model="content"
                    placeholder="جزئیات مشکل خود را اینجا بنویسید..."
                    rows="4"
                    maxlength="20000" />
            </div>

            @if(count($todos) > 0)
            <div class="col-span-2">
                <x-select
                    label="وظیفه مرتبط (اختیاری)"
                    wire:model="task_id"
                    placeholder="انتخاب کنید..."
                    icon="o-calendar-days"
                    :options="array_map(fn($t) => ['id' => $t['id'], 'name' => $t['title'] . ' (' . jdate($t['start_at'])->format('Y/m/d') . ')'], $todos)"
                    :clearable="true"
                />
                <p class="text-xs text-base-content/50 mt-1">در صورت انتخاب، این تیکت به وظیفه مرتبط می‌شود.</p>
            </div>
            @endif

            <div class="col-span-2">
                <x-file
                    wire:model="files"
                    label="پیوست مستندات"
                    multiple
                    icon="o-cloud-arrow-up"
                    accept="image/*,application/pdf" />

                @if(count($this->files) > 0)
                <div class="mt-2 space-y-1">
                    @foreach($this->files as $index => $file)
                    <div class="flex items-center justify-between bg-base-200/50 p-2 rounded-lg">
                        <div class="flex items-center gap-2 overflow-hidden">
                            <x-icon name="o-paper-clip" class="w-4 h-4 text-gray-400" />
                            <span class="text-xs truncate">{{ $file->getClientOriginalName() }}</span>
                        </div>
                        <x-ui.icon-button name="حذف پیوست" icon="o-x-mark" wire:click="removeFile({{ $index }})" class="btn-ghost btn-xs text-error" />
                    </div>
                    @endforeach
                </div>
                @endif
            </div>

            <div class="col-span-2 flex justify-end gap-4">
                <x-button type="submit" label="ارسال نهایی" icon="o-paper-airplane" class="btn-primary" spinner />
                <x-button label="لغو" wire:click="resetForm" icon="o-x-mark" class="btn-ghost" />
            </div>
        </x-form>
    </x-card>
</div>
