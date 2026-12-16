<?php

namespace App\Support\ContractFixtures;

use App\Support\Testing\ResolvedTestDatabase;
use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Manifest-scoped cleanup for one `identity-organization-v1` contract Run.
 *
 * Dry-run is the default and performs no database or manifest writes. Real
 * cleanup runs only when `$execute` is true, after the caller has passed the
 * environment confirmation required by EnvironmentGuard.
 *
 * The manifest is the only source of deletable resource types and IDs. Every
 * guard, target identity proof, manifest validation, state check, external-FK
 * check and deletion-order plan completes before the first DELETE. All deletes
 * run in one PostgreSQL transaction and are limited to exact manifest IDs.
 */
final class ContractFixtureCleanup
{
    /**
     * @param  (Closure(string, array{type: string, id: string, table: string}|null): void)|null  $failureInjector
     */
    public function __construct(
        private readonly RunRegistry $runs,
        private readonly ?DatabaseConnectionPreflight $connectionPreflight = null,
        private readonly ?EnvironmentGuard $guard = null,
        private readonly ?ContractFixtureManifestValidator $manifestValidator = null,
        private readonly ?ContractFixtureDeletionPlanner $planner = null,
        private readonly ?Closure $failureInjector = null,
    ) {}

    /**
     * @return array{
     *     run_id: string,
     *     dry_run: bool,
     *     already_cleaned: bool,
     *     status_before: string,
     *     status_after: string,
     *     resources: list<array{type: string, id: string}>,
     *     deletion_order: list<array{type: string, id: string, table: string}>,
     *     deleted_count: int,
     *     present_count: int,
     *     missing_count: int
     * }
     */
    public function cleanup(
        string $runId,
        ResolvedTestDatabase $database,
        bool $execute,
        bool $environmentConfirmed,
    ): array {
        $guard = $this->guard ?? new EnvironmentGuard;
        $guard->assertSafe(
            (string) config('app.env'),
            $database,
            (string) config('verify.test_database', ''),
            $environmentConfirmed,
        );

        $preflight = $this->connectionPreflight ?? app(DatabaseConnectionPreflight::class);
        $preflight->assertMatches($database);

        $validator = $this->manifestValidator ?? new ContractFixtureManifestValidator;
        $planner = $this->planner ?? new ContractFixtureDeletionPlanner;

        $manifest = $this->runs->get($runId);
        $validator->assertValid($manifest, $runId);

        $statusBefore = (string) $manifest['status'];
        $resources = $this->normalizeResources($manifest['resources']);

        if ($statusBefore === 'cleaned') {
            return $this->result($runId, ! $execute, true, $statusBefore, 'cleaned', $resources, [], 0, 0, count($resources));
        }

        if ($execute === false) {
            return $this->inspect($runId, $statusBefore, $resources, $planner);
        }

        return $this->runs->withCleanupLock($runId, function () use ($runId, $database, $preflight, $validator, $planner): array {
            // Re-check the connection target and manifest under the exclusive
            // cleanup lock so a concurrent change cannot bypass validation.
            $preflight->assertMatches($database);
            $manifest = $this->runs->get($runId);
            $validator->assertValid($manifest, $runId);

            $statusBefore = (string) $manifest['status'];
            $resources = $this->normalizeResources($manifest['resources']);

            if ($statusBefore === 'cleaned') {
                return $this->result($runId, false, true, $statusBefore, 'cleaned', $resources, [], 0, 0, count($resources));
            }

            return $this->executeLocked($runId, $statusBefore, $resources, $planner);
        });
    }

