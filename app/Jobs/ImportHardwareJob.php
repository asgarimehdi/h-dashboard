<?php

namespace App\Jobs;

use App\Imports\HardwareImport;
use App\Jobs\Concerns\RevalidatesImportActor;
use App\Support\ImportStatus;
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
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use RevalidatesImportActor;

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

        Excel::import($import, Storage::path($this->path));

        // Delete only after a successful run; a failed import keeps the stored
        // sheet for inspection/diagnosis.
        Storage::delete($this->path);

        $results = $import->getImportResults();

        // #1194: publish the outcome so the browser learns the rows exist.
        // The dispatching request is gone by now, so this is the only way the
        // parent table can be refreshed at the right moment.
        if ($this->userId !== null) {
            if ($this->statusToken !== null) {
                ImportStatus::publish($this->userId, $this->statusToken, $results);
            }

            // #1981: pass the dispatch token — a null token is a deliberate
            // no-op, so a stale job can never free a newer claim.
            ImportStatus::release($this->userId, $this->statusToken);
        }

        Log::info('ImportHardwareJob: completed', [
            'path' => $this->path,
            'created' => $results['created'],
            'updated' => $results['updated'],
            'skipped' => $results['skipped'],
            'errors' => count($results['errors'] ?? []),
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        // #1759: keep the stored sheet. It is the only artifact that shows
        // which rows were in this run; the success path has always promised to
        // keep it for diagnosis, and `imports:prune-sheets` bounds how long it
        // lives. The pre-#1759 delete was a review-note add-on, not a decision:
        // nothing ever retried a sheet.
        //
        // The browser was told the import is running, so it has to learn that
        // it failed — otherwise the table silently keeps the old rows.
        if ($this->userId !== null) {
            if ($this->statusToken !== null) {
                ImportStatus::publishFailure($this->userId, $this->statusToken, $exception->getMessage());
            }

            // #1981: pass the dispatch token — a null token is a deliberate
            // no-op, so a stale job can never free a newer claim.
            ImportStatus::release($this->userId, $this->statusToken);
        }

        Log::error('ImportHardwareJob failed', [
            'path' => $this->path,
            'user_id' => $this->userId,
            'error' => $exception->getMessage(),
        ]);
    }
}
