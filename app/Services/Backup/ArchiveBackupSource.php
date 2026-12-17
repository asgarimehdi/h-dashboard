<?php

namespace App\Services\Backup;

/**
 * A backup source backed by a `.zip` on disk (issue #1418).
 *
 * Every `rows()` call opens the archive entry again and streams it; nothing
 * is cached, so the validator's second pass and the writer's second pass do
 * not grow memory. Re-reading the uploaded temp file inside the restore's
 * transaction is safe — the transaction covers the writes, not the file.
 */
final readonly class ArchiveBackupSource implements BackupSource
{
    /**
     * @param  list<string>  $tables
     */
    public function __construct(
        private BackupArchiveReader $reader,
        private string $path,
        private array $tables,
    ) {}

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return $this->tables;
    }

    /**
     * @return iterable<int, array<string, mixed>>
     */
    public function rows(string $table): iterable
    {
        return $this->reader->rows($this->path, $table);
    }

    /**
     * Attachment payload paths carried by the archive (issue #2270).
     *
     * @return list<string>
     */
    public function attachmentPaths(): array
    {
        return $this->reader->attachmentPaths($this->path);
    }

    /**
     * Refuse an archive whose restored rows reference a missing payload.
     *
     * @param  list<string>  $expectedPaths
     */
    public function assertAttachmentPayloads(array $expectedPaths): void
    {
        $this->reader->assertAttachmentPayloads($this->path, $expectedPaths);
    }

    /**
     * Refuse restored attachment destinations that escape the local disk root.
     *
     * @param  list<string>  $onlyPaths
     */
    public function assertAttachmentDestinations(array $onlyPaths): void
    {
        $this->reader->assertSafeAttachmentDestinations($onlyPaths);
    }

    /**
     * Write the archive's attachment files whose relative paths are allowed.
     *
     * @param  list<string>  $onlyPaths
     */
    public function writeAttachments(array $onlyPaths): int
    {
        return $this->reader->writeAttachments($this->path, $onlyPaths);
    }
}
