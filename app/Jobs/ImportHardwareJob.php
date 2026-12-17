<?php

namespace App\Jobs;

use App\Exceptions\ImportStaleRecordException;
use App\Imports\HardwareImport;
use App\Jobs\Concerns\FinishesImportRun;
use App\Jobs\Concerns\RevalidatesImportActor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\Connection;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Confirmed hardware imports (#1167).
 *
 * The write path used to run inside the Livewire request: a 5,000-row sheet
 * meant ~5,000 commits, ~5,000 audit inserts and ~20,000 cache increments while
 * the user waited. Preview stays synchronous (it only parses and diffs); the
 * confirmed write is queued.
 *
 * The job carries everything it needs: the stored upload path (the Livewire
 * temp file is gone by the time a worker picks this up), the compare key, the
 * per-row actions, the scope captured at dispatch time (a worker has no
 * session, so `accessibleUnitIds()` would resolve to `[]`) and the actor
 * context for the audit trail.
 *
 * #1639: the captured scope is a dispatch-time snapshot, never an
 * authorization decision. `handle()` re-validates the actor's permission and
 * intersects the captured scope with their current one before writing (see
 * {@see RevalidatesImportActor}).
 */
#[Connection('redis-reports')]
class ImportHardwareJob implements ShouldQueue
{
    use Dispatchable, FinishesImportRun, InteractsWithQueue, Queueable, SerializesModels;
    use RevalidatesImportActor;

    /**
     * #2078 (owner decision): the failure toast must say whether re-uploading
     * the same sheet is safe. `hardwares` has no unique key on the compare
     * key, so a second run can duplicate rows if the first one did commit.
     */
    private const REUPLOAD_HINT = 'اگر خطا پیش از ثبت نهایی رخ داده باشد، آپلود دوباره امن است؛ اما چون سخت‌افزار کلید یکتا ندارد، اگر از ثبت ردیف‌ها مطمئن نیستید ابتدا وضعیت آن‌ها را بررسی کنید تا ردیف تکراری ساخته نشود.';

    /**
     * A large sheet is CPU + DB bound. The default 60s worker timeout is not
     * enough for tens of thousands of rows.
     */
    public int $timeout = 600;

    /**
     * Exactly one attempt. The whole sheet runs in a single transaction
     * (`config/excel.php` → `transactions.handler = 'db'`), so a failed run
     * rolls back entirely instead of leaving an earlier chunk behind. A retry
     * is still refused: there is no resume contract, and a second run would
     * duplicate the rows that had no pre-existing match (`hardwares` has no
     * unique constraint on the compare key).
     */
    public int $tries = 1;

    /**
     * #1194: one import per user at a time. A double click queued the same
     * sheet twice, and both jobs compared against the pre-import state — so
     * the second one created rows the first had already created. The
     * dispatcher takes an atomic claim (see {@see ImportStatus::claim()})
     * before queueing, so the second click is rejected with a message
     * instead of silently duplicating rows.
     *
     * @param  array<string, string>  $selectedActions  `row_{n}` => create|update|skip
     * @param  array<int, int>  $accessibleUnitIds  Scope captured from the dispatcher;
     *                                              re-validated and intersected in `handle()`.
     * @param  string|null  $statusToken  Identifies this dispatch to the browser
     *                                    (see {@see ImportStatus}).
     * @param  array<string, mixed>|null  $optimisticSnapshots  #2311 preview-time
     *                                                          record snapshot.
     */
    public function __construct(
        public string $path,
        public string $compareKey,
        public array $selectedActions,
        public array $accessibleUnitIds,
        public ?int $userId = null,
        public ?string $source = 'import',
        public ?string $ip = null,
        public ?string $userAgent = null,
        public ?string $statusToken = null,
        public ?array $optimisticSnapshots = null,
    ) {}

    public function handle(): void
    {
        $scope = $this->authorizedImportScope(
            'manage_hardware',
            $this->userId,
            $this->accessibleUnitIds,
            $this->path,
            $this->statusToken,
        );

        if ($scope === null) {
            return;
        }

        $import = new HardwareImport;
        $import->setCompareKey($this->compareKey);
        $import->setAccessibleUnitIds($scope);
        $import->setSelectedActions($this->selectedActions);
        $import->setAuditContext($this->userId, $this->source ?? 'import', $this->ip, $this->userAgent);
        $import->setRunContext(
            $this->statusToken,
            $this->userId,
            'hardware',
            $this->path,
            $this->optimisticSnapshots,
        );

        try {
            Excel::import($import, Storage::path($this->path));
        } catch (ImportStaleRecordException $exception) {
            // #2311: records changed between preview and confirm. Nothing was
            // written (the sheet transaction rolled back before any write);
            // publish the rejection and free the import slot.
            $this->rejectImportRun($exception);

            return;
        }

        // #2078: the rows are committed once `Excel::import()` returns. The
        // shared helper publishes that result before any post-commit side
        // effect, so a failed cleanup cannot be reported as a failed import.
        $this->finishImportRun($import->getImportResults());
    }

    public function failed(\Throwable $exception): void
    {
        // #1759: keep the stored sheet. It is the only artifact that shows
        // which rows were in this run; the success path has always promised to
        // keep it for diagnosis, and `imports:prune-sheets` bounds how long it
        // lives. The pre-#1759 delete was a review-note add-on, not a decision:
        // nothing ever retried a sheet.
        //
        // #2108: a committed run is republished from its durable row, so a
        // worker that died before publishing is not reported as a failure.
        $this->failImportRun($exception, self::REUPLOAD_HINT);

        Log::error('ImportHardwareJob failed', [
            'path' => $this->path,
            'user_id' => $this->userId,
            'error' => $exception->getMessage(),
        ]);
    }
}
