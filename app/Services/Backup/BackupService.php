<?php

namespace App\Services\Backup;

use App\Support\Backup\ApplicationVersion;
use App\Support\Backup\ArchiveAttachments;
use App\Support\Backup\BackupArchive;
use App\Support\Backup\TableRegistry;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Writes the in-app backups of issue #1375.
 *
 * A backup is a `.zip` holding one JSON document per table. The JSON is the
 * plain row array — every column, including `id` and `deleted_at`, because a
 * backup that quietly drops the soft-deleted rows is not a backup. Attachment
 * files referenced by the rows live under the reserved `files/` namespace
 * (issue #2270), so the archive is self-contained.
 *
 * The whole read happens inside ONE transaction at REPEATABLE READ
 * (expert correction C8): a full backup that read the tables one by one
 * could catch a child row whose parent was written after the parent table was
 * read, and the resulting file would fail its own validation on the way
 * back in.
 *
 * The rows are STREAMED, not collected (issue #1436): each table is written
 * to a staged `.json.part` file one 500-row page at a time and only zipped
 * afterwards, so the memory a backup needs no longer grows with the size of
 * the biggest table. Every staged file is removed when the export ends —
 * successfully or not — and the archive itself is built as `.part` and only
 * renamed into place once `ZipArchive::close()` succeeded, so neither a
 * staged file nor a half-written archive is ever left behind.
 *
 * After a local archive is complete, it is copied to the configured off-host
 * filesystem disk (issue #2270) when `backup.offhost.disk` is set. The copy
 * is automatic and a failure is surfaced as an export failure instead of
 * being silently ignored.
 */
class BackupService
{
    /**
     * The manifest schema version (owner decision Q3-(a)).
     */
    private const MANIFEST_VERSION = 1;

    /**
     * The rows read per page, matching `BackupImportValidator::CHUNK_SIZE`.
     */
    private const CHUNK_SIZE = 500;

    /**
     * How many scheduled archives the daily `backup:create` keeps (issue #2056,
     * owner decision 2). This is a retention policy, deliberately separate from
     * `backup:prune-archives`' `--days=1`, which clears download leftovers.
     */
    public const SCHEDULED_RETENTION = 14;

    public function __construct(private readonly TableRegistry $registry) {}

    /**
     * Back up one table.
     *
     * `$bestEffortOffHost` lets the manual download path keep serving the
     * completed local archive when the optional off-host copy fails; the
     * scheduled path keeps failing loudly instead.
     *
     * @throws InvalidArgumentException when the table is not part of the registry.
     */
    public function exportTable(string $table, bool $bestEffortOffHost = false): BackupArchive
    {
        if (! $this->registry->isRegistered($table)) {
            throw new InvalidArgumentException("جدول «{$table}» در رجیستری بک‌آپ نیست.");
        }

        $filename = $this->archiveFilename('backup-'.$table);
        $directory = $this->backupDirectory();
        $temp = $directory.'/'.$filename.'.'.$table.'.json.part';
        $rows = 0;
        $attachments = [];
        /** @var list<array{id: int|string|null, path: string, reason: string}> $skippedAttachments */
        $skippedAttachments = [];

        try {
            $this->inSnapshot(function () use ($table, $temp, &$rows, &$attachments, &$skippedAttachments): void {
                $rows = $this->streamTable($table, $temp);

                if ($table === 'attachments') {
                    $attachments = $this->attachmentFiles($skippedAttachments);
                }
            });

            $manifestTables = [['table' => $table, 'rows' => $rows]];

            $this->reportSkippedAttachments($skippedAttachments, $filename);

            // A one-table archive stays a PER-TABLE archive: it carries no
            // manifest, so the reader does not mistake it for a full backup.
            $path = $this->writeArchive($directory, $filename, [$table.'.json' => $temp], null, $attachments);
            $this->copyToOffHostOrReport($path, $filename, $bestEffortOffHost);

            return new BackupArchive($path, $filename, $manifestTables, count($skippedAttachments));
        } finally {
            $this->removeTempFiles([$temp]);
        }
    }

    /**
     * Back up every registered table into one archive.
     *
     * `$directory` lets the scheduled path write into its own directory
     * (issue #2056) while the manual download path keeps `backupPath()` — the
     * staged files and the finished archive live together, so neither path can
     * see the other's leftovers.
     *
     * `$bestEffortOffHost` is passed by the manual download path only: a
     * temporary off-host outage must not block the admin from downloading the
     * completed local archive.
     */
    public function exportAll(?string $directory = null, bool $bestEffortOffHost = false): BackupArchive
    {
        $tables = $this->registry->tables();
        $filename = $this->archiveFilename('backup-full');
        $directory = $this->ensureDirectory($directory ?? $this->backupPath());

        /** @var array<string, string> $files entry name => staged file */
        $files = [];
        /** @var list<array{table: string, rows: int}> $manifestTables */
        $manifestTables = [];
        /** @var array<string, string> $attachments entry name => source file */
        $attachments = [];
        /** @var list<array{id: int|string|null, path: string, reason: string}> $skippedAttachments */
        $skippedAttachments = [];

        try {
            $this->inSnapshot(function () use ($tables, $directory, $filename, &$files, &$manifestTables, &$attachments, &$skippedAttachments): void {
                foreach ($tables as $table) {
                    $temp = $directory.'/'.$filename.'.'.$table.'.json.part';
                    $files[$table.'.json'] = $temp;
                    $manifestTables[] = ['table' => $table, 'rows' => $this->streamTable($table, $temp)];
                }

                // Inside the same snapshot as the `attachments` rows: the
                // file set belongs to the rows the archive carries.
                if (in_array('attachments', $tables, true)) {
                    $attachments = $this->attachmentFiles($skippedAttachments);
                }
            });

            $this->reportSkippedAttachments($skippedAttachments, $filename);
            $path = $this->writeArchive(
                $directory,
                $filename,
                $files,
                $this->manifest($manifestTables, count($skippedAttachments)),
                $attachments,
            );
            $this->copyToOffHostOrReport($path, $filename, $bestEffortOffHost);

            return new BackupArchive($path, $filename, $manifestTables, count($skippedAttachments));
        } finally {
            $this->removeTempFiles(array_values($files));
        }
    }

    /**
     * Run the read inside ONE consistent snapshot.
     *
     * The isolation level can only be set as the FIRST statement of a
     * transaction, so it is set here — not inside the callback — and only
     * when the caller did not open a transaction of its own.
     *
     * @param  callable(): void  $export
     */
    private function inSnapshot(callable $export): void
    {
        $isolated = DB::connection()->transactionLevel() === 0;

        DB::transaction(function () use ($export, $isolated): void {
            if ($isolated) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }

            $export();
        });
    }

    /**
     * Write one table to a staged JSON file, one row at a time.
     *
     * Rows are ordered by the table's primary key — a single `id` for most
     * tables, a composite tuple for the Spatie pivots (issue #2270) — and
     * read in keyset pages of {@see CHUNK_SIZE} rows. Keyset paging keeps the
     * memory bounded without assuming every table has an `id` column.
     *
     * The selected columns come from the registry, which excludes generated
     * columns: they are derived data and PostgreSQL rejects an explicit value
     * for them on restore (`TableRegistry::columns()`).
     *
     * @return int the number of rows written
     */
    private function streamTable(string $table, string $temp): int
    {
        $handle = fopen($temp, 'wb');

        if ($handle === false) {
            throw new RuntimeException("فایل موقت بک‌آپ ساخته نشد: {$temp}");
        }

        $columns = $this->registry->columns($table);
        $keys = $this->registry->primaryKey($table);
        $rows = 0;

        if ($keys === []) {
            fclose($handle);

            // A missing table has no columns either: let the database raise
            // its own QueryException instead of masking it with the no-key
            // refusal below (the export-failure path records database errors).
            if ($columns === []) {
                DB::table($table)->limit(1)->get();
            }

            throw new RuntimeException("جدول «{$table}» کلید اصلی ندارد و بک‌آپ آن ممکن نیست.");
        }

        try {
            $this->writeTo($handle, '[');

            $last = null;

            do {
                $query = DB::table($table)->select($columns);

                if ($last !== null) {
                    $query->where(function ($query) use ($keys, $last): void {
                        $count = count($keys);

                        for ($index = 0; $index < $count; $index++) {
                            $method = $index === 0 ? 'where' : 'orWhere';

                            $query->{$method}(function ($nested) use ($keys, $last, $index): void {
                                for ($earlier = 0; $earlier < $index; $earlier++) {
                                    $nested->where($keys[$earlier], '=', $last[$keys[$earlier]]);
                                }

                                $nested->where($keys[$index], '>', $last[$keys[$index]]);
                            });
                        }
                    });
                }

                foreach ($keys as $key) {
                    $query->orderBy($key);
                }

                $chunk = $query->limit(self::CHUNK_SIZE)->get();

                foreach ($chunk as $row) {
                    if ($rows > 0) {
                        $this->writeTo($handle, ',');
                    }

                    $values = $this->normalizeRow($row);
                    $this->writeTo($handle, $this->encode($values));
                    $rows++;

                    $last = [];
                    foreach ($keys as $key) {
                        $last[$key] = $values[$key] ?? null;
                    }
                }

                $more = $chunk->count() === self::CHUNK_SIZE;
            } while ($more);

            $this->writeTo($handle, ']');
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    /**
     * Every existing attachment file referenced by the current `attachments`
     * rows, keyed by its reserved archive entry name (issue #2270).
     *
     * Missing or unsafe files are skipped so an orphan row never makes the
     * whole backup fail, and a path that escapes the private disk root is
     * never read. Every skip is recorded in `$skipped` so the export can
     * count, log and surface the incomplete archive (#2332). Called inside
     * the export's snapshot transaction.
     *
     * @param  list<array{id: int|string|null, path: string, reason: string}>  $skipped
     * @return array<string, string> archive entry name => absolute file path
     */
    private function attachmentFiles(array &$skipped): array
    {
        $entries = [];
        $disk = Storage::disk('local');
        $root = realpath($disk->path(''));

        if ($root === false) {
            throw new RuntimeException('ریشهٔ دیسک محلی برای بک‌آپ فایل‌های پیوست پیدا نشد.');
        }

        $root = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        DB::table('attachments')
            ->select(['id', 'file_path'])
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, function ($rows) use (&$entries, &$skipped, $disk, $root): void {
                foreach ($rows as $row) {
                    $values = $this->normalizeRow($row);
                    $id = $values['id'] ?? null;
                    $id = is_int($id) || is_string($id) ? $id : null;
                    $relative = ArchiveAttachments::fromDatabasePath($values['file_path'] ?? null);

                    if ($relative === null) {
                        $skipped[] = [
                            'id' => $id,
                            'path' => (string) ($values['file_path'] ?? ''),
                            'reason' => 'unsafe_path',
                        ];

                        continue;
                    }

                    $entry = ArchiveAttachments::entryName($relative);

                    if (isset($entries[$entry])) {
                        continue;
                    }

                    $real = realpath($disk->path($relative));

                    if ($real === false || ! is_file($real) || ! str_starts_with($real, $root)) {
                        $skipped[] = [
                            'id' => $id,
                            'path' => $relative,
                            'reason' => $real === false || ! file_exists($real) ? 'missing' : 'unsafe_file',
                        ];

                        continue;
                    }

                    $entries[$entry] = $real;
                }
            });

        return $entries;
    }

    /**
     * Log skipped attachment payloads (issue #2332).
     *
     * @param  list<array{id: int|string|null, path: string, reason: string}>  $skipped
     */
    private function reportSkippedAttachments(array $skipped, string $filename): void
    {
        if ($skipped === []) {
            return;
        }

        $ids = [];

        foreach ($skipped as $row) {
            if ($row['id'] !== null) {
                $ids[] = $row['id'];
            }
        }

        Log::warning('Backup export skipped attachment payloads that are missing or unsafe.', [
            'archive' => $filename,
            'skipped_attachments' => count($skipped),
            'attachment_ids' => array_values(array_unique($ids)),
            'reasons' => array_count_values(array_column($skipped, 'reason')),
        ]);
    }

    /**
     * One database row as a JSON-ready array.
     *
     * @return array<string, mixed>
     */
    private function normalizeRow(mixed $row): array
    {
        $values = is_object($row) ? get_object_vars($row) : (is_array($row) ? $row : []);

        $normalized = [];
        foreach ($values as $column => $value) {
            $normalized[(string) $column] = $this->normalizeValue($value);
        }

        return $normalized;
    }

    /**
     * Make a raw column value safe for `json_encode`.
     *
     * A `bytea` column arrives as a stream and a PostGIS geometry arrives as
     * a hex string; both have to end up in the JSON document as text.
     */
    private function normalizeValue(mixed $value): mixed
    {
        if (is_resource($value)) {
            $contents = stream_get_contents($value);

            return $contents === false ? null : $contents;
        }

        if (is_object($value)) {
            return method_exists($value, '__toString') ? (string) $value : null;
        }

        return $value;
    }

    /**
     * The name of the archive file — a different file for every export.
     *
     * The timestamp alone is NOT a file name: two exports in the same second
     * — two admins, or the parallel test workers that share this directory —
     * would write the SAME path, and `ZipArchive::OVERWRITE` would replace
     * the first archive with the second one. The first backup would be
     * silently lost, and a reader could get the other export's data instead
     * of its own. The random suffix makes every archive a file of its own.
     */
    private function archiveFilename(string $prefix): string
    {
        return $prefix.'-'.now()->format('Ymd-His').'-'.Str::random(8).'.zip';
    }

    /**
     * The directory the manual (download) archives and their staged files live in.
     */
    private function backupDirectory(): string
    {
        return $this->ensureDirectory($this->backupPath());
    }

    /**
     * Create the directory if it is missing.
     *
     * `@mkdir` so a path that exists as a FILE (the failure test does exactly
     * that) yields our own RuntimeException instead of a PHP warning turned
     * into an ErrorException.
     */
    private function ensureDirectory(string $directory): string
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("پوشهٔ بک‌آپ ساخته نشد: {$directory}");
        }

        return $directory;
    }

    /**
     * The directory archives are written to — never creates it.
     *
     * Issue #1692: the download removes its archive after sending, and
     * `backup:prune-archives` sweeps the leftovers a killed worker leaves
     * behind. Any future export that writes a file here must either delete it
     * after send or fall under that prune.
     */
    public function backupPath(): string
    {
        return storage_path('app/private/backup');
    }

    /**
     * Where the scheduled command writes its archives (issue #2056).
     *
     * A subdirectory, because `backup:prune-archives` globs its directory
     * NON-recursively: the leftover sweep cannot reach these files, and
     * `pruneScheduledArchives()` cannot reach the manual ones.
     */
    public function scheduledBackupPath(): string
    {
        return $this->backupPath().'/scheduled';
    }

    /**
     * The name shape of a COMPLETE archive — exactly what `archiveFilename()`
     * writes: `backup-{prefix}-{Ymd-His}-{8 random}.zip`.
     *
     * Retention must never treat anything else as an archive. A staged
     * `*.users.json.part` or a `*.zip.part` left by a killed run carries the
     * same `backup-` prefix, and a newer mtime, so counting it would evict a
     * healthy archive from the retained window (review on #2071).
     */
    private const ARCHIVE_NAME_PATTERN = '/^backup-[A-Za-z0-9_]+-\d{8}-\d{6}-[A-Za-z0-9]{8}\.zip$/';

    /**
     * How old a staged `*.part` file must be before the scheduled sweep treats
     * it as a leftover (review on #2071).
     *
     * The scheduled directory has exactly one writer — `backup:create` — and
     * that run holds `Cache::lock('command:backup:create', 6h)` for its whole
     * duration, so a `.part` older than the lock's TTL cannot belong to a live
     * export. Deleting sooner could destroy a concurrent run's staged data.
     */
    private const LEFTOVER_GRACE_HOURS = 6;

    /**
     * Delete leftover archives from earlier runs (issue #1692).
     *
     * Age-based, and it sweeps BOTH the complete archives and the leftovers a
     * killed worker leaves behind (`*.json.part`, `*.zip.part`, a truncated
     * `.zip`) — a download leftover has no retention value at any age. Only
     * files whose name starts with `backup-` are candidates, so a hand-placed
     * archive in this directory is never touched. The age comes from
     * `filemtime`, never from parsing the name — and a file whose mtime cannot
     * be read is skipped, never deleted.
     *
     * `$directory` is optional for the shared cleanup core; the scheduled
     * archives use `pruneScheduledArchives()` instead, because their policy is
     * count-based (issue #2056) and the two directories must stay exclusive.
     *
     * @return list<string> file names that were (or, in a dry run, would be) removed
     */
    public function pruneArchives(int $retainDays, bool $dryRun = false, ?string $directory = null): array
    {
        if ($retainDays < 1) {
            throw new InvalidArgumentException('پنجرهٔ نگهداری باید دست‌کم یک روز باشد.');
        }

        $directory ??= $this->backupPath();

        if (! is_dir($directory)) {
            return [];
        }

        $cutoff = now()->subDays($retainDays)->getTimestamp();

        $stale = array_values(array_filter(
            array_merge($this->completeArchives($directory), $this->leftoverFiles($directory)),
            static fn (array $file): bool => $file['modified'] <= $cutoff,
        ));

        return $this->removeArchiveFiles($stale, $dryRun);
    }

    /**
     * Keep the newest `$keep` scheduled archives and delete the rest
     * (issue #2056, owner decision 2).
     *
     * Count-based, not age-based: "14 daily backups" must hold whether or not
     * the scheduler ran on a given day. Only COMPLETE archives compete for a
     * slot — a staged `*.part` is never counted, so it cannot displace a
     * healthy archive. The leftovers get their own policy instead: they are
     * deleted by age, after `LEFTOVER_GRACE_HOURS`, so a crashed run's staged
     * files cannot accumulate forever (review on #2071).
     *
     * Only the dedicated scheduled directory is scanned, so a manual backup
     * can never be deleted here, and the 05:00 leftover sweep (non-recursive)
     * can never delete a scheduled archive.
     *
     * @return list<string> file names that were (or, in a dry run, would be) removed
     */
    public function pruneScheduledArchives(int $keep = self::SCHEDULED_RETENTION, bool $dryRun = false): array
    {
        if ($keep < 1) {
            throw new InvalidArgumentException('تعداد آرشیوهای نگهداری‌شده باید دست‌کم یک باشد.');
        }

        $directory = $this->scheduledBackupPath();

        if (! is_dir($directory)) {
            return [];
        }

        $archives = $this->completeArchives($directory);

        usort($archives, static function (array $a, array $b): int {
            return $b['modified'] <=> $a['modified'] ?: strcmp($b['name'], $a['name']);
        });

        $leftoverCutoff = now()->subHours(self::LEFTOVER_GRACE_HOURS)->getTimestamp();

        $leftovers = array_values(array_filter(
            $this->leftoverFiles($directory),
            static fn (array $file): bool => $file['modified'] <= $leftoverCutoff,
        ));

        return $this->removeArchiveFiles(
            array_merge(array_slice($archives, $keep), $leftovers),
            $dryRun,
        );
    }

    /**
     * The newest COMPLETE scheduled archive, or null when there is none
     * (issue #2110).
     *
     * Read-only and derived from the filesystem, never from an exception: a
     * scheduled run's output goes to /dev/null, and since #2082 a failed
     * success-row insert only logs and exits 0. The backup page compares this
     * archive with the newest `backup_runs` row — an archive newer than the
     * row is a good backup whose bookkeeping was lost.
     *
     * Only a COMPLETE archive counts (the same predicate retention uses), so
     * the staged `*.part` of a run in progress can never masquerade as a
     * lost run.
     *
     * @return array{path: string, name: string, modified: int}|null
     */
    public function latestScheduledArchive(): ?array
    {
        $archives = $this->completeArchives($this->scheduledBackupPath());

        if ($archives === []) {
            return null;
        }

        usort($archives, static function (array $a, array $b): int {
            return $b['modified'] <=> $a['modified'] ?: strcmp($b['name'], $a['name']);
        });

        return array_shift($archives);
    }

    /**
     * How many COMPLETE archives the scheduled directory holds (issue #2110).
     *
     * More than `SCHEDULED_RETENTION` means the prune after a run did not
     * finish — since #2082 that failure is log-only too — so the page warns
     * that the bookkeeping fell behind.
     */
    public function scheduledArchiveCount(): int
    {
        return count($this->completeArchives($this->scheduledBackupPath()));
    }

    /**
     * Every COMPLETE archive in one directory (glob order, unsorted).
     *
     * "Complete" means the file carries the archive name shape AND is a
     * readable ZIP: a truncated `.zip` from a run that died before
     * `ZipArchive::close()` is not an archive and must not hold a slot.
     *
     * @return list<array{path: string, name: string, modified: int}>
     */
    private function completeArchives(string $directory): array
    {
        $files = [];

        foreach (glob($directory.'/backup-*.zip') ?: [] as $path) {
            if (! is_file($path) || ! $this->isCompleteArchive($path)) {
                continue;
            }

            $modified = @filemtime($path);

            if ($modified === false) {
                continue;
            }

            $files[] = ['path' => $path, 'name' => basename($path), 'modified' => $modified];
        }

        return $files;
    }

    /**
     * Every prunable file in one directory that is NOT a complete archive
     * (glob order, unsorted): the staged `*.part` files and truncated `.zip`
     * files a killed run leaves behind.
     *
     * @return list<array{path: string, name: string, modified: int}>
     */
    private function leftoverFiles(string $directory): array
    {
        $files = [];

        foreach (glob($directory.'/backup-*') ?: [] as $path) {
            if (! is_file($path) || $this->isCompleteArchive($path)) {
                continue;
            }

            if (! str_ends_with($path, '.zip') && ! str_ends_with($path, '.part')) {
                continue;
            }

            $modified = @filemtime($path);

            if ($modified === false) {
                continue;
            }

            $files[] = ['path' => $path, 'name' => basename($path), 'modified' => $modified];
        }

        return $files;
    }

    /**
     * Is this a complete, readable archive the retention policy may count?
     *
     * The name shape is checked first (cheap, and it rejects every `.part`
     * file), then the ZIP structure with `CHECKCONS`, which verifies the
     * central directory and entry CRCs — a truncated archive fails here.
     */
    private function isCompleteArchive(string $path): bool
    {
        if (preg_match(self::ARCHIVE_NAME_PATTERN, basename($path)) !== 1) {
            return false;
        }

        $zip = new ZipArchive;

        // A file that is not a zip at all makes `open()` warn.
        if (@$zip->open($path, ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        $zip->close();

        return true;
    }

    /**
     * The single delete/dry-run loop shared by both retention policies.
     *
     * @param  list<array{path: string, name: string, modified: int}>  $files
     * @return list<string>
     */
    private function removeArchiveFiles(array $files, bool $dryRun): array
    {
        $removed = [];

        foreach ($files as $file) {
            if ($dryRun) {
                $removed[] = $file['name'];

                continue;
            }

            if (@unlink($file['path'])) {
                $removed[] = $file['name'];
            }
        }

        return $removed;
    }

    /**
     * Zip the staged files into the final archive.
     *
     * The archive is written as `{$path}.part` and renamed only after a
     * checked `close()`: a crash or a broken entry never leaves a readable,
     * incomplete `*.zip` behind. A `null` manifest keeps the archive a
     * per-table backup (the reader treats a manifest as the full-backup mark).
     *
     * @param  array<string, string>  $files  entry name => staged file path
     * @param  array<string, string>  $attachments  archive entry name => source attachment file
     */
    private function writeArchive(
        string $directory,
        string $filename,
        array $files,
        ?string $manifest = null,
        array $attachments = [],
    ): string {
        $path = $directory.'/'.$filename;
        $partial = $path.'.part';

        $zip = new ZipArchive;

        try {
            if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("فایل بک‌آپ باز نشد: {$path}");
            }

            foreach ($files as $name => $file) {
                if (! is_file($file) || $zip->addFile($file, $name) !== true) {
                    throw new RuntimeException("فایل موقت بک‌آپ به آرشیو اضافه نشد: {$file}");
                }
            }

            foreach ($attachments as $name => $file) {
                if (! is_file($file) || $zip->addFile($file, $name) !== true) {
                    throw new RuntimeException("فایل پیوست بک‌آپ به آرشیو اضافه نشد: {$file}");
                }
            }

            if ($manifest !== null && $zip->addFromString('manifest.json', $manifest) !== true) {
                throw new RuntimeException("مانیفست بک‌آپ به آرشیو اضافه نشد: {$path}");
            }

            if ($zip->close() !== true) {
                throw new RuntimeException("فایل بک‌آپ بسته نشد: {$path}");
            }
        } catch (Throwable $exception) {
            // Close the zip object BEFORE dropping the file: its destructor
            // would otherwise write the half-built archive back to disk.
            try {
                $zip->close();
            } catch (Throwable) {
                // Nothing left to flush.
            }

            $this->removeTempFiles([$partial]);

            throw $exception;
        }

        if (! rename($partial, $path)) {
            $this->removeTempFiles([$partial]);

            throw new RuntimeException("فایل بک‌آپ نهایی نشد: {$path}");
        }

        return $path;
    }

    /**
     * Copy to the off-host disk, or log and continue on the manual-download
     * path.
     *
     * The local archive is already complete when this runs, so an unavailable
     * off-host disk must not turn an admin's manual download into a 500 (and
     * leave the archive orphaned). `backup:create` keeps the strict behaviour
     * and records a failed run.
     */
    private function copyToOffHostOrReport(string $archivePath, string $filename, bool $bestEffort): void
    {
        try {
            $this->copyToOffHost($archivePath, $filename);
        } catch (Throwable $exception) {
            if (! $bestEffort) {
                throw $exception;
            }

            Log::warning('Manual backup off-host copy failed; serving the local archive.', [
                'archive' => $filename,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Copy a completed archive to the configured off-host disk (issue #2270).
     *
     * The local archive stays in place. The disk name and path come from
     * `config/backup.php` (env-driven); credentials live in the filesystem
     * disk configuration, never here. A failed copy throws so the scheduled
     * command records the run as failed instead of reporting a backup that
     * is still only on the same host.
     */
    private function copyToOffHost(string $archivePath, string $filename): void
    {
        $disk = config('backup.offhost.disk');

        if (! is_string($disk) || trim($disk) === '') {
            return;
        }

        $diskName = trim($disk);
        $directory = trim((string) config('backup.offhost.path', 'backups'), '/');
        $target = ($directory === '' ? '' : $directory.'/').$filename;

        $destination = Storage::disk($diskName);
        $stream = fopen($archivePath, 'rb');

        if ($stream === false) {
            throw new RuntimeException("فایل بک‌آپ برای کپی off-host خوانده نشد: {$filename}");
        }

        try {
            $stored = $destination->put($target, $stream);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                "کپی off-host بک‌آپ «{$filename}» روی دیسک «{$diskName}» ناموفق بود.",
                0,
                $exception,
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($stored === false) {
            throw new RuntimeException("کپی off-host بک‌آپ «{$filename}» روی دیسک «{$diskName}» ناموفق بود.");
        }

        $this->verifyOffHostCopy($destination, $target, $archivePath, $filename, $diskName);
    }

    /**
     * Verify the uploaded copy after `put()` (issue #2332).
     *
     * The destination size must equal the local archive; when the disk
     * supports checksumming the hash must match too. A mismatch throws so a
     * scheduled run records a failure instead of trusting a partial object.
     */
    private function verifyOffHostCopy(
        FilesystemAdapter $disk,
        string $target,
        string $archivePath,
        string $filename,
        string $diskName,
    ): void {
        $expectedSize = filesize($archivePath);

        if ($expectedSize === false) {
            throw new RuntimeException("حجم فایل بک‌آپ محلی خوانده نشد: {$filename}");
        }

        try {
            $actualSize = $disk->size($target);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                "اندازهٔ کپی off-host بک‌آپ «{$filename}» روی دیسک «{$diskName}» خوانده نشد.",
                0,
                $exception,
            );
        }

        if ((int) $actualSize !== $expectedSize) {
            throw new RuntimeException(
                "اندازهٔ کپی off-host بک‌آپ «{$filename}» روی دیسک «{$diskName}» با آرشیو محلی نمی‌خواند."
            );
        }

        $expectedHash = hash_file('sha256', $archivePath);

        if ($expectedHash === false) {
            throw new RuntimeException("چک‌سام فایل بک‌آپ محلی خوانده نشد: {$filename}");
        }

        try {
            $actualHash = $disk->checksum($target, ['checksum_algo' => 'sha256']);
        } catch (Throwable) {
            // Not every off-host adapter supports checksumming; the size
            // check above still verifies the object was stored completely.
            return;
        }

        if (! is_string($actualHash) || $actualHash === '') {
            return;
        }

        if (strtolower($actualHash) !== strtolower($expectedHash)) {
            throw new RuntimeException(
                "چک‌سام کپی off-host بک‌آپ «{$filename}» روی دیسک «{$diskName}» با آرشیو محلی نمی‌خواند."
            );
        }
    }

    /**
     * The manifest document of a full backup.
     *
     * @param  list<array{table: string, rows: int}>  $manifestTables
     */
    private function manifest(array $manifestTables, int $skippedAttachments = 0): string
    {
        return $this->encode([
            'version' => self::MANIFEST_VERSION,
            'exported_at' => now()->toIso8601String(),
            'app_version' => ApplicationVersion::resolve(),
            'tables' => $manifestTables,
            'skipped_attachments' => $skippedAttachments,
        ]);
    }

    /**
     * @param  resource  $handle
     */
    private function writeTo($handle, string $contents): void
    {
        if (fwrite($handle, $contents) === false) {
            throw new RuntimeException('نوشتن فایل موقت بک‌آپ شکست خورد.');
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function removeTempFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @param  array<mixed>  $payload
     *
     * @throws JsonException
     */
    private function encode(array $payload): string
    {
        return json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }
}
