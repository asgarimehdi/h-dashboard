<?php

namespace App\Services\Backup;

use App\Exceptions\BackupValidationException;
use App\Support\Backup\ArchiveAttachments;
use App\Support\Backup\TableRegistry;
use Generator;
use Illuminate\Support\Facades\Storage;
use JsonException;
use RuntimeException;
use ZipArchive;

/**
 * Opens a backup archive and hands its tables over (issue #1375).
 *
 * The reader is the first gate of a restore: a file that is not a zip, a
 * document that is not JSON, or a table that is not part of the registry is
 * refused here — before a single row is touched.
 *
 * ## Why the archive is not decoded up front (issue #1418)
 *
 * `read()` used to decode every table into one nested PHP array. On a
 * 200,000-row table that alone peaked at ~658 MB, so the restore failed long
 * before the database did. `inspect()` now reads only entry names (and the
 * manifest), while `rows()` streams one table through
 * {@see JsonArrayRowStream}. Memory is one chunk plus one row.
 */
class BackupArchiveReader
{
    public function __construct(private readonly TableRegistry $registry) {}

    /**
     * Inspect the archive without decoding a single table.
     *
     * An archive with more than one table (or a manifest) is a FULL backup;
     * an archive with exactly one table is a per-table backup.
     *
     * @return array{tables: list<string>, full: bool}
     *
     * @throws BackupValidationException
     */
    public function inspect(string $path): array
    {
        $zip = $this->open($path);

        try {
            $tables = [];
            $hasManifest = false;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if ($name === 'manifest.json') {
                    $hasManifest = true;
                    $contents = $zip->getFromIndex($index);
                    $this->assertValidJson($contents === false ? '' : $contents, $name);

                    continue;
                }

                if (ArchiveAttachments::isEntry($name)) {
                    if (ArchiveAttachments::relativePathFromEntry($name) === null) {
                        throw new BackupValidationException("مسیر فایل پیوست در آرشیو نامعتبر است: «{$name}».");
                    }

                    continue;
                }

                if (! str_ends_with($name, '.json')) {
                    continue;
                }

                $table = substr($name, 0, -5);

                if (! $this->registry->isRegistered($table)) {
                    throw new BackupValidationException("جدول «{$table}» در رجیستری بک‌آپ نیست.");
                }

                $tables[] = $table;
            }

            if ($tables === []) {
                throw new BackupValidationException('فایل بک‌آپ هیچ جدولی ندارد.');
            }

            return [
                'tables' => $tables,
                'full' => $hasManifest || count($tables) > 1,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * Stream the rows of one table.
     *
     * @return Generator<int, array<string, mixed>>
     *
     * @throws BackupValidationException
     */
    public function rows(string $path, string $table): Generator
    {
        if (! $this->registry->isRegistered($table)) {
            throw new BackupValidationException("جدول «{$table}» در رجیستری بک‌آپ نیست.");
        }

        $zip = $this->open($path);

        try {
            $index = $zip->locateName($table.'.json');

            if ($index === false) {
                throw new BackupValidationException("جدول «{$table}» در فایل بک‌آپ نیست.");
            }

            $stream = $zip->getStreamIndex($index);

            if ($stream === false) {
                throw new BackupValidationException("محتوای «{$table}.json» در فایل بک‌آپ خوانده نشد.");
            }

            try {
                yield from (new JsonArrayRowStream($stream, $table.'.json'))->rows();
            } finally {
                fclose($stream);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * The attachment payload paths inside the archive (issue #2270).
     *
     * The result is the relative path under the private `local` disk, not
     * the `files/` archive entry prefix; unsafe entries are rejected.
     *
     * @return list<string>
     *
     * @throws BackupValidationException
     */
    public function attachmentPaths(string $path): array
    {
        $zip = $this->open($path);
        $paths = [];

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (! ArchiveAttachments::isEntry($name)) {
                    continue;
                }

                $relative = ArchiveAttachments::relativePathFromEntry($name);

                if ($relative === null) {
                    throw new BackupValidationException("مسیر فایل پیوست در آرشیو نامعتبر است: «{$name}».");
                }

                $paths[] = $relative;
            }
        } finally {
            $zip->close();
        }

        return array_values(array_unique($paths));
    }

    /**
     * Write the archive's attachment files whose relative paths are allowed
     * onto the private `local` disk (issue #2270).
     *
     * Only paths referenced by the restored `attachments` rows are passed in,
     * so a crafted archive cannot drop arbitrary files into the disk root.
     *
     * @param  list<string>  $onlyPaths
     * @return int how many entries were written
     *
     * @throws BackupValidationException
     */
    public function writeAttachments(string $path, array $onlyPaths): int
    {
        // Validate every reserved entry BEFORE writing the first one: an
        // unsafe path later in the archive must not leave a half-written set.
        $this->attachmentPaths($path);

        if ($onlyPaths === []) {
            return 0;
        }

        $allowed = array_fill_keys($onlyPaths, true);
        $zip = $this->open($path);
        $written = 0;

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (! ArchiveAttachments::isEntry($name)) {
                    continue;
                }

                $relative = ArchiveAttachments::relativePathFromEntry($name);

                if ($relative === null) {
                    throw new BackupValidationException("مسیر فایل پیوست در آرشیو نامعتبر است: «{$name}».");
                }

                if (! isset($allowed[$relative])) {
                    continue;
                }

                $stream = $zip->getStreamIndex($index);

                if ($stream === false) {
                    throw new BackupValidationException("محتوای فایل پیوست «{$relative}» در آرشیو خوانده نشد.");
                }

                try {
                    $ok = Storage::disk('local')->writeStream($relative, $stream);
                } finally {
                    fclose($stream);
                }

                if ($ok === false) {
                    throw new RuntimeException("فایل پیوست «{$relative}» روی دیسک نوشته نشد.");
                }

                $written++;
            }
        } finally {
            $zip->close();
        }

        return $written;
    }

    /**
     * @throws BackupValidationException
     */
    private function open(string $path): ZipArchive
    {
        if (! is_file($path)) {
            throw new BackupValidationException('فایل بک‌آپ پیدا نشد.');
        }

        $zip = $this->newZipArchive();

        if ($zip->open($path) !== true) {
            throw new BackupValidationException('فایل انتخاب‌شده یک فایل zip معتبر نیست.');
        }

        return $zip;
    }

    protected function newZipArchive(): ZipArchive
    {
        return new ZipArchive;
    }

    /**
     * The document has to be JSON at all (used for the manifest only).
     *
     * @throws BackupValidationException
     */
    private function assertValidJson(string $contents, string $entry): void
    {
        try {
            json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BackupValidationException("محتوای «{$entry}» در فایل بک‌آپ JSON معتبر نیست.");
        }
    }
}
