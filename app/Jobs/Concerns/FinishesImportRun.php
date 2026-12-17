<?php

namespace App\Jobs\Concerns;

use App\Exceptions\ImportStaleRecordException;
use App\Models\ImportRun;
use App\Support\ImportStatus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * #2078: the commit boundary of a queued import.
 *
 * `Excel::import()` wraps the whole sheet in one transaction
 * (`config/excel.php` → `transactions.handler = 'db'`), so once it returns
 * the rows are committed. Everything after that — deleting the stored sheet,
 * freeing the import claim, logging — is a side effect of a *successful*
 * import. A throw in one of those must not turn the run into a reported
 * failure: the browser would say «ایمپورت ناموفق بود» while the rows are
 * already visible.
 *
 * The result is therefore published before any post-commit side effect. A
 * side effect that fails is logged and, when it matters to the operator,
 * attached to the published success as a warning.
 */
trait FinishesImportRun
{
    /**
     * @param  array<string, mixed>  $results
     */
    private function finishImportRun(array $results): void
    {
        $warnings = [];

        // Publish first: after this point a failure is post-commit and must
        // never be reported as an import failure (`failed()` refuses to
        // overwrite a `done` result — see {@see ImportStatus::publishFailure()}).
        if ($this->userId !== null && $this->statusToken !== null) {
            ImportStatus::publish($this->userId, $this->statusToken, $results);

            // #2108: the durable run row is the fallback `failed()` reads if
            // the worker dies before the volatile publish reaches the browser.
            try {
                ImportRun::markPublished($this->statusToken);
            } catch (\Throwable $exception) {
                Log::warning(static::class.': import run publish stamp failed', [
                    'path' => $this->path,
                    'user_id' => $this->userId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        try {
            // Delete only after a successful run; a failed import keeps the
            // stored sheet for inspection/diagnosis.
            Storage::delete($this->path);
        } catch (\Throwable $exception) {
            $warnings[] = 'فایل موقت ایمپورت پاک نشد؛ برای جلوگیری از انباشت فایل، آن را دستی حذف کنید.';

            Log::warning(static::class.': post-commit sheet cleanup failed', [
                'path' => $this->path,
                'user_id' => $this->userId,
                'error' => $exception->getMessage(),
            ]);
        }

        if ($this->userId !== null) {
            try {
                // #1981: pass the dispatch token — a null token is a deliberate
                // no-op, so a stale job can never free a newer claim.
                ImportStatus::release($this->userId, $this->statusToken);
            } catch (\Throwable $exception) {
                $warnings[] = 'آزادسازی قفل ایمپورت ناموفق بود؛ ممکن است تا چند دقیقه ایمپورت جدید ممکن نباشد.';

                Log::warning(static::class.': post-commit claim release failed', [
                    'path' => $this->path,
                    'user_id' => $this->userId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($warnings !== [] && $this->userId !== null && $this->statusToken !== null) {
            try {
                ImportStatus::publishWarnings($this->userId, $this->statusToken, $warnings);
            } catch (\Throwable $exception) {
                Log::warning(static::class.': post-commit warning publish failed', [
                    'path' => $this->path,
                    'user_id' => $this->userId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        try {
            Log::info(static::class.': completed', [
                'path' => $this->path,
                'created' => (int) ($results['created'] ?? 0),
                'updated' => (int) ($results['updated'] ?? 0),
                'skipped' => (int) ($results['skipped'] ?? 0),
                'errors' => count($results['errors'] ?? []),
            ]);
        } catch (\Throwable) {
            // Logging is a side effect too: never let it flip a committed run.
        }
    }

    /**
     * #2311: refuse a confirm whose preview snapshot no longer matches.
     *
     * The exception was thrown before any write inside the sheet transaction,
     * so the run is cleanly rejected: publish the clear message, free the
     * slot and delete the stored sheet (the operator must re-upload/re-preview).
     */
    private function rejectImportRun(ImportStaleRecordException $exception): void
    {
        Storage::delete($this->path);

        if ($this->userId !== null) {
            if ($this->statusToken !== null) {
                ImportStatus::publishFailure($this->userId, $this->statusToken, $exception->getMessage());
            }

            ImportStatus::release($this->userId, $this->statusToken);
        }

        Log::warning(static::class.': import rejected — records changed since preview', [
            'path' => $this->path,
            'user_id' => $this->userId,
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * #2108: report a queue-level failure without lying about a committed run.
     *
     * A worker killed after the sheet commit (SIGKILL, OOM, host restart) never
     * reaches `finishImportRun()`. The queue retries the one-attempt job and
     * then calls `failed()`; the durable `import_runs` row is the only proof
     * the rows exist. When it does, republish its stored result instead of the
     * queue's "attempted too many times" failure.
     */
    private function failImportRun(\Throwable $exception, string $reuploadHint): void
    {
        if ($this->userId === null) {
            return;
        }

        if ($this->statusToken !== null) {
            $run = ImportRun::committedFor($this->statusToken);

            if ($run !== null) {
                // Keep an already-published result (it may carry post-commit
                // warnings) and only fill the gap when the worker died before
                // publishing.
                $current = ImportStatus::read($this->userId, $this->statusToken);

                if (($current['state'] ?? null) !== 'done') {
                    ImportStatus::publish($this->userId, $this->statusToken, $run->results());
                }

                ImportRun::markPublished($this->statusToken);
            } else {
                ImportStatus::publishFailure(
                    $this->userId,
                    $this->statusToken,
                    $exception->getMessage().' '.$reuploadHint,
                );
            }
        }

        // #1981: pass the dispatch token — a null token is a deliberate no-op,
        // so a stale job can never free a newer claim.
        ImportStatus::release($this->userId, $this->statusToken);
    }
}
