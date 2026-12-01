<?php

namespace App\Services\Backup;

use App\Console\Commands\PruneStaleCache;
use App\Exceptions\BackupValidationException;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\AttachmentFiles;
use App\Support\AttachmentPath;
use App\Support\Backup\RestoreResult;
use App\Support\Backup\TableRegistry;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Session;
use RuntimeException;

/**
 * Restores a backup file.
 *
 * The restore is ATOMIC: the validation runs first, and the whole
 * replacement happens inside ONE database transaction. Any error — a broken
 * file, a missing reference, a constraint the database refuses — rolls the
 * transaction back, so the tables are exactly as they were.
 *
 * Foreign-key enforcement is ALWAYS ON. There is no `session_replication_role`,
 * no superuser, no `Schema::disableForeignKeyConstraints()` anywhere in this
 * path: the order of the statements is what makes the restore legal.
 *
 * ## Streaming (issue #1418)
 *
 * Rows are read from a {@see BackupSource} twice: once to stage the file's
 * ids, once to write buffered chunks. Nothing here holds a whole table.
 *
 * The per-table delete cannot be `whereNotIn('id', $ids)`: Postgres refuses
 * a statement with more than 65,535 bind parameters, and a chunked
 * `whereNotIn` is a correctness bug (the first chunk would delete rows that
 * belong to a later one). The ids are staged in a transaction-local temp
 * table and the delete is an anti-join.
 *
 * ## Revoking the grants and the web sessions of the replaced accounts
 * (owner decision Q2-(a), issue #1979)
 *
 * Replacing the `users` table replaces the ACCOUNTS, while the tables that
 * point at an account are NOT part of the backup and have no foreign key to
 * `users`:
 *
 * - `model_has_roles` / `model_has_permissions` — polymorphic (`model_type` +
 *   `model_id`), so the database cannot cascade a replaced account,
 * - `personal_access_tokens` — polymorphic as well (`tokenable_type` +
 *   `tokenable_id`), so no FK protects a token either,
 * - the web session — the `sessions` table (and the file/redis stores) are
 *   outside {@see TableRegistry}, and `AuthenticateSession` only compares the
 *   password hash, so a session survives a replaced account whose hash did
 *   not change.
 *
 * Left alone, those rows keep the numeric id and re-bind to whoever holds
 * that id after the restore — a former staff member's mobile token, their
 * browser session, or a credential leaked from another instance, becomes a
 * live session for a different account (an admin one, when the ids line up).
 * A restore therefore REVOKES the grants AND the web sessions of every
 * account that existed BEFORE it: every one of those ids is either
 * re-upserted from the file or deleted by it, and neither may keep a token,
 * a role or a browser session it did not carry.
 *
 * The set is deliberately the PRE-restore ids, not only the ids in the file.
 * Role re-sync stays out of scope (Q2-(a)): no role is backfilled, so the
 * admin assigns roles again after a `users` restore, and both the Flutter app
 * and the browser have to log in again to mint a new token or session.
 *
 * The session currently running the restore is EXCLUDED, so the admin who
 * confirmed the warning is not logged out mid-request. If the file also drops
 * that admin's account, the next request resolves no user and the browser is
 * logged out by authentication itself.
 *
 * The database driver revocation runs inside the restore transaction and is
 * exact (`WHERE user_id IN (...)`): only the rows of the revoked accounts go.
 * File/redis stores are not transactional, so their purge is deferred with
 * `DB::afterCommit` — a rolled-back restore touches no session (#1776
 * precedent). Those stores cannot be queried by owner: they are keyed by the
 * random session id and the payload that carries the user id may be
 * encrypted (`SESSION_ENCRYPT`). Their purge is therefore BROADER on purpose:
 * every session except the one running the restore is dropped, including
 * guest sessions (`user_id` is null on the database store, so those survive
 * there) and any session started between the snapshot and the commit.
 * Over-revocation costs a re-login; leaving a replaced account's session
 * alive hands its browser to whoever holds that id next, which is the bug
 * #1979 closes.
 *
 * The store is validated BEFORE the transaction: `array` (the test driver)
 * is a no-op, and a driver whose sessions cannot be revoked — `cookie`,
 * `dynamodb`, or a `redis` driver whose handler, store or client is not the
 * scanned one — refuses the restore instead of reporting success while the
 * sessions stay alive.
 *
 * `tokenable_type` and `model_type` hold the raw FQCN `App\Models\User`: no
 * morph map is registered. If `personal_access_tokens` is ever registered in
 * {@see TableRegistry}, this revocation has to be re-examined — restoring
 * back-up tokens would re-open the re-binding hazard it closes.
 *
 * ## Files and caches (issue #1776)
 *
 * The replacement stays RAW on purpose. A model-driven delete would fire
 * `HardwareAuditObserver` — writing phantom `hardware_audits` rows after that
 * table has already been emptied — and `Ticket::deleting` would delete the
 * files of the rows the SAME file is about to re-insert.
 *
 * So only the files that lost their last row are removed: the set difference
 * between the paths before the replace and the paths the restored rows still
 * reference. That is what keeps a full restore from destroying the files its
 * own rows return with.
 *
 * The cleanup and the cache invalidation run in `DB::afterCommit`: files and
 * caches are not transactional, and a rolled-back restore must touch neither.
 * All registered namespaces are bumped (over-invalidation is harmless;
 * under-invalidation is the bug this closes).
 *
 * `attachments:prune-orphans` remains a MANUAL sweep — it is still not
 * scheduled — and this path only covers the rows a restore itself drops.
 */
