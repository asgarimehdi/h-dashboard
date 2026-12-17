<?php

namespace App\Jobs;

use App\Exceptions\ImportStaleRecordException;
use App\Imports\UnitsImport;
use App\Jobs\Concerns\FinishesImportRun;
use App\Jobs\Concerns\RevalidatesImportActor;
use App\Models\User;
use App\Support\RootUnitPrivilege;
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
 * Confirmed units imports (#2055) — the UnitsImport counterpart of
 * {@see ImportPersonsJob}.
 *
 * The confirmed write is queued for the same reason as the other two
 * wizards: a whole-tree sheet would otherwise mean thousands of commits
 * inside the Livewire request. Preview stays synchronous.
 *
 * #1639/#1972: the captured scope is a dispatch-time snapshot, never an
 * authorization decision. `handle()` re-validates the actor through the same
 * `import-units` Gate the route and the component use (organization +
 * ministry/admin) and intersects the captured scope with the actor's current
 * one before writing.
 */
#[Connection('redis-reports')]
class ImportUnitsJob implements ShouldQueue
{
    use Dispatchable, FinishesImportRun, InteractsWithQueue, Queueable, SerializesModels;
    use RevalidatesImportActor;

    /**
     * #2078 (owner decision): the failure toast must say whether re-uploading
     * the same sheet is safe. Units have no unique key on the compare key, so
     * a second run can duplicate a subtree if the first one did commit.
     */
    private const REUPLOAD_HINT = 'اگر خطا پیش از ثبت نهایی رخ داده باشد، آپلود دوباره امن است؛ اما اگر از ثبت واحدها مطمئن نیستید ابتدا وضعیت آن‌ها را بررسی کنید تا واحد تکراری ساخته نشود.';

    public int $timeout = 600;

    /**
     * One attempt: a failed run may have written an earlier chunk, and the
     * whole sheet is wrapped in one transaction (`excel.transactions.handler
     * = db`), so replaying it has no safe recovery.
     */
    public int $tries = 1;

    /**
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
            'import-units',
            $this->userId,
            $this->accessibleUnitIds,
            $this->path,
            $this->statusToken,
        );

        if ($scope === null) {
            return;
        }

        $actor = $this->userId === null ? null : User::find($this->userId);

        $import = new UnitsImport;
        $import->setAccessibleUnitIds($scope);
        $import->setSelectedActions($this->selectedActions);
        // The worker has no auth context: a root row needs the admin ROLE,
        // never the ministry level (#1864).
        $import->setCanCreateRoot(RootUnitPrivilege::allows($actor));
        $import->setRunContext(
            $this->statusToken,
            $this->userId,
            'units',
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
        // #1759: keep the stored sheet — it is the only artifact that shows
        // which rows were in this run, and `imports:prune-sheets` bounds how
        // long it lives.
        //
        // #2108: a committed run is republished from its durable row, so a
        // worker that died before publishing is not reported as a failure.
        $this->failImportRun($exception, self::REUPLOAD_HINT);

        Log::error('ImportUnitsJob failed', [
            'path' => $this->path,
            'user_id' => $this->userId,
            'error' => $exception->getMessage(),
        ]);
    }
}
