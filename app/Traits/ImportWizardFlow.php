<?php

namespace App\Traits;

use App\Imports\AbstractImportPipeline;
use App\Services\AccessService;
use App\Support\ImportPreviewStore;
use App\Support\ImportStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Facades\Excel;
use Mary\Traits\Toast;

/**
 * The shared upload → preview → confirm → poll flow of the Excel import
 * wizards (#2000).
 *
 * Each wizard is a thin adapter that supplies only its entity-specific pieces
 * through {@see wizardConfig()}, {@see makeImport()} and
 * {@see dispatchImportJob()}. Everything else — scope guards, the cached
 * preview contract, the sparse per-row action map, pagination, the confirm
 * claim and the progress poll — lives here once.
 */
trait ImportWizardFlow
{
    use PersianNormalizer;
    use Toast;
    use WithFileUploads;
    use WithPagination;

    /**
     * Issue #1168: the parsed preview is O(rows) and lives in
     * `ImportPreviewStore` behind this public token. Only the token ships in
     * the Livewire snapshot — never the rows. The token is the same handle the
     * queued confirm job (#1167) will receive next to the stored file path.
     *
     * #2290: the cache entry is bound to the creating user; possessing the
     * token never lets another user read, delete or confirm it.
     */
    public ?string $previewToken = null;

    /**
     * Sparse overrides only: `row_{n} => action`, where n is the Excel row
     * number (index + 2). Untouched rows keep the status-derived default.
     *
     * @var array<string, string>
     */
    public array $rowActions = [];

    private const PREVIEW_PER_PAGE = 50;

    public $file;

    public $importResults = null;

    public $showPreview = false;

    public $importConfirmed = false;

    public $selectedAction = 'update'; // 'update', 'create', 'skip'

    public $compareKey = 'n_code';

    /** @var array{total: int, new: int, updated: int, unchanged: int, errors: int} */
    public array $importStats = [
        'total' => 0,
        'new' => 0,
        'updated' => 0,
        'unchanged' => 0,
        'errors' => 0,
    ];

    public bool $showHelpModal = false;

    /**
     * #1194: the token that identifies the queued import to the browser. Set
     * when the job is dispatched, cleared once the result has been read.
     */
    public ?string $statusToken = null;

    /**
     * #1194: an import is already running for this user — a second click
     * would queue the same sheet twice and both jobs would compare against
     * the pre-import state.
     */
    public bool $importRunning = false;

    /**
     * #2063: when the queued import was dispatched, as a server timestamp.
     * The browser poll is bounded from this anchor instead of running until a
     * result appears — a lost job (worker down, evicted cache key) used to
     * poll forever.
     *
     * `#[Locked]`: the deadline must not be extendable by the client, or
     * `$wire.set('importStartedAt', …)` would restore the unbounded poll.
     */
    #[Locked]
    public ?int $importStartedAt = null;

    /**
     * #2063: the deadline passed with no published result. The poll stops and
     * the wizard offers an explicit "check again" instead of spinning.
     */
    public bool $importStatusUnknown = false;

    /**
     * #2063: whether the dispatch token still owns the user's import claim.
     * Only a diagnostic for the unknown-status message: "still running in the
     * queue" vs "nothing is running and no result arrived".
     */
    public bool $importClaimHeld = false;

    /**
     * #2063 (owner decision): a fixed 30 minutes from dispatch. Long enough
     * for a large sheet, and well inside the 3600s result TTL so a late
     * result is still readable when the user checks again.
     */
    private const IMPORT_STATUS_DEADLINE_SECONDS = 1800;

    protected $rules = [
        'file' => 'required|file|mimes:xlsx,xls,csv|max:10240', // max 10MB
    ];

    protected $messages = [
        'file.required' => 'لطفاً یک فایل اکسل انتخاب کنید.',
        'file.mimes' => 'فرمت فایل باید xlsx، xls یا csv باشد.',
        'file.max' => 'حجم فایل نباید بیشتر از ۱۰ مگابایت باشد.',
    ];

