<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Services\NotificationService;
use App\Support\Backup\BackupArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Issue #2056: backup creation was manual-only while the prune sweep was
 * already scheduled — the hospital's only data copy depended on an admin
 * remembering to click. This command is the thin scheduled wrapper around
 * `BackupService::exportAll()`, writing into the dedicated scheduled
 * directory so the 05:00 leftover sweep cannot eat its archives.
 *
 * Every attempt is recorded in `backup_runs`; two consecutive failures notify
 * the admins once per streak. A failed scheduled backup must never be silent.
 */
class CreateBackup extends Command
{
    /**
     * The schedule's `withoutOverlapping()` lock is only read on the
     * `Schedule::run()` path, so a manual `php artisan backup:create` would
     * otherwise race a scheduled one and start two full exports at once
     * (#1305 / ArchiveOldRecords precedent). Deliberately longer than the
     * schedule's `withoutOverlapping(120)`.
     */
    public const LOCK_KEY = 'command:backup:create';

    public const LOCK_TTL_SECONDS = 6 * 60 * 60;

    protected $signature = 'backup:create
                            {--dry-run : فقط گزارش می‌دهد، آرشیوی نوشته نمی‌شود}';

    protected $description = 'Create a full backup archive in the scheduled backup directory';

    public function handle(BackupService $backups): int
    {
        $directory = $backups->scheduledBackupPath();

        if ((bool) $this->option('dry-run')) {
            $this->info(sprintf(
                'Dry run: a full backup would be written to %s and the newest %d archives would be kept.',
                $directory,
                BackupService::SCHEDULED_RETENTION,
            ));

            return self::SUCCESS;
        }

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);

        // A scheduled run's output goes to /dev/null, so log the skip too.
        if (! $lock->get()) {
            $this->warn('Another backup:create run is in progress — skipping.');
            Log::warning('backup:create skipped: another run holds '.self::LOCK_KEY);

            return self::SUCCESS;
        }

        try {
            // Only the export itself can turn this run into a failure. Once
            // the archive is on disk, a fault in the bookkeeping (the
            // success-row insert, the retention prune) must never reclassify
            // a good backup as failed and advance the failure streak.
            try {
                $archive = $backups->exportAll($directory);
            } catch (Throwable $exception) {
                $this->recordFailure($exception);
                $this->error('بک‌آپ ساخته نشد: '.$exception->getMessage());

                return self::FAILURE;
            }

            $this->recordSuccess($archive);

            try {
                $removed = $backups->pruneScheduledArchives(BackupService::SCHEDULED_RETENTION);
            } catch (Throwable $pruneError) {
                Log::error('backup:create: prune failed: '.$pruneError->getMessage());
                $removed = [];
            }

            $this->info(sprintf(
                'آرشیو «%s» ساخته شد؛ %d فایل قدیمی حذف شد.',
                $archive->filename,
                count($removed),
            ));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    /**
     * Record the attempt for a written archive, isolated like
     * `recordFailure()`.
     *
     * The archive exists, so losing the bookkeeping row must not turn the run
     * into a failure: log it loudly and let the command report success. A
     * backup whose export skipped attachment payloads is recorded as a
     * WARNING with the count in `message` (issue #2332), never as green.
     */
    private function recordSuccess(BackupArchive $archive): void
    {
        try {
            $skipped = $archive->skippedAttachments;

            BackupRun::create([
                'status' => $skipped > 0 ? BackupRun::STATUS_WARNING : BackupRun::STATUS_SUCCESS,
                'archive' => $archive->filename,
                'message' => $skipped > 0
                    ? sprintf('%d فایل پیوست گمشده یا نامعتبر در بک‌آپ رد شد؛ آرشیو ناقص است.', $skipped)
                    : null,
            ]);
        } catch (Throwable $recordError) {
            // #2110: the log line alone is invisible for a scheduled run, so
            // also hand the exception to the handler — a no-op without a
            // Sentry DSN, an alert with one. The page's disk-vs-row banner is
            // the primary signal; this is the complement.
            Log::error('backup:create: could not record the successful run: '.$recordError->getMessage());
            report($recordError);
        }
    }

    /**
     * Record the failed attempt, log it loudly, and announce a streak.
     *
     * The status write and the notification are guarded separately: if the
     * database is the thing that broke, losing the notification must not hide
     * the log line, and a notification failure must not turn a recorded
     * failure into an unrecorded one.
     */
    private function recordFailure(Throwable $exception): void
    {
        $message = mb_substr($exception->getMessage(), 0, 2000);

        try {
            BackupRun::create([
                'status' => BackupRun::STATUS_FAILURE,
                'message' => $message,
            ]);
        } catch (Throwable $recordError) {
            Log::error('backup:create: could not record the failed run: '.$recordError->getMessage());
        }

        Log::error('backup:create failed: '.$message);

        $this->notifyAdmins($message);
    }

    /**
     * One notification per failure streak, at the second consecutive failure.
     *
     * The dedupe key carries the streak's first failure id, so retries inside
     * the same streak dedupe, while a new streak after a success notifies
     * again. The bell cache is bumped by `NotificationService` itself.
     */
    private function notifyAdmins(string $message): void
    {
        try {
            $failures = BackupRun::consecutiveFailureCount();

            if ($failures < 2) {
                return;
            }

            $dedupeKey = 'backup:scheduled:failures:'.(BackupRun::failureStreakStartId() ?? 'unknown');

            $body = sprintf(
                '%d اجرای پیاپی بک‌آپ خودکار ناموفق بود. آخرین خطا: %s',
                $failures,
                $message,
            );

            $adminIds = User::query()
                ->whereHas('roles', static fn ($query) => $query->where('name', 'admin'))
                ->pluck('id');

            foreach ($adminIds as $userId) {
                NotificationService::send(
                    (int) $userId,
                    'backup',
                    'بک‌آپ خودکار شکست خورد',
                    $body,
                    'o-exclamation-triangle',
                    'text-error',
                    route('backup'),
                    ['consecutive_failures' => $failures],
                    $dedupeKey,
                );
            }
        } catch (Throwable $notificationError) {
            Log::error('backup:create: could not notify the admins: '.$notificationError->getMessage());
        }
    }
}
