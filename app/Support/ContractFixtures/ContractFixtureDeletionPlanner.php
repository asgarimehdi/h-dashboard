<?php

namespace App\Support\ContractFixtures;

use RuntimeException;

/**
 * Derives a reverse-dependency deletion order from live FK metadata.
 *
 * Only exact resources listed in the manifest are ordered or returned. An FK
 * dependency edge from a referencing row to a referenced row means the
 * referencing row is deleted first.
 */
final class ContractFixtureDeletionPlanner
{
    /** @var array<string, int> */
    private const TYPE_PRIORITY = [
        'membership' => 0,
        'account' => 1,
        'person' => 2,
        'unit' => 3,
        'tahsil' => 4,
        'estekhdam' => 5,
        'radif' => 6,
        'semat' => 7,
    ];

    /**
     * @param  list<array{type: string, id: string}>  $resources
     * @param  list<array{name: string, source_table: string, source_columns: list<string>, target_table: string, target_columns: list<string>, on_delete: string}>  $foreignKeys
     * @param  array<string, array<string, mixed>>  $rows  Keyed by `<type>:<id>`.
     * @return list<array{type: string, id: string, table: string}>
     */
    public function plan(array $resources, array $foreignKeys, array $rows): array
    {
        /** @var array<string, array{type: string, id: string, table: string, index: int}> $indexed */
        $indexed = [];
        $byType = [];

        foreach ($resources as $index => $resource) {
            $key = ContractFixtureManifestValidator::resourceKey($resource['type'], $resource['id']);
            if (isset($indexed[$key])) {
                throw new RuntimeException('Manifest contains a duplicate resource identity.');
            }

            $indexed[$key] = [
                'type' => $resource['type'],
                'id' => $resource['id'],
                'table' => ContractFixtureManifestValidator::tableForType($resource['type']),
                'index' => $index,
            ];
            $byType[$resource['type']][] = $key;
        }

        /** @var array<string, array<string, true>> $adjacency */
        $adjacency = [];
        /** @var array<string, int> $indegree */
        $indegree = [];
        foreach (array_keys($indexed) as $key) {
            $adjacency[$key] = [];
            $indegree[$key] = 0;
        }

        foreach ($foreignKeys as $foreignKey) {
            $sourceType = ContractFixtureManifestValidator::typeForTable($foreignKey['source_table']);
            $targetType = ContractFixtureManifestValidator::typeForTable($foreignKey['target_table']);

            if ($sourceType === null || $targetType === null) {
                continue;
            }

            $sourceKeys = $byType[$sourceType] ?? [];
            $targetKeys = $byType[$targetType] ?? [];
            if ($sourceKeys === [] || $targetKeys === []) {
                continue;
            }

            /** @var array<string, string> $targetByTuple */
            $targetByTuple = [];
            foreach ($targetKeys as $targetKey) {
                $targetRow = $rows[$targetKey] ?? throw new RuntimeException('Fixture resource row is missing for deletion planning.');
                $tuple = $this->tupleKey($targetRow, $foreignKey['target_columns']);
                if ($tuple !== null) {
                    $targetByTuple[$tuple] = $targetKey;
                }
            }

            foreach ($sourceKeys as $sourceKey) {
                $sourceRow = $rows[$sourceKey] ?? throw new RuntimeException('Fixture resource row is missing for deletion planning.');
                $tuple = $this->tupleKey($sourceRow, $foreignKey['source_columns']);
                if ($tuple === null) {
                    continue;
                }

                $targetKey = $targetByTuple[$tuple] ?? null;
                if ($targetKey === null || $targetKey === $sourceKey) {
                    continue;
                }

                if (isset($adjacency[$sourceKey][$targetKey])) {
                    continue;
                }

                $adjacency[$sourceKey][$targetKey] = true;
                $indegree[$targetKey]++;
            }
        }

        $based = $indexed;
        $remaining = $indegree;
        $ordered = [];

        while (count($ordered) < count($indexed)) {
            $ready = [];
            foreach ($remaining as $key => $degree) {
                if ($degree === 0 && isset($adjacency[$key])) {
                    $ready[] = $key;
                }
            }

            if ($ready === []) {
                throw new RuntimeException('Fixture deletion dependencies contain a cycle; refusing cleanup.');
            }

            usort($ready, static function (string $left, string $right) use ($based): int {
                $leftPriority = self::TYPE_PRIORITY[$based[$left]['type']] ?? 99;
                $rightPriority = self::TYPE_PRIORITY[$based[$right]['type']] ?? 99;

                return [$leftPriority, $based[$left]['index']] <=> [$rightPriority, $based[$right]['index']];
            });

            $selected = $ready[0];
            unset($remaining[$selected]);

            $ordered[] = [
                'type' => $based[$selected]['type'],
                'id' => $based[$selected]['id'],
                'table' => $based[$selected]['table'],
            ];

            foreach (array_keys($adjacency[$selected]) as $targetKey) {
                if (isset($remaining[$targetKey]) === false) {
                    continue;
                }

                $remaining[$targetKey]--;
            }
        }

        return $ordered;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $columns
     */
    public function tupleKey(array $row, array $columns): ?string
    {
        $values = [];

        foreach ($columns as $column) {
            if (array_key_exists($column, $row) === false) {
                throw new RuntimeException('Fixture resource row is missing an FK column.');
            }

            $value = $row[$column];
            if ($value === null) {
                return null;
            }

            if (is_scalar($value) === false) {
                throw new RuntimeException('Fixture resource row contains an unsupported FK value.');
            }

            $values[] = (string) $value;
        }

        return implode("\x1f", $values);
    }
}
