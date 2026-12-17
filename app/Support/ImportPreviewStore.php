<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Server-side home for a parsed import preview (issues #1168 / #1167).
 *
 * The preview is O(rows): it must never travel in a Livewire snapshot. The
 * component keeps only the public token; the rows, the aggregate counters and
 * the parse errors live in the cache under that token. The same token is
 * intended to be handed to the queued confirm job (#1167) together with the
 * stored file path, so the key format is a public contract, not an internal
 * detail of one component.
 *
 * #1678: the payload also carries `file_hash` — the sha256 of the uploaded
 * file's bytes at preview time. Confirm must recompute it from the bytes of
 * the file in that request and refuse when they differ (or when the key is
 * missing). The hash is written here by `put()` and is never read from the
 * Livewire snapshot: the snapshot is client-round-tripped and cannot be a
 * trust anchor.
 *
 * #2290: the payload is also bound to the user who created it (`owner_id`).
 * The token is public in the Livewire snapshot, so possession of the UUID
 * does not grant access: every read/delete must supply the current user and
 * mismatch (or a legacy entry without `owner_id`) is treated as missing.
 */
final class ImportPreviewStore
{
    public const TTL_SECONDS = 3600;

    public static function key(string $token): string
    {
        return 'import:preview:'.$token;
    }

    /**
     * @param  array<string, mixed>  $results  `HardwareImport`/`PersonImport` results (preview, counters, errors)
     * @param  string  $fileHash  sha256 of the previewed file's bytes (#1678)
     * @param  int  $ownerId  user the preview belongs to (#2290)
     */
    public static function put(string $token, array $results, string $fileHash, int $ownerId): void
    {
        $results['owner_id'] = $ownerId;
        $results['file_hash'] = $fileHash;

        Cache::put(self::key($token), $results, self::TTL_SECONDS);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(?string $token, int $ownerId): ?array
    {
        if ($token === null || $token === '') {
            return null;
        }

        $results = Cache::get(self::key($token));

        if (! is_array($results)) {
            return null;
        }

        $owner = $results['owner_id'] ?? null;

        // Fail closed: a missing or foreign owner is the same as no preview.
        if (! is_int($owner) || $owner !== $ownerId) {
            return null;
        }

        return $results;
    }

    public static function forget(?string $token, int $ownerId): void
    {
        if ($token === null || $token === '') {
            return;
        }

        if (self::get($token, $ownerId) === null) {
            return;
        }

        Cache::forget(self::key($token));
    }

    /**
     * The parsed rows, in the order the importer emitted them.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rows(?string $token, int $ownerId): array
    {
        $results = self::get($token, $ownerId);
        $preview = $results['preview'] ?? [];

        if (! is_array($preview)) {
            return [];
        }

        $rows = [];

        foreach ($preview as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