    /**
     * @param  list<array{type: string, id: string}>  $resources
     * @return array{
     *     run_id: string,
     *     dry_run: bool,
     *     already_cleaned: bool,
     *     status_before: string,
     *     status_after: string,
     *     resources: list<array{type: string, id: string}>,
     *     deletion_order: list<array{type: string, id: string, table: string}>,
     *     deleted_count: int,
     *     present_count: int,
     *     missing_count: int
     * }
     */
    private function inspect(
        string $runId,
        string $statusBefore,
        array $resources,
        ContractFixtureDeletionPlanner $planner,
    ): array {
        $foreignKeys = $this->foreignKeys();
        $rows = $this->loadRows($resources, false);
        $this->assertDatabaseStateMatchesManifest($statusBefore, count($resources), count($rows));
        $this->assertNoExternalReferences($resources, $rows, $foreignKeys, $planner);

        $plan = [];
        if ($rows !== []) {
            $presentResources = $this->presentResources($resources, $rows);
            $plan = $planner->plan($presentResources, $foreignKeys, $rows);
        }

        $presentCount = count($rows);

        return $this->result(
            $runId,
            true,
            false,
            $statusBefore,
            $statusBefore,
            $resources,
            $plan,
            0,
            $presentCount,
            count($resources) - $presentCount,
        );
    }

    /**
     * @param  list<array{type: string, id: string}>  $resources
     * @return array{
     *     run_id: string,
     *     dry_run: bool,
     *     already_cleaned: bool,
     *     status_before: string,
     *     status_after: string,
     *     resources: list<array{type: string, id: string}>,
     *     deletion_order: list<array{type: string, id: string, table: string}>,
     *     deleted_count: int,
     *     present_count: int,
     *     missing_count: int
     * }
     */
    private function executeLocked(
        string $runId,
        string $statusBefore,
        array $resources,
        ContractFixtureDeletionPlanner $planner,
    ): array {
        $attemptStarted = false;
        $currentStage = 'before_lock';
        $deletedKeys = [];
        $rows = [];
        $plan = [];

        try {
            DB::transaction(function () use (
                $runId,
                $statusBefore,
                $resources,
                $planner,
                &$attemptStarted,
                &$currentStage,
                &$deletedKeys,
                &$rows,
                &$plan,
            ): void {
                $currentStage = 'before_lock';
                $this->trigger('before_lock', null);

                $foreignKeys = $this->foreignKeys();
                $rows = $this->loadRows($resources, true);
                $this->assertDatabaseStateMatchesManifest($statusBefore, count($resources), count($rows));

                $currentStage = 'after_lock';
                $this->trigger('after_lock', null);

                $currentStage = 'external_reference_check';
                $this->assertNoExternalReferences($resources, $rows, $foreignKeys, $planner);

                $currentStage = 'after_external_reference_check';
                $this->trigger('after_external_reference_check', null);

                if ($rows !== []) {
                    $presentResources = $this->presentResources($resources, $rows);
                    $plan = $planner->plan($presentResources, $foreignKeys, $rows);
                }

                $mustStartAttempt = $rows !== [] || in_array($statusBefore, ['prepared', 'failed', 'cleanup_failed'], true);
                if ($mustStartAttempt) {
                    $this->runs->markCleanupStarted($runId, count($plan));
                    $attemptStarted = true;
                }

                foreach ($plan as $resource) {
                    $currentStage = 'before_delete';
                    $this->trigger('before_delete', $resource);

                    $currentStage = 'delete';
                    $deleted = DB::table($resource['table'])->where('id', $resource['id'])->delete();
                    if ($deleted !== 1) {
                        throw new RuntimeException('Expected to delete exactly one fixture row for this manifest resource.');
                    }

                    $deletedKeys[] = ContractFixtureManifestValidator::resourceKey($resource['type'], $resource['id']);
                    $currentStage = 'after_delete';
                    $this->trigger('after_delete', $resource);
                }

                $currentStage = 'before_commit';
                $this->trigger('before_commit', null);
            });
        } catch (ContractFixtureCleanupBlockedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($attemptStarted) {
                try {
                    $this->runs->markCleanupFailed($runId, $currentStage);
                } catch (Throwable) {
                    // Keep the original cleanup failure; the manifest remains
                    // recoverable in `cleaning` with all rows still present.
                }
            }

            if ($exception instanceof ContractFixtureCleanupException) {
                throw $exception;
            }

            throw new ContractFixtureCleanupException(
                sprintf('Contract fixture cleanup failed at stage [%s]: %s', $currentStage, $exception->getMessage()),
                $runId,
                $currentStage,
                $exception,
            );
        }

        $presentCount = count($rows);
        $deletedCount = count($deletedKeys);
        $auditDeletedCount = $deletedCount;
        if ($statusBefore === 'cleaning' && $presentCount === 0 && $resources !== []) {
            // A previous attempt committed all deletes but could not write the
            // final status; this resume finalizes that committed deletion.
            $auditDeletedCount = count($resources);
        }

        try {
            $currentStage = 'after_commit';
            $this->trigger('after_commit', null);
            $this->runs->markCleaned($runId, $auditDeletedCount);
        } catch (Throwable $exception) {
            try {
                $this->runs->recordCleanupFinalizationFailure($runId, 'after_commit');
            } catch (Throwable) {
                // The manifest is already in `cleaning`; a rerun can still
                // detect the all-absent committed state and finalize.
            }

            if ($exception instanceof ContractFixtureCleanupException) {
                throw $exception;
            }

            throw new ContractFixtureCleanupException(
                'Cleanup database deletions committed, but Run manifest finalization did not complete; rerun cleanup to finalize safely.',
                $runId,
                'after_commit',
                $exception,
            );
        }

        return $this->result(
            $runId,
            false,
            false,
            $statusBefore,
            'cleaned',
            $resources,
            $plan,
            $deletedCount,
            $presentCount,
            count($resources) - $presentCount,
        );
    }