    /**
     * The entity-specific surface of a wizard.
     *
     * `permission` gates both the preview and the confirm; `columns` is the
     * ordered list of preview table columns after `#`/action and before
     * `changes`; `showCompareKey` decides whether the compare-key radios
     * render; `hintView`/`cellsView` are partials rendered verbatim. The help
     * button/modal stay literal in each adapter (the static help guards scan
     * Blade source) and are yielded into the shell.
     *
     * @return array{
     *   title: string,
     *   hintView: string,
     *   cellsView: string,
     *   showCompareKey: bool,
     *   compareKey: string,
     *   permission: string,
     *   importedEvent: string,
     *   refreshEvent: string,
     *   columns: list<array{key: string, label: string}>
     * }
     */
    abstract public function wizardConfig(): array;

    abstract protected function makeImport(): AbstractImportPipeline&Import;

    /**
     * @param  array<string, string>  $selectedActions
     * @param  array<int, int>  $accessibleUnitIds
     * @param  array<string, mixed>|null  $optimisticSnapshots
     */
    abstract protected function dispatchImportJob(
        string $path,
        array $selectedActions,
        array $accessibleUnitIds,
        ?int $userId,
        string $statusToken,
        ?array $optimisticSnapshots = null,
    ): void;

    public function boot(): void
    {
        // #2342: read-only preview/status accessors are server-side data too.
        // Authorize on every request (mount + every Livewire update) so a
        // permission revoked mid-session cannot paginate or poll a preview.
        $this->authorize($this->wizardConfig()['permission']);
    }

    public function mount(): void
    {
        $this->compareKey = $this->wizardConfig()['compareKey'];
        $this->resetForm();
    }

    public function resetForm(): void
    {
        ImportPreviewStore::forget($this->previewToken, (int) Auth::id());

        $this->reset(['file', 'importResults', 'previewToken', 'rowActions', 'showPreview', 'importConfirmed']);
        $this->importResults = null;
        $this->rowActions = [];
        $this->resetPage();
    }

    /**
     * #1678: a freshly uploaded file invalidates the preview of the previous
     * one (defence in depth behind the hash guard in `confirmImport()`).
     *
     * Do NOT call `resetForm()` here: it resets `file` too, and this hook runs
     * *after* Livewire has stored the new upload — that would destroy it.
     * `importRunning`/`statusToken`/`importStats` belong to #1194 and are left
     * untouched.
     */
    public function updatedFile(): void
    {
        if ($this->previewToken === null && ! $this->showPreview) {
            return; // first upload: there is no preview to invalidate
        }

        ImportPreviewStore::forget($this->previewToken, (int) Auth::id());
        $this->reset(['previewToken', 'importResults', 'rowActions', 'showPreview', 'importConfirmed']);
        $this->importResults = null;
        $this->rowActions = [];

        $this->info('فایل تغییر کرد و پیش‌نمایش قبلی باطل شد؛ لطفاً دوباره پیش‌نمایش بگیرید.', 'توجه');
    }

