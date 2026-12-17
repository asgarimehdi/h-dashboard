<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * #2345: run a multi-statement read inside one consistent snapshot.
 *
 * The chunked OFFSET exports run several SELECT pages; without a snapshot a
 * concurrent insert/delete shifts rows between pages and duplicates or skips
 * them in the exported file. REPEATABLE READ gives every page the same view.
 * Mirrors BackupService::inSnapshot().
 */
final class DatabaseSnapshot
{
    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public static function read(Closure $read): mixed
    {
        // The isolation level can only be set as the first statement of its
        // transaction. When the caller already opened one (e.g. the test
        // harness), join it instead of failing on SET TRANSACTION.
        $isolated = DB::connection()->transactionLevel() === 0;

        return DB::transaction(function () use ($read, $isolated): mixed {
            if ($isolated) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }

            return $read();
        });
    }
}