    /**
     * @param  list<array{type: string, id: string}>  $resources
     * @param  list<array{type: string, id: string, table: string}>  $deletionOrder
     * @return array{
     *     run_id: string,
     *     dry_run: bool,
     *     already_cleaned: bool,
     *     status_before: string,
     *     status_after: string,
     *     resources: list<array{type: string, id: string}>,
     *     deletion_order: list<array{type: string, id: string, table: string}>,
     *     deleted_count: int,
     *     present_count: int,
     *     missing_count: int
     * }
     */
    private function result(
        string $runId,
        bool $dryRun,
        bool $alreadyCleaned,
        string $statusBefore,
        string $statusAfter,
        array $resources,
        array $deletionOrder,
        int $deletedCount,
        int $presentCount,
        int $missingCount,
    ): array {
        return [
            'run_id' => $runId,
            'dry_run' => $dryRun,
            'already_cleaned' => $alreadyCleaned,
            'status_before' => $statusBefore,
            'status_after' => $statusAfter,
            'resources' => $resources,
            'deletion_order' => $deletionOrder,
            'deleted_count' => $deletedCount,
            'present_count' => $presentCount,
            'missing_count' => $missingCount,
        ];
    }

    /**
     * @return list<array{type: string, id: string}>
     */
    private function normalizeResources(mixed $resources): array
    {
        if (is_array($resources) === false) {
            throw new RuntimeException('Contract-fixture run manifest resources are invalid.');
        }

        $normalized = [];
        foreach ($resources as $resource) {
            if (is_array($resource) === false || is_string($resource['type'] ?? null) === false || is_string($resource['id'] ?? null) === false) {
                throw new RuntimeException('Contract-fixture run manifest resources are invalid.');
            }

            $normalized[] = ['type' => $resource['type'], 'id' => $resource['id']];
        }

        return $normalized;
    }

    /**
     * @param  list<array{type: string, id: string}>  $resources
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<array{type: string, id: string}>
     */
    private function presentResources(array $resources, array $rows): array
    {
        $present = [];
        foreach ($resources as $resource) {
            if (isset($rows[ContractFixtureManifestValidator::resourceKey($resource['type'], $resource['id'])])) {
                $present[] = $resource;
            }
        }

        return $present;
    }