    public function importPreview(): void
    {
        // لایه‌ی دوم مجوز (ایشو #814 / الگوی #805): همان مجوزِ گیتِ مسیر باید
        // داخل کامپوننت هم اعمال شود.
        $this->authorize($this->wizardConfig()['permission']);
        $this->validate();

        // ایشو #839 (Plan 50): حساب بدون واحد، `accessibleUnitIds()` خالی
        // می‌گیرد — که خروجی معتبر است، نه «بدون محدودیت». ایمپورت برای چنین
        // حسابی معنا ندارد و صریح رد می‌شود (دفاع در عمق؛ کلاس‌های importer هم
        // جداگانه fail-closed هستند).
        if (! $this->hasImportScope()) {
            return;
        }

        try {
            $import = $this->makeImport();
            $import->setAccessibleUnitIds(app(AccessService::class)->accessibleUnitIds());

            $previewPath = $this->importablePath();

            try {
                Excel::import($import, $previewPath);
            } finally {
                @unlink($previewPath);
            }

            // #2311: capture the preview-time snapshot of every matched record.
            // Confirm compares against it under row locks before writing.
            $results = $import->getImportResults(includeOptimisticSnapshots: true);

            // #1678: bind the preview to the *bytes* of the uploaded file. The
            // hash lives in the server-side store, never in the snapshot; the
            // confirm step recomputes it from the request's file.
            $filePath = $this->file->getRealPath();
            $fileHash = is_string($filePath) ? hash_file('sha256', $filePath) : false;

            if (! is_string($fileHash)) {
                $this->error('خواندن فایل برای پیش‌نمایش ممکن نشد؛ لطفاً دوباره تلاش کنید.', 'خطا');

                return;
            }

            // Issue #1168: the whole parsed result (rows + counters + errors)
            // goes to the server-side store; only its token enters the
            // snapshot. `importResults` keeps the small counters so the rest
            // of the component can tell "a preview exists".
            ImportPreviewStore::forget($this->previewToken, (int) Auth::id());
            $token = (string) Str::uuid();
            ImportPreviewStore::put($token, $results, $fileHash, (int) Auth::id());

            $this->previewToken = $token;
            $this->rowActions = [];
            $this->importResults = [
                'created' => $results['created'] ?? 0,
                'updated' => $results['updated'] ?? 0,
                'skipped' => $results['skipped'] ?? 0,
            ];

            $this->showPreview = true;
            $this->resetPage();

            $this->success('پیش‌نمایش ایمپورت آماده شد. تغییرات را بررسی و تایید کنید.', 'موفقیت');
        } catch (\Exception $e) {
            $this->error('خطا در پردازش فایل: '.$e->getMessage(), 'خطا');
        }
    }

    public function confirmImport(): void
    {
        $this->authorize($this->wizardConfig()['permission']);

        if (! $this->importResults) {
            $this->error('داده‌ای برای ایمپورت وجود ندارد.', 'خطا');

            return;
        }

        // #1194: one import per user at a time. A double click queued the
        // same sheet twice, and both jobs compared against the pre-import
        // state, so the second one created rows the first had already
        // created. The claim is atomic, so exactly one click wins and the
        // other is told what happened.
        if ($this->importRunning) {
            $this->error('یک ایمپورت در حال انجام است. تا پایان آن، ایمپورت دیگری شروع نمی‌شود.', 'خطا');

            return;
        }

        // ایشو #839 (Plan 50): همان امتناعِ اسکوپ خالی در مسیر تایید — وگرنه
        // وضعیتِ پیش‌نمایشِ یک اسکوپِ قبلی به ایمپورتِ کامل سازمان تبدیل می‌شود.
        if (! $this->hasImportScope()) {
            return;
        }

        // Issue #1168: confirm reads the choices from the cached preview. An
        // expired/unknown token must produce a readable message, not a raw
        // exception from a half-hydrated component. #2290: a foreign user's
        // token is indistinguishable from an expired one.
        $preview = ImportPreviewStore::get($this->previewToken, (int) Auth::id());

        if ($preview === null) {
            $this->error('پیش‌نمایش ایمپورت منقضی شده است؛ لطفاً فایل را دوباره بارگذاری کنید.', 'خطا');
            $this->resetForm();

            return;
        }

        // #1678: the confirm must act on the very file that was previewed and
        // must still satisfy the upload rules. Hiding the input in Blade while
        // the preview is shown is not a server-side guard, and `validate()`
        // does not populate the error bag when it is caught — so we set it
        // explicitly. This guard sits outside the `try` below: a
        // ValidationException inside it would be swallowed by `catch
        // (\Exception)`.
        try {
            $this->validate();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());
            $this->error('فایل انتخاب‌شده معتبر نیست؛ لطفاً آن را دوباره بارگذاری کنید.', 'خطا');
            $this->resetForm();

            return;
        }

        if (! $this->fileMatchesPreview($preview)) {
            $this->error('فایل انتخاب‌شده با فایل پیش‌نمایش‌شده یکسان نیست؛ لطفاً دوباره پیش‌نمایش بگیرید.', 'خطا');
            $this->resetForm();

            return;
        }