class RestoreService
{
    /**
     * How many ids are staged per temp-table insert.
     */
    private const ID_CHUNK_SIZE = 5000;

    /**
     * How many bind parameters a write statement may carry.
     *
     * Postgres refuses a statement above 65,535 parameters. 60,000 leaves a
     * margin, and the computed per-table cap protects a wide table whose
     * 500-row chunk would exceed it.
     */
    private const PARAMETER_BUDGET = 60000;

    /**
     * The preferred number of rows per insert/upsert statement.
     */
    private const ROW_CHUNK_SIZE = 500;

    /**
     * How many attachment rows are read per snapshot chunk.
     */
    private const PATH_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly BackupArchiveReader $reader,
        private readonly BackupImportValidator $validator,
        private readonly TableRegistry $registry,
    ) {}

    /**
     * Restore an archive from disk.
     *
     * An archive with one table is a per-table backup; an archive with a
     * manifest (or with more than one table) is a full backup.
     *
     * The `$table` argument FORCES the per-table path: the settings page
     * knows which table the admin picked, and a full archive uploaded by
     * mistake must not replace all 32 tables.
     *
     * @throws BackupValidationException
     */
    public function restoreArchive(string $path, ?string $table = null): RestoreResult
    {
        $archive = $this->reader->inspect($path);
        $source = new ArchiveBackupSource($this->reader, $path, $archive['tables']);

        if ($table !== null) {
            if (! in_array($table, $archive['tables'], true)) {
                throw new BackupValidationException("جدول «{$table}» در فایل بک‌آپ نیست.");
            }

            return $this->restoreTable($table, $source);
        }

        if ($archive['full']) {
            return $this->restoreFull($source);
        }

        return $this->restoreTable($archive['tables'][0], $source);
    }

    /**
     * Replace ONE table with the rows of a file.
     *
     * The rows that are not in the file are deleted, the rows that are in it
     * are inserted or updated — in one transaction.
     *
     * @param  BackupSource|list<array<string, mixed>>  $rows
     *
     * @throws BackupValidationException
     */
    public function restoreTable(string $table, BackupSource|array $rows): RestoreResult
    {
        $source = $rows instanceof BackupSource ? $rows : new ArrayBackupSource([$table => $rows]);

        if ($table === 'users') {
            // Outside the transaction: an unrevocable session store refuses
            // the restore before the first write, so a failure can never
            // leave a half-revoked install or a "restored" message next to
            // sessions that still authenticate a replaced account.
            $this->requireRevocableSessionStore();
        }

        return DB::transaction(function () use ($table, $source): RestoreResult {
            $this->validator->validateTable($table, $source);

            // Files are not transactional: remember what the rows point at
            // BEFORE the replace, so only the paths the file leaves orphaned
            // are removed afterwards (#1776).
            $pathsBefore = $this->attachmentPaths();

            if ($table === 'users') {
                // Before the replace: the ids of the accounts that are about
                // to be upserted or deleted are the ones whose grants go.
                $this->revokeAccountGrants($this->existingUserIds());
            }

            $rowCount = $this->replaceRows($table, $source);
            $this->resyncSequence($table);

            $stale = $this->attachmentPathsRemovedBy($pathsBefore);

            // A rolled-back restore must not touch a file or a cache
            // version: both are outside the transaction.
            DB::afterCommit(function () use ($stale): void {
                AttachmentFiles::delete($stale);
                $this->invalidateCaches();
            });

            return new RestoreResult(
                full: false,
                tables: [$table],
                rowCount: $rowCount,
            );
        });
    }

    /**
     * Replace EVERY registered table with the rows of a full backup.
     *
     * The tables are emptied in reverse-topological order (children first)
     * and filled again in topological order (parents first), so no
     * constraint is ever violated — with the foreign keys switched on.
     *
     * @param  BackupSource|array<string, list<array<string, mixed>>>  $tables
     *
     * @throws BackupValidationException
     */
    public function restoreFull(BackupSource|array $tables): RestoreResult
    {
        $source = $tables instanceof BackupSource ? $tables : new ArrayBackupSource($tables);
        $order = $this->registry->topologicalOrder();

        if (in_array('users', $order, true)) {
            // See restoreTable(): refuse before the transaction.
            $this->requireRevocableSessionStore();
        }

        return DB::transaction(function () use ($source, $order): RestoreResult {
            $this->requireEveryRegisteredTable($source->tables());
            $this->validator->validateFullBackup($source);

            $available = array_flip($source->tables());

            // BEFORE the tables are emptied — `attachments` is one of them,
            // so the snapshot cannot be taken inside the delete loop (#1776).
            $pathsBefore = $this->attachmentPaths();

            if (in_array('users', $order, true)) {
                // Every account row is replaced by a full restore, so the
                // snapshot has to be taken before the tables are emptied.
                $this->revokeAccountGrants($this->existingUserIds());
            }

            foreach (array_reverse($order) as $table) {
                DB::table($table)->delete();
            }

            $rowCount = 0;

            foreach ($order as $table) {
                if (! isset($available[$table])) {
                    continue;
                }

                $rowCount += $this->insertRows($table, $source->rows($table));
            }

            foreach ($order as $table) {
                $this->resyncSequence($table);
            }

            $stale = $this->attachmentPathsRemovedBy($pathsBefore);

            // A rolled-back restore must not touch a file or a cache
            // version: both are outside the transaction.
            DB::afterCommit(function () use ($stale): void {
                AttachmentFiles::delete($stale);
                $this->invalidateCaches();
            });

            return new RestoreResult(
                full: true,
                tables: $source->tables(),
                rowCount: $rowCount,
            );
        });
    }

    /**
     * The ids of every account that exists BEFORE the restore.
     *
     * Every one of them is either re-upserted from the file or deleted by
     * it, so its role/permission rows and its API tokens must not survive the
     * replace: a token that keeps the same numeric id re-binds to whoever
     * holds that id after the restore.
     *
     * @return list<int>
     */
    private function existingUserIds(): array
    {
        $ids = DB::table('users')->orderBy('id')->pluck('id')->all();

        return array_values(array_map(static fn ($id): int => (int) $id, $ids));
    }

    /**
     * Delete the role/permission assignments, API tokens and web sessions of
     * the given ids.
     *
     * HAS to run inside the restore transaction and BEFORE the rows are
     * replaced, so any failure rolls the revocation back together with the
     * restore (file and redis session stores are not transactional, so their
     * purge is deferred to `afterCommit` instead).
     *
     * @param  list<int>  $ids
     */
    private function revokeAccountGrants(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $morph = User::class;

        DB::table('personal_access_tokens')
            ->where('tokenable_type', $morph)
            ->whereIn('tokenable_id', $ids)
            ->delete();

        foreach (['model_has_roles', 'model_has_permissions'] as $pivot) {
            DB::table($pivot)
                ->where('model_type', $morph)
                ->whereIn('model_id', $ids)
                ->delete();
        }

        $this->revokeWebSessions($ids);
    }

    /**
     * Refuse a `users` restore when the configured session store cannot be
     * revoked.
     *
     * A silent return here would let the restore report success while every
     * session that re-binds to a replaced account stays alive — the exact
     * hazard #1979 exists to close, and the admin has already confirmed a
     * warning that says the browsers are logged out. Fail closed instead: the
     * store is checked before the transaction, so nothing is written.
     *
     * @throws RuntimeException
     */
    private function requireRevocableSessionStore(): void
    {
        $driver = (string) config('session.driver');

        if (in_array($driver, ['database', 'file', 'array'], true)) {
            return;
        }

        if ($driver !== 'redis') {
            throw new RuntimeException(
                "درایور نشست «{$driver}» برای ابطال نشست‌های وب هنگام بازگردانی پشتیبانی نمی‌شود."
            );
        }

        $this->redisSessionStore();
    }

    /**
     * Invalidate the web session of every given account, except the one that
     * is running the restore.
     *
     * @param  list<int>  $ids
     */
    private function revokeWebSessions(array $ids): void
    {
        $driver = (string) config('session.driver');
        $current = $this->currentSessionId();

        if ($driver === 'database') {
            // Inside the restore transaction: the sessions table lives in the
            // same database, so a rolled-back restore restores the rows.
            DB::connection(config('session.connection'))
                ->table((string) config('session.table', 'sessions'))
                ->whereIn('user_id', $ids)
                ->when($current !== null, static fn ($query) => $query->where('id', '!=', $current))
                ->delete();

            return;
        }

        // `array` is the phpunit driver: nothing survives the request.
        if ($driver === 'array') {
            return;
        }

        // file|redis: neither store is transactional, so purge only after the
        // commit. requireRevocableSessionStore() has already proved that the
        // driver is one of these two and that the store can be scanned.
        DB::afterCommit(fn () => $this->purgeSessionStore($driver, $current));
    }

    /**
     * The redis session store and its client connection.
     *
     * `Session::getHandler()` is the handler the CURRENT store writes through,
     * so a `redis` driver that was re-bound to another handler, store or
     * client is not the one this service can scan — and scanning it with the
     * wrong prefix would silently delete nothing.
     *
     * @return array{RedisStore, PhpRedisConnection|PredisConnection}
     *
     * @throws RuntimeException
     */
    private function redisSessionStore(): array
    {
        $handler = Session::getHandler();

        if (! $handler instanceof CacheBasedSessionHandler) {
            throw new RuntimeException(
                'درایور نشست «redis» با CacheBasedSessionHandler اجرا نمی‌شود؛ ابطال نشست‌های وب ممکن نیست.'
            );
        }

        $store = $handler->getCache()->getStore();

        if (! $store instanceof RedisStore) {
            throw new RuntimeException(
                'درایور نشست «redis» روی RedisStore سوار نیست؛ ابطال نشست‌های وب ممکن نیست.'
            );
        }

        $connection = $store->connection();

        if (! $connection instanceof PhpRedisConnection && ! $connection instanceof PredisConnection) {
            throw new RuntimeException(
                'اتصال Redisِ نشست‌ها PhpRedis یا Predis نیست؛ ابطال نشست‌های وب ممکن نیست.'
            );
        }

        return [$store, $connection];
    }

    /**
     * The id of the session that is serving this request, if it is started.
     *
     * `null` in a console command or a test that never started a session; the
     * restore then revokes every pre-restore session, which is the safe answer.
     */
    private function currentSessionId(): ?string
    {
        $session = app('session');

        if (! $session->isStarted()) {
            return null;
        }

        $id = $session->getId();

        return $id !== '' ? $id : null;
    }

    /**
     * Remove every session of the non-transactional stores, except the one
     * running the restore.
     *
     * The file and redis stores key sessions by a random id and index no
     * owner, and the payload that holds the user id may be encrypted
     * (`SESSION_ENCRYPT`). "The sessions of THESE ids" is therefore not
     * cheaper than "everything except the current session", and decoding
     * every payload on every restore is the fragile half of the two. The
     * broader purge is the documented behaviour: guest sessions and sessions
     * started between the snapshot and the commit go too. Missing a replaced
     * account's session hands its browser to whoever holds that id next;
     * over-revocation only forces a re-login.
     */
    private function purgeSessionStore(string $driver, ?string $current): void
    {
        if ($driver === 'file') {
            $directory = (string) config('session.files', storage_path('framework/sessions'));

            foreach (File::glob($directory.'/*') ?: [] as $path) {
                if ($current !== null && basename($path) === $current) {
                    continue;
                }

                File::delete($path);
            }

            return;
        }

        if ($driver === 'redis') {
            $this->purgeRedisSessions($current);
        }
    }

    /**
     * Scan the session cache for 40-character session ids and forget them.
     *
     * The scan mirrors {@see RedisStore::currentTags()} on purpose: the cache
     * prefix, the connection-level prefix and phpredis' `SCAN_PREFIX` mode
     * differ between clients and Laravel versions. Cache entries share the
     * same store, so the match is narrowed to the session-id shape.
     */
    private function purgeRedisSessions(?string $current): void
    {
        [$store, $connection] = $this->redisSessionStore();

        $connectionPrefix = match (true) {
            $connection instanceof PhpRedisConnection => (string) $connection->_prefix(''),
            $connection instanceof PredisConnection => (string) ($connection->client()->getOptions()->prefix ?? ''),
        };

        $prefix = $connectionPrefix.$store->getPrefix();

        $defaultCursor = $connection instanceof PhpRedisConnection
            && version_compare((string) phpversion('redis'), '6.1.0', '>=')
                ? null
                : '0';

        // PhpRedis prepends the connection prefix to the pattern itself when
        // "SCAN_PREFIX" is enabled; the returned keys still carry it.
        $match = $connection instanceof PhpRedisConnection
            && defined('Redis::SCAN_PREFIX')
            && $connection->client()->getOption(\Redis::OPT_SCAN) === \Redis::SCAN_PREFIX
                ? $store->getPrefix().str_repeat('?', 40)
                : $prefix.str_repeat('?', 40);

        $cursor = $defaultCursor;

        do {
            $result = $connection->scan($cursor, ['match' => $match, 'count' => 1000]);

            if (! is_array($result)) {
                break;
            }

            [$cursor, $keys] = $result;

            if (! is_array($keys)) {
                break;
            }

            foreach (array_unique($keys) as $key) {
                $key = (string) $key;
                $id = str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;

                if ($id === $current || preg_match('/^[A-Za-z0-9]{40}$/', $id) !== 1) {
                    continue;
                }

                $store->forget($id);
            }
        } while ((string) $cursor !== (string) $defaultCursor);
    }

    /**
     * Every attachment file path the database references right now.
     *
     * Read in chunks so the snapshot never holds the rows themselves
     * (issue #1418); only the distinct normalised paths stay in memory.
     *
     * @return list<string>
     */
    private function attachmentPaths(): array
    {
        $paths = [];

        DB::table('attachments')
            ->select(['id', 'file_path'])
            ->orderBy('id')
            ->chunkById(self::PATH_CHUNK_SIZE, function ($rows) use (&$paths): void {
                foreach ($rows as $row) {
                    $paths[] = AttachmentPath::normalize((string) (((array) $row)['file_path'] ?? ''));
                }
            });

        return array_values(array_unique(array_filter(
            $paths,
            static fn (string $path): bool => $path !== ''
        )));
    }

    /**
     * The attachment paths the restore has left without a row.
     *
     * The set difference is the whole point: a full restore deletes rows the
     * same file re-inserts, so "every path the replaced rows carried" would
     * delete the files the restored rows still use.
     *
     * @param  list<string>  $before
     * @return list<string>
     */
    private function attachmentPathsRemovedBy(array $before): array
    {
        $after = array_fill_keys($this->attachmentPaths(), true);

        return array_values(array_filter(
            $before,
            static fn (string $path): bool => ! isset($after[$path])
                && ! in_array('..', explode('/', $path), true)
        ));
    }

    /**
     * Bump every registered cache namespace once.
     *
     * A restore is a whole-DB replacement: namespaces with no model hook
     * (`report_tickets`, `calendar`, `global_search`, the disease maps, …)
     * are stale too. Over-invalidation is harmless; under-invalidation is the
     * bug (#1776). {@see PruneStaleCache::NAMESPACES} is the single source of
     * truth.
     */
    private function invalidateCaches(): void
    {
        $cache = app(CacheInvalidationServiceInterface::class);

        $cache->batch(function () use ($cache): void {
            foreach (PruneStaleCache::NAMESPACES as $namespace) {
                $cache->increment($namespace);
            }
        });
    }

    /**
     * Make the table hold exactly the rows of the file.
     *
     * @return int The number of rows the file carried.
     *
     * @throws BackupValidationException
     */
    private function replaceRows(string $table, BackupSource $source): int
    {
        $temp = '_restore_ids_'.bin2hex(random_bytes(6));

        // Transaction-local: the single-transaction guarantee is unchanged,
        // and the table is dropped by the commit (or the rollback).
        DB::statement(
            'CREATE TEMP TABLE "'.$temp.'" ON COMMIT DROP '
            .'AS SELECT id FROM "'.$table.'" WITH NO DATA'
        );

        try {
            $this->stageIds($table, $source, $temp);

            // An empty id set compiles to "NOT EXISTS over nothing", which is
            // true for every row — the right answer for a file that carries
            // no rows at all. Chunking this statement is NOT an option: the
            // first chunk would remove rows that the later chunks keep.
            DB::table($table)
                ->whereRaw('NOT EXISTS (SELECT 1 FROM "'.$temp.'" WHERE "'.$temp.'".id = "'.$table.'".id)')
                ->delete();

            return $this->writeRows($table, $source);
        } finally {
            try {
                DB::statement('DROP TABLE IF EXISTS "'.$temp.'"');
            } catch (\Throwable) {
                // The transaction is already aborted; its rollback removes
                // the temp table with it.
            }
        }
    }

    /**
     * Stage the file's ids in the transaction-local temp table.
     *
     * The id is the key of the replace: without it both the delete set and
     * the upsert are undefined. The validator catches a missing `id` column
     * first, but this method is the last gate before the writes and has to
     * fail closed on its own.
     *
     * @throws BackupValidationException
     */
    private function stageIds(string $table, BackupSource $source, string $temp): void
    {
        $ids = [];
        $index = 0;

        foreach ($source->rows($table) as $row) {
            if (! array_key_exists('id', $row) || $row['id'] === null) {
                throw new BackupValidationException(
                    'ساختار فایل بک‌آپ نامعتبر است: ردیف شماره '.($index + 1)." جدول «{$table}» مقدار معتبری برای ستون «id» ندارد."
                );
            }

            $ids[] = ['id' => $row['id']];
            $index++;

            if (count($ids) >= self::ID_CHUNK_SIZE) {
                DB::table($temp)->insert($ids);
                $ids = [];
            }
        }

        if ($ids !== []) {
            DB::table($temp)->insert($ids);
        }
    }

    /**
     * Stream the rows into buffered upsert statements.
     *
     * @return int The number of rows written.
     */
    private function writeRows(string $table, BackupSource $source): int
    {
        $columns = $this->updatableColumns($table);
        $chunkSize = $this->chunkSize($table);
        $buffer = [];
        $count = 0;

        foreach ($source->rows($table) as $row) {
            $buffer[] = $row;
            $count++;

            if (count($buffer) >= $chunkSize) {
                DB::table($table)->upsert($buffer, ['id'], $columns);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            DB::table($table)->upsert($buffer, ['id'], $columns);
        }

        return $count;
    }

    /**
     * Insert the rows of one table of a full backup in bind-safe chunks.
     *
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return int The number of rows written.
     */
    private function insertRows(string $table, iterable $rows): int
    {
        $chunkSize = $this->chunkSize($table);
        $buffer = [];
        $count = 0;

        foreach ($rows as $row) {
            $buffer[] = $row;
            $count++;

            if (count($buffer) >= $chunkSize) {
                DB::table($table)->insert($buffer);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            DB::table($table)->insert($buffer);
        }

        return $count;
    }

    /**
     * How many rows of this table fit in one statement.
     */
    private function chunkSize(string $table): int
    {
        $columns = max(1, count($this->registry->columns($table)));

        return max(1, min(self::ROW_CHUNK_SIZE, intdiv(self::PARAMETER_BUDGET, $columns)));
    }

    /**
     * The columns an `upsert` may update — every column but the primary key.
     *
     * @return list<string>
     */
    private function updatableColumns(string $table): array
    {
        $columns = array_values(array_diff($this->registry->columns($table), ['id']));

        return $columns === [] ? $this->registry->columns($table) : $columns;
    }

    /**
     * A full backup has to carry EVERY registered table — a partial file is
     * a different operation (a per-table restore) and must not be mistaken
     * for one.
     *
     * @param  list<string>  $tables
     *
     * @throws BackupValidationException
     */
    private function requireEveryRegisteredTable(array $tables): void
    {
        $missing = array_values(array_diff($this->registry->tables(), $tables));

        if ($missing === []) {
            return;
        }

        throw new BackupValidationException(
            'فایل بک‌آپ کامل نیست؛ جدول‌های «'.implode('»، «', $missing).'» در آن وجود ندارند.'
        );
    }

    /**
     * Move the Postgres sequence of a table past its highest id (G1).
     *
     * A restore writes EXPLICIT ids, and Postgres sequences do not follow
     * such an insert: without this the next normal create would try the same
     * id again and fail with a duplicate-key error.
     *
     * The third argument of `setval` matters for an EMPTY table: a Postgres
     * sequence starts at 1, so `setval(seq, 0)` is refused ("value 0 is out
     * of bounds"). The value is therefore `COALESCE(MAX(id), 1)` and the
     * `is_called` flag says whether the sequence is already "used" — with
     * `false` the next `nextval()` returns exactly 1.
     */
    private function resyncSequence(string $table): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $sequence = DB::selectOne("SELECT pg_get_serial_sequence(?, 'id') as seq", [$table]);

        // A table with a UUID primary key (`notifications`) has no sequence.
        if (! $sequence || ! $sequence->seq) {
            return;
        }

        DB::statement(
            'SELECT setval(?, (SELECT COALESCE(MAX(id), 1) FROM "'.$table.'"), (SELECT COUNT(*) > 0 FROM "'.$table.'"))',
            [$sequence->seq]
        );
    }
}
