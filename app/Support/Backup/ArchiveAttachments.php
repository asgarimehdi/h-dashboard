<?php

namespace App\Support\Backup;

use App\Services\Backup\BackupArchiveReader;
use App\Support\AttachmentPath;

/**
 * Archive entries that carry attachment bytes (issue #2270).
 *
 * A full backup used to hold only the `attachments` rows, so restoring it
 * brought back `file_path` values whose files were gone. Attachment files are
 * now stored under the reserved `files/` namespace — a top-level `*.json`
 * entry would look like a table to {@see BackupArchiveReader} —
 * and every path is normalised and checked before it is archived or written
 * back to the private local disk.
 */
final class ArchiveAttachments
{
    /**
     * Prefix of all attachment payload entries inside the `.zip`.
     */
    public const PREFIX = 'files/';

    /**
     * Prefix of every relative path an attachment may live under on the
     * private `local` disk.
     */
    public const ATTACHMENTS_DIRECTORY = 'attachments/';

    /**
     * Is this an attachment payload entry rather than a table document?
     */
    public static function isEntry(string $entryName): bool
    {
        return str_starts_with($entryName, self::PREFIX);
    }

    /**
     * The relative path carried by an attachment archive entry, or `null`
     * when the entry would escape the disk root, is outside `attachments/`,
     * or is otherwise unsafe.
     */
    public static function relativePathFromEntry(string $entryName): ?string
    {
        if (! self::isEntry($entryName)) {
            return null;
        }

        $relative = substr($entryName, strlen(self::PREFIX));

        return self::isAttachmentPath($relative) ? $relative : null;
    }

    /**
     * The archive entry name for a normalised attachment path.
     */
    public static function entryName(string $relativePath): string
    {
        return self::PREFIX.$relativePath;
    }

    /**
     * Normalise a stored `attachments.file_path` value for archive/disk use.
     *
     * Legacy `/storage/...` and `public/...` spellings collapse to the same
     * relative path used by {@see AttachmentPath::normalize()}.
     */
    public static function fromDatabasePath(mixed $raw): ?string
    {
        $path = AttachmentPath::normalize((string) ($raw ?? ''));

        return self::isAttachmentPath($path) ? $path : null;
    }

    /**
     * A safe relative path under the attachment directory.
     */
    public static function isAttachmentPath(string $path): bool
    {
        return str_starts_with($path, self::ATTACHMENTS_DIRECTORY)
            && self::isSafeRelativePath($path);
    }

    /**
     * A path that stays inside its disk root: no absolute path, no empty
     * segment, no `.`/`..`, no backslash and no NUL byte.
     */
    public static function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, "\0") || str_contains($path, '\\')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