    /**
     * @param  list<array{type: string, id: string}>  $resources
     * @return array<string, array<string, mixed>>
     */
    private function loadRows(array $resources, bool $lock): array
    {
        $groups = [];
        foreach ($resources as $resource) {
            $groups[$resource['type']][] = $resource['id'];
        }

        $entries = [];
        foreach ($groups as $type => $ids) {
            $entries[] = ['type' => $type, 'table' => ContractFixtureManifestValidator::tableForType($type), 'ids' => array_values(array_unique($ids))];
        }
        usort($entries, static fn (array $left, array $right): int => strcmp($left['table'], $right['table']));

        $rows = [];
        foreach ($entries as $entry) {
            $query = DB::table($entry['table'])->whereIn('id', $entry['ids'])->orderBy('id');
            if ($lock) {
                $query->lockForUpdate();
            }

            foreach ($query->get() as $row) {
                /** @var array<string, mixed> $array */
                $array = (array) $row;
                $id = $array['id'] ?? null;
                if (is_scalar($id) === false) {
                    throw new RuntimeException('A fixture resource row has an invalid primary key.');
                }

                $key = ContractFixtureManifestValidator::resourceKey($entry['type'], (string) $id);
                if (isset($rows[$key])) {
                    throw new RuntimeException('A fixture resource row was returned more than once.');
                }

                $rows[$key] = $array;
            }
        }

        return $rows;
    }

    /**
     * @return list<array{name: string, source_table: string, source_columns: list<string>, target_table: string, target_columns: list<string>, on_delete: string}>
     */
    private function foreignKeys(): array
    {
        $raw = DB::select(
            'SELECT con.oid AS constraint_oid, con.conname AS name, src.relname AS source_table, '
            .'tgt.relname AS target_table, src_col.attname AS source_column, '
            .'tgt_col.attname AS target_column, con.confdeltype AS on_delete '
            .'FROM pg_constraint con '
            .'JOIN pg_class src ON src.oid = con.conrelid '
            .'JOIN pg_class tgt ON tgt.oid = con.confrelid '
            .'JOIN pg_namespace src_ns ON src_ns.oid = src.relnamespace '
            .'JOIN pg_namespace tgt_ns ON tgt_ns.oid = tgt.relnamespace '
            .'JOIN LATERAL unnest(con.conkey) WITH ORDINALITY AS k(attnum, ord) ON true '
            .'JOIN pg_attribute src_col ON src_col.attrelid = src.oid AND src_col.attnum = k.attnum '
            .'JOIN LATERAL unnest(con.confkey) WITH ORDINALITY AS fk(attnum, ord) ON fk.ord = k.ord '
            .'JOIN pg_attribute tgt_col ON tgt_col.attrelid = tgt.oid AND tgt_col.attnum = fk.attnum '
            ."WHERE con.contype = 'f' AND src_ns.nspname = current_schema() AND tgt_ns.nspname = current_schema() "
            .'ORDER BY con.oid, k.ord'
        );

        /** @var array<string, array{name: string, source_table: string, source_columns: list<string>, target_table: string, target_columns: list<string>, on_delete: string}> $grouped */
        $grouped = [];

        foreach ($raw as $row) {
            /** @var array<string, mixed> $array */
            $array = (array) $row;
            $oid = (string) $array['constraint_oid'];
            $name = (string) $array['name'];
            $sourceTable = (string) $array['source_table'];
            $targetTable = (string) $array['target_table'];
            $sourceColumn = (string) $array['source_column'];
            $targetColumn = (string) $array['target_column'];
            $onDelete = (string) $array['on_delete'];

            if (isset($grouped[$oid]) === false) {
                $grouped[$oid] = [
                    'name' => $name,
                    'source_table' => $sourceTable,
                    'source_columns' => [],
                    'target_table' => $targetTable,
                    'target_columns' => [],
                    'on_delete' => $onDelete,
                ];
            }

            $grouped[$oid]['source_columns'][] = $sourceColumn;
            $grouped[$oid]['target_columns'][] = $targetColumn;
        }

        return array_values($grouped);
    }

    private function assertDatabaseStateMatchesManifest(string $status, int $total, int $present): void
    {
        if ($total === 0) {
            return;
        }

        if ($present === $total) {
            return;
        }

        if ($present === 0 && $status === 'cleaning') {
            return;
        }

        throw new RuntimeException('Database state does not match the Run manifest; refusing cleanup (ambiguous resource presence).');
    }

