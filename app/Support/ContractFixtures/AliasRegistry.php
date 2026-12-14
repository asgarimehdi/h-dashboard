<?php

namespace App\Support\ContractFixtures;

/**
 * Type-safe alias facade scoped to exactly one fixture run.
 */
class AliasRegistry
{
    public function __construct(
        private readonly RunRegistry $runs,
    ) {}

    public function register(string $runId, string $alias, string $type, string|int $id): void
    {
        $this->runs->registerAlias($runId, $alias, $type, $id);
    }

    /**
     * @return array{type: string, id: string}
     */
    public function resolve(string $runId, string $alias, ?string $expectedType = null): array
    {
        return $this->runs->resolveAlias($runId, $alias, $expectedType);
    }
}
