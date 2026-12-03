<?php

namespace App\Jobs\Concerns;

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
}
