<?php

namespace App\Jobs;

use App\Imports\UnitsImport;
use App\Jobs\Concerns\RevalidatesImportActor;
use App\Models\User;
use App\Support\ImportStatus;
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
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use RevalidatesImportActor;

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

        Excel::import($import, Storage::path($this->path));

        // Delete only after a successful run; a failed import keeps the stored
        // sheet for inspection/diagnosis.
        Storage::delete($this->path);

        $results = $import->getImportResults();

        if ($this->userId !== null) {
            if ($this->statusToken !== null) {
                ImportStatus::publish($this->userId, $this->statusToken, $results);
            }

            // #1981: pass the dispatch token — a null token is a deliberate
            // no-op, so a stale job can never free a newer claim.
            ImportStatus::release($this->userId, $this->statusToken);
        }

        Log::info('ImportUnitsJob: completed', [
            'path' => $this->path,
            'created' => $results['created'],
            'updated' => $results['updated'],
            'skipped' => $results['skipped'],
            'errors' => count($results['errors'] ?? []),
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        // #1759: keep the stored sheet — it is the only artifact that shows
        // which rows were in this run, and `imports:prune-sheets` bounds how
        // long it lives.
        if ($this->userId !== null) {
            if ($this->statusToken !== null) {
                ImportStatus::publishFailure($this->userId, $this->statusToken, $exception->getMessage());
            }

            ImportStatus::release($this->userId, $this->statusToken);
        }

        Log::error('ImportUnitsJob failed', [
            'path' => $this->path,
            'user_id' => $this->userId,
            'error' => $exception->getMessage(),
        ]);
    }
}
