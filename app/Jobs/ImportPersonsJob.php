<?php

namespace App\Jobs;

use App\Imports\PersonImport;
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
 * Confirmed personnel imports (#1167) — the PersonImport counterpart of
 * {@see ImportHardwareJob}, without the audit half (persons have no audit
 * observer).
 *
 * #1639: like ImportHardwareJob, the captured scope is a dispatch-time
 * snapshot, not an authorization decision — `handle()` re-validates the
 * actor's permission and scope before writing.
 */
#[Connection('redis-reports')]
class ImportPersonsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use RevalidatesImportActor;

    public int $timeout = 600;

    /**
     * One attempt, for the same reason as ImportHardwareJob: the whole sheet
     * is one transaction (`config/excel.php`), so a failed run rolls back
     * entirely. There is still no resume contract.
     */
    public int $tries = 1;

    /**
     * #1194: one import per user at a time — a double click would otherwise
     * queue the same sheet twice, and both jobs would compare against the
     * pre-import state. The dispatcher takes an atomic claim (see
     * {@see ImportStatus::claim()}) before queueing, so the second click is
     * rejected with a message instead of silently duplicating rows.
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
            'manage_personnel',
            $this->userId,
            $this->accessibleUnitIds,
            $this->path,
            $this->statusToken,
        );

        if ($scope === null) {
            return;
        }

        $import = new PersonImport;
        $import->setAccessibleUnitIds($scope);
        $import->setSelectedActions($this->selectedActions);

        Excel::import($import, Storage::path($this->path));

        // Delete only after a successful run; a failed import keeps the stored
        // sheet for inspection/diagnosis.
        Storage::delete($this->path);

        $results = $import->getImportResults();

        // #1194: publish the outcome so the browser learns the rows exist.
        if ($this->userId !== null) {
            if ($this->statusToken !== null) {
                ImportStatus::publish($this->userId, $this->statusToken, $results);
            }

            // #1981: pass the dispatch token — a null token is a deliberate
            // no-op, so a stale job can never free a newer claim.
            ImportStatus::release($this->userId, $this->statusToken);
        }

        Log::info('ImportPersonsJob: completed', [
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
        // it failed.
        if ($this->userId !== null) {
            if ($this->statusToken !== null) {
                ImportStatus::publishFailure($this->userId, $this->statusToken, $exception->getMessage());
            }

            // #1981: pass the dispatch token — a null token is a deliberate
            // no-op, so a stale job can never free a newer claim.
            ImportStatus::release($this->userId, $this->statusToken);
        }

        Log::error('ImportPersonsJob failed', [
            'path' => $this->path,
            'user_id' => $this->userId,
            'error' => $exception->getMessage(),
        ]);
    }
}