        try {
            // #1167: the confirmed write is queued. Livewire's temp upload does
            // not survive the request, so persist it first and hand the stable
            // path to the job (the job deletes it after a successful run).
            // Same `.bin` trap as `importPreview()`: `store()` names the file
            // after the temp upload, so the queued job would read a `.bin`
            // path. Keep the validated extension so the job sees the format.
            $path = $this->file?->storeAs('imports', Str::random(40).'.'.$this->uploadExtension());

            if (! $path) {
                $this->error('ذخیره فایل ایمپورت ممکن نشد. لطفاً دوباره تلاش کنید.', 'خطا');

                return;
            }

            $accessibleUnitIds = app(AccessService::class)->accessibleUnitIds();
            $optimisticSnapshots = $preview['optimistic_snapshots'] ?? null;

            if (! is_array($optimisticSnapshots)) {
                $optimisticSnapshots = null;
            }

            // #1194: the token links this dispatch to the browser, so the
            // parent table is refreshed once the rows actually exist.
            $token = ImportStatus::token((int) Auth::id());

            // #1194: take the user's single import slot before queueing.
            // `Cache::add` is atomic, so a double click cannot queue the
            // sheet twice — the second click loses the claim and is told
            // that an import is already running.
            if (! ImportStatus::claim((int) Auth::id(), $token)) {
                $this->error('یک ایمپورت در حال انجام است. تا پایان آن، ایمپورت دیگری شروع نمی‌شود.', 'خطا');

                return;
            }

            $this->dispatchImportJob(
                path: $path,
                selectedActions: $this->getSelectedActions(),
                accessibleUnitIds: $accessibleUnitIds,
                userId: Auth::id(),
                statusToken: $token,
                optimisticSnapshots: $optimisticSnapshots,
            );

            $this->statusToken = $token;
            $this->importRunning = true;
            // #2063: anchor the bounded poll to the dispatch, server-side.
            $this->importStartedAt = now()->getTimestamp();
            $this->importStatusUnknown = false;
            $this->importClaimHeld = false;

            // The queue is asynchronous: report the state honestly instead of
            // claiming the rows were written before a worker has run.
            $this->success('ایمپورت در حال انجام است. نتیجه پس از تکمیل پردازش اعمال می‌شود.', 'موفقیت');

            $this->resetForm();
            // #1194: the `*-imported` event is NOT dispatched here. The worker
            // has not run yet, so the parent table would refresh before a
            // single row existed and the imported rows stayed invisible until
            // a manual reload. It is dispatched from `checkImportStatus()`,
            // once the job has published its result.
        } catch (\Exception $e) {
            // #1194: the job was never queued, so nothing will release the
            // claim — free the slot here.
            if (isset($token)) {
                ImportStatus::release((int) Auth::id(), $token);
            }

            $this->importStartedAt = null;

            $this->error('خطا در انجام ایمپورت: '.$e->getMessage(), 'خطا');
        }
    }

    /**
     * #1194: poll the queued import for its result.
     *
     * There is no websocket in this app, so the job publishes its outcome to
     * the cache and this method reads it. Once the result is there, the
     * parent component is notified — at that point the rows really exist.
     *
     * #2063: the poll is bounded. A job whose worker is down (or whose cache
     * entry was evicted) publishes nothing, and this method used to return
     * forever, so every open tab kept requesting updates indefinitely. After
     * {@see self::IMPORT_STATUS_DEADLINE_SECONDS} it stops and says so.
     */
    public function checkImportStatus(): void
    {
        if ($this->statusToken === null) {
            return;
        }

        $result = ImportStatus::read((int) Auth::id(), $this->statusToken);

        if ($result === null) {
            if ($this->importStatusDeadlinePassed()) {
                $this->markImportStatusUnknown($this->statusToken);
            }

            return;
        }

        ImportStatus::forget((int) Auth::id(), $this->statusToken);
        $this->statusToken = null;
        $this->importRunning = false;
        $this->importStartedAt = null;
        $this->importStatusUnknown = false;
        $this->importClaimHeld = false;

        if (($result['state'] ?? null) === 'failed') {
            $this->error('ایمپورت ناموفق بود: '.($result['error'] ?? 'خطای نامشخص'), 'خطا');

            return;
        }

        $this->importStats = [
            'total' => (int) ($result['created'] ?? 0) + (int) ($result['updated'] ?? 0) + (int) ($result['skipped'] ?? 0),
            'new' => (int) ($result['created'] ?? 0),
            'updated' => (int) ($result['updated'] ?? 0),
            'unchanged' => (int) ($result['skipped'] ?? 0),
            'errors' => (int) ($result['errors'] ?? 0),
        ];

        $this->success(sprintf(
            'ایمپورت تکمیل شد: %d ایجاد، %d به‌روزرسانی، %d رد شده / بدون تغییر، %d خطا.',
            $this->importStats['new'],
            $this->importStats['updated'],
            $this->importStats['unchanged'],
            $this->importStats['errors'],
        ), 'موفقیت');

        // #2078: the rows are committed, but a post-commit side effect may
        // have failed. Keep the success and add the warning instead of
        // pretending the whole import failed.
        $warnings = $result['warnings'] ?? [];

        if (is_array($warnings) && $warnings !== []) {
            $this->warning(implode(' | ', $warnings), 'ایمپورت انجام شد، با هشدار');
        }

        // #1194: per-row errors were surfaced nowhere — the browser only ever
        // saw the "in progress" toast. Show the first few of them.
        $errorMessages = $result['error_messages'] ?? [];

        if (is_array($errorMessages) && $errorMessages !== []) {
            $this->error(implode(' | ', array_slice($errorMessages, 0, 3)), 'خطاهای ایمپورت');
        }

        $this->dispatch($this->wizardConfig()['importedEvent']); // Notify parent component
    }

    /**
     * #2063: has the bounded poll window closed without a result?
     *
     * A missing anchor (a snapshot rendered before this change, or a state the
     * server never stamped) counts as closed: the alternative is the unbounded
     * poll this issue exists to remove.
     */
    private function importStatusDeadlinePassed(): bool
    {
        if ($this->importStartedAt === null) {
            return true;
        }

        return now()->getTimestamp() - $this->importStartedAt >= self::IMPORT_STATUS_DEADLINE_SECONDS;
    }

    /**
     * #2063 (owner decision): stop polling but keep the dispatch token — the
     * worker may still publish. The wizard shows the unknown-status state with
     * a "check again" action.
     */
    private function markImportStatusUnknown(string $token): void
    {
        $this->importRunning = false;
        $this->importStartedAt = null;
        $this->importStatusUnknown = true;
        // Diagnostic only: a held claim means the job may really still run; a
        // released/expired one means nothing is running and no result arrived.
        $this->importClaimHeld = ImportStatus::claimHeldBy((int) Auth::id(), $token);
    }

    /**
     * #2063: explicit retry from the unknown-status state. One request — the
     * poll itself stays stopped, so a second click is the user's decision, not
     * an automatic loop.
     */
    public function recheckImportStatus(): void
    {
        if ($this->statusToken === null) {
            $this->importStatusUnknown = false;
            $this->importClaimHeld = false;

            return;
        }

        $this->checkImportStatus();

        if ($this->statusToken !== null) {
            $this->info('نتیجهٔ ایمپورت هنوز منتشر نشده است؛ با پایان پردازش و بارگذاری دوبارهٔ صفحه نمایش داده می‌شود.', 'در انتظار');
        }
    }

    public function cancelImport(): void
    {
        $this->resetForm();
    }

    public function updatedCompareKey($value): void
    {
        if ($this->showPreview && $this->importResults) {
            $this->importPreview(); // Re-process with new compare key
        }
    }

    /**
     * ایشو #839 (Plan 50): آیا این حساب اصلاً واحدی برای ایمپورت دارد؟
     *
     * `[]` یک خروجی *معتبر* از `AccessService` است (حسابی بدون ردیف
     * `user_units` و بدون `person.u_id` که `ValidateUnitContext` هم عمداً
     * راهش می‌دهد) — نه «محدودیتی ندارد». پس اسکوپ خالی باید صریح رد شود، نه
     * اینکه ایمپورت کل سازمان را شروع کند.
     */
    private function hasImportScope(): bool
    {
        if (app(AccessService::class)->accessibleUnitIds() !== []) {
            return true;
        }

        $this->error('حساب شما به هیچ واحدی تخصیص نیافته است؛ ایمپورت ممکن نیست.', 'خطا');

        return false;
    }

    /**
     * #1678: the preview is bound to the *bytes* of the uploaded file, not to
     * any client-round-tripped handle. Any unknown state ⇒ false (fail-closed).
     *
     * @param  array<string, mixed>  $preview
     */
    private function fileMatchesPreview(array $preview): bool
    {
        $expected = $preview['file_hash'] ?? null;

        if (! is_string($expected) || $expected === '') {
            return false;
        }

        if (! $this->file instanceof UploadedFile) {
            return false;
        }

        $path = $this->file->getRealPath();

        if (! is_string($path) || ! is_file($path)) {
            return false;
        }

        $actual = hash_file('sha256', $path);

        return is_string($actual) && hash_equals($expected, $actual);
    }

    /**
     * Livewire 4.4.9+ stores temporary uploads as `<hash>.bin` (#10889), so
     * `getRealPath()` no longer carries the uploaded extension and the
     * spreadsheet reader falls back to CSV: a corrupt `.xlsx` then parses as
     * an empty CSV instead of throwing. Copy the upload to a temp path named
     * with the validated original extension so the reader sees the real
     * format again.
     */
    private function importablePath(): string
    {
        $realPath = $this->file->getRealPath();

        if (! is_string($realPath)) {
            throw new \RuntimeException('خواندن فایل برای پیش‌نمایش ممکن نشد.');
        }

        $path = sys_get_temp_dir().'/h-dashboard-import-'.Str::random(16).'.'.$this->uploadExtension();

        if (! @copy($realPath, $path)) {
            throw new \RuntimeException('خواندن فایل برای پیش‌نمایش ممکن نشد.');
        }

        return $path;
    }

    /**
     * The upload's extension, from the validated original name (Livewire
     * keeps it on `getClientOriginalExtension()` even though the stored temp
     * file is `.bin`); falls back to the content-guessed extension. Only the
     * `mimes:xlsx,xls,csv` allow-list can come out of here.
     */
    private function uploadExtension(): string
    {
        $extension = strtolower($this->file->getClientOriginalExtension() ?: $this->file->guessExtension() ?: 'csv');

        return in_array($extension, ['xlsx', 'xls', 'csv'], true) ? $extension : 'csv';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function tableHeaders(): array
    {
        return [
            ['key' => '_display_number', 'label' => '#', 'class' => 'w-10'],
            ['key' => 'action', 'label' => 'عملیات'],
            ...$this->wizardConfig()['columns'],
            ['key' => 'changes', 'label' => 'تغییرات'],
        ];
    }

    /**
     * @return array<string, callable(array<string, mixed>): bool>
     */
    public function rowDecorations(): array
    {
        return [
            'bg-success/10' => fn (array $row): bool => ($row['status'] ?? null) === 'create',
            'bg-warning/10' => fn (array $row): bool => ($row['status'] ?? null) === 'update',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function previewRows(): array
    {
        return ImportPreviewStore::rows($this->previewToken, (int) Auth::id());
    }

    /**
     * The current window of the cached preview (50 rows), with the absolute
     * Excel row number attached for the per-row control.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    #[Computed]
    public function previewPage(): LengthAwarePaginator
    {
        $rows = $this->previewRows();
        $perPage = self::PREVIEW_PER_PAGE;
        $lastPage = max(1, (int) ceil(count($rows) / $perPage));
        $page = min(max(1, (int) $this->getPage()), $lastPage);
        $offset = ($page - 1) * $perPage;

        $items = [];

        // Preserve the original indexes: `row_{index+2}` is the key contract
        // the importer's `applySelectedAction()` already expects.
        foreach (array_slice($rows, $offset, $perPage, true) as $index => $row) {
            $row['_row_number'] = $index + 2;
            $row['_display_number'] = $index + 1;
            $items[] = $row;
        }

        return new LengthAwarePaginator($items, count($rows), $perPage, $page);
    }

    /**
     * @return array{total: int, new: int, updated: int, unchanged: int, errors: int}
     */
    #[Computed]
    public function previewStats(): array
    {
        $stats = ['total' => 0, 'new' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0];

        foreach ($this->previewRows() as $row) {
            $stats['total']++;

            switch ($row['status'] ?? null) {
                case 'create':
                    $stats['new']++;
                    break;
                case 'update':
                    $stats['updated']++;
                    break;
                case 'unchanged':
                    $stats['unchanged']++;
                    break;
            }
        }

        $stats['errors'] = count($this->previewErrors());

        return $stats;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function previewErrors(): array
    {
        $results = ImportPreviewStore::get($this->previewToken, (int) Auth::id());
        $errors = $results['errors'] ?? [];

        return is_array($errors) ? $errors : [];
    }

    /**
     * The action a row will be imported with: the sparse override if the user
     * touched it, otherwise the same status-derived default as before #1168.
     *
     * @param  array<string, mixed>  $row
     */
    public function rowActionFor(array $row): string
    {
        $key = 'row_'.($row['_row_number'] ?? 0);

        return $this->rowActions[$key] ?? $this->defaultActionFor($row);
    }

    /**
     * Persist one row's decision server-side (sparse map, no snapshot rows).
     */
    public function setRowAction(int $rowNumber, string $action): void
    {
        if (! in_array($action, ['create', 'update', 'skip'], true)) {
            return;
        }

        $row = $this->previewRows()[$rowNumber - 2] ?? null;

        if (! is_array($row) || ! $this->rowCarriesActionKey($row)) {
            return;
        }

        $this->rowActions['row_'.$rowNumber] = $action;
    }

    /**
     * Page-level bulk buttons: only the rows of the current window change.
     */
    public function applyBulkAction(string $action): void
    {
        if (! in_array($action, ['create', 'update', 'skip'], true)) {
            return;
        }

        foreach ($this->previewPage()->items() as $row) {
            if (! $this->rowCarriesActionKey($row)) {
                continue;
            }

            $this->rowActions['row_'.$row['_row_number']] = $action;
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function defaultActionFor(array $row): string
    {
        // Use row status as default action: create->create, update->update,
        // unchanged/skip/error->skip.
        return match ($row['status'] ?? 'create') {
            'create' => 'create',
            'update' => 'update',
            default => 'skip',
        };
    }

    /**
     * A row is actionable only when it carries an identity key. The superset
     * covers both entities: hardware rows carry `id`/`pc_name`, person rows
     * carry `n_code`.
     *
     * @param  array<string, mixed>  $row
     */
    private function rowCarriesActionKey(array $row): bool
    {
        // #2055: units identify by `full_path` (names are not unique), so a
        // units row is actionable exactly when the importer emitted a path.
        return isset($row['id']) || isset($row['pc_name']) || isset($row['n_code']) || isset($row['full_path']);
    }

    /**
     * @return array<string, string>
     */
    private function getSelectedActions(): array
    {
        $actions = [];

        foreach ($this->previewRows() as $index => $row) {
            if (! $this->rowCarriesActionKey($row)) {
                continue;
            }

            // Match the format used in applySelectedAction: row_{rowNumber}
            // rowNumber = index + 2 (header row + 1-indexed).
            $actions['row_'.($index + 2)] = $this->rowActions['row_'.($index + 2)] ?? $this->defaultActionFor($row);
        }

        return $actions;
    }
}