    /**
     * @param  list<array{type: string, id: string}>  $resources
     * @param  array<string, array<string, mixed>>  $rows
     * @param  list<array{name: string, source_table: string, source_columns: list<string>, target_table: string, target_columns: list<string>, on_delete: string}>  $foreignKeys
     */
    private function assertNoExternalReferences(
        array $resources,
        array $rows,
        array $foreignKeys,
        ContractFixtureDeletionPlanner $planner,
    ): void {
        $external = $this->findExternalReferences($resources, $rows, $foreignKeys, $planner);

        if ($external === []) {
            return;
        }

        $details = array_map(
            static fn (array $reference): string => sprintf(
                '%s (constraint %s, %d row%s)',
                $reference['table'],
                $reference['constraint'],
                $reference['count'],
                $reference['count'] === 1 ? '' : 's',
            ),
            $external,
        );

        throw new ContractFixtureCleanupBlockedException(
            'External rows reference fixture resources from this Run; refusing to delete any resource. Referencing tables: '.implode(', ', $details).'.'
        );
    }

    /**
     * @param  list<array{type: string, id: string}>  $resources
     * @param  array<string, array<string, mixed>>  $rows
     * @param  list<array{name: string, source_table: string, source_columns: list<string>, target_table: string, target_columns: list<string>, on_delete: string}>  $foreignKeys
     * @return list<array{table: string, constraint: string, count: int}>
     */
    private function findExternalReferences(
        array $resources,
        array $rows,
        array $foreignKeys,
        ContractFixtureDeletionPlanner $planner,
    ): array {
        $resourcesByType = [];
        foreach ($resources as $resource) {
            $resourcesByType[$resource['type']][] = $resource['id'];
        }

        $external = [];
        foreach ($foreignKeys as $foreignKey) {
            $targetType = ContractFixtureManifestValidator::typeForTable($foreignKey['target_table']);
            if ($targetType === null) {
                continue;
            }

            $targetIds = $resourcesByType[$targetType] ?? [];
            if ($targetIds === []) {
                continue;
            }

            /** @var array<string, list<string>> $tuples */
            $tuples = [];
            foreach ($targetIds as $targetId) {
                $row = $rows[ContractFixtureManifestValidator::resourceKey($targetType, $targetId)] ?? null;
                if ($row === null) {
                    continue;
                }

                $tupleKey = $planner->tupleKey($row, $foreignKey['target_columns']);
                if ($tupleKey === null || isset($tuples[$tupleKey])) {
                    continue;
                }

                $values = [];
                foreach ($foreignKey['target_columns'] as $column) {
                    $value = $row[$column] ?? null;
                    if (is_scalar($value) === false) {
                        throw new RuntimeException('A fixture resource row contains an unsupported FK value.');
                    }
                    $values[] = (string) $value;
                }
                $tuples[$tupleKey] = $values;
            }

            if ($tuples === []) {
                continue;
            }

            $sourceType = ContractFixtureManifestValidator::typeForTable($foreignKey['source_table']);
            $excludeIds = $sourceType !== null ? ($resourcesByType[$sourceType] ?? []) : [];
            $sourceColumns = $foreignKey['source_columns'];

            $query = DB::table($foreignKey['source_table']);

            if (count($sourceColumns) === 1) {
                $singleValues = [];
                foreach ($tuples as $values) {
                    $singleValues[] = $values[0];
                }
                $query->whereIn($sourceColumns[0], array_values(array_unique($singleValues)));
            } else {
                $query->where(function (QueryBuilder $nested) use ($tuples, $sourceColumns): void {
                    foreach ($tuples as $values) {
                        $nested->orWhere(function (QueryBuilder $tupleQuery) use ($sourceColumns, $values): void {
                            foreach ($sourceColumns as $position => $column) {
                                $tupleQuery->where($column, $values[$position]);
                            }
                        });
                    }
                });
            }

            if ($excludeIds !== []) {
                $query->whereNotIn('id', $excludeIds);
            }

            $count = (int) $query->count();
            if ($count > 0) {
                $external[] = [
                    'table' => $foreignKey['source_table'],
                    'constraint' => $foreignKey['name'],
                    'count' => $count,
                ];
            }
        }

        return $external;
    }

    /**
     * @param  array{type: string, id: string, table: string}|null  $resource
     */
    private function trigger(string $stage, ?array $resource): void
    {
        if ($this->failureInjector !== null) {
            ($this->failureInjector)($stage, $resource);
        }
    }
}
