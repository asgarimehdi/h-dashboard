<?php

namespace App\Support\ContractFixtures;

use JsonException;
use RuntimeException;

/**
 * Persists one private manifest per fixture run.
 *
 * The registry only records resources explicitly reported by the creator.
 * It never discovers or deletes records by query, timestamp, or table prefix.
 */
class RunRegistry
{
    public function __construct(
        private readonly string $rootPath,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function create(): array
    {
        $this->ensureRootDirectory();

        do {
            $runId = bin2hex(random_bytes(16));
            $runPath = $this->runPath($runId);
        } while (file_exists($runPath));

        if (mkdir($runPath, 0700) === false) {
            throw new RuntimeException('Could not create an isolated contract-fixture run directory.');
        }

        $manifest = [
            'schema_version' => 1,
            'run_id' => $runId,
            'status' => 'preparing',
            'created_at' => gmdate(DATE_ATOM),
            'updated_at' => gmdate(DATE_ATOM),
            'resources' => [],
            'aliases' => [],
        ];

        try {
            $this->writeManifest($runId, $manifest);
        } catch (\Throwable $exception) {
            @rmdir($runPath);
            throw $exception;
        }

        return $manifest;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $runId): array
    {
        return $this->readManifest($runId);
    }

    public function recordResource(string $runId, string $type, string|int $id): void
    {
        $this->mutate($runId, function (array $manifest) use ($type, $id): array {
            $this->assertPreparing($manifest);
            $this->assertIdentifier($type, 'resource type');
            $normalizedId = (string) $id;

            if ($normalizedId === '') {
                throw new RuntimeException('A fixture resource ID cannot be empty.');
            }

            foreach ($manifest['resources'] as $resource) {
                if ($resource['type'] === $type && (string) $resource['id'] === $normalizedId) {
                    throw new RuntimeException('This resource is already recorded in the run manifest.');
                }
            }

            $manifest['resources'][] = ['type' => $type, 'id' => $normalizedId];

            return $manifest;
        });
    }

    public function registerAlias(string $runId, string $alias, string $type, string|int $id): void
    {
        $this->mutate($runId, function (array $manifest) use ($alias, $type, $id): array {
            $this->assertPreparing($manifest);
            $this->assertIdentifier($alias, 'alias');
            $this->assertIdentifier($type, 'alias type');
            $normalizedId = (string) $id;

            if ($normalizedId === '') {
                throw new RuntimeException('An alias target ID cannot be empty.');
            }

            if (array_key_exists($alias, $manifest['aliases'])) {
                throw new RuntimeException("Alias [{$alias}] is already registered for this run.");
            }

            $resourceExists = false;

            foreach ($manifest['resources'] as $resource) {
                if ($resource['type'] === $type && (string) $resource['id'] === $normalizedId) {
                    $resourceExists = true;
                    break;
                }
            }

            if ($resourceExists === false) {
                throw new RuntimeException('An alias can only reference a resource recorded in the same run.');
            }

            $manifest['aliases'][$alias] = ['type' => $type, 'id' => $normalizedId];

            return $manifest;
        });
    }

    /**
     * Record a complete run's resources and aliases in one atomic manifest write.
     *
     * This is used by transactional builders: either every exact identity is
     * published or none are, so a rolled-back database transaction can never
     * leave a partially populated manifest behind.
     *
     * @param  list<array{type: string, id: string|int}>  $resources
     * @param  array<string, array{type: string, id: string|int}>  $aliases
     */
    public function recordRun(string $runId, array $resources, array $aliases): void
    {
        $this->mutate($runId, function (array $manifest) use ($resources, $aliases): array {
            $this->assertPreparing($manifest);

            foreach ($resources as $resource) {
                $type = $resource['type'];
                $normalizedId = (string) $resource['id'];
                $this->assertIdentifier($type, 'resource type');

                if ($normalizedId === '') {
                    throw new RuntimeException('A fixture resource ID cannot be empty.');
                }

                foreach ($manifest['resources'] as $existing) {
                    if ($existing['type'] === $type && (string) $existing['id'] === $normalizedId) {
                        throw new RuntimeException('This resource is already recorded in the run manifest.');
                    }
                }

                $manifest['resources'][] = ['type' => $type, 'id' => $normalizedId];
            }

            foreach ($aliases as $alias => $target) {
                $this->assertIdentifier($alias, 'alias');
                $type = $target['type'];
                $normalizedId = (string) $target['id'];
                $this->assertIdentifier($type, 'alias type');

                if ($normalizedId === '') {
                    throw new RuntimeException('An alias target ID cannot be empty.');
                }

                if (array_key_exists($alias, $manifest['aliases'])) {
                    throw new RuntimeException("Alias [{$alias}] is already registered for this run.");
                }

                $resourceExists = false;

                foreach ($manifest['resources'] as $existing) {
                    if ($existing['type'] === $type && (string) $existing['id'] === $normalizedId) {
                        $resourceExists = true;
                        break;
                    }
                }

                if ($resourceExists === false) {
                    throw new RuntimeException('An alias can only reference a resource recorded in the same run.');
                }

                $manifest['aliases'][$alias] = ['type' => $type, 'id' => $normalizedId];
            }

            return $manifest;
        });
    }

    /**
     * @return array{type: string, id: string}
     */
    public function resolveAlias(string $runId, string $alias, ?string $expectedType = null): array
    {
        $this->assertIdentifier($alias, 'alias');
        $manifest = $this->readManifest($runId);
        $target = $manifest['aliases'][$alias] ?? null;

        if (is_array($target) === false) {
            throw new RuntimeException("Alias [{$alias}] does not exist in this run.");
        }

        if ($expectedType !== null && $target['type'] !== $expectedType) {
            throw new RuntimeException("Alias [{$alias}] is not of expected type [{$expectedType}].");
        }

        return $target;
    }

    public function markPrepared(string $runId): void
    {
        $this->changeStatus($runId, 'preparing', 'prepared');
    }

    public function markCleaning(string $runId): void
    {
        $this->changeStatus($runId, 'prepared', 'cleaning');
    }

    public function markCleanupFailed(string $runId): void
    {
        $this->changeStatus($runId, 'cleaning', 'cleanup_failed');
    }

    /**
     * Mark a preparing run as failed.
     *
     * When construction rolls back, `$discardRecords` clears every resource and
     * alias so the failed manifest cannot claim rows that no longer exist. When
     * the database commit already succeeded, keep the exact identities so a
     * later cleanup can still address only this run's rows.
     */
    public function markFailed(string $runId, bool $discardRecords = true, ?string $failureStage = null): void
    {
        $this->mutate($runId, function (array $manifest) use ($discardRecords, $failureStage): array {
            if ($manifest['status'] !== 'preparing') {
                throw new RuntimeException("Invalid run status transition from [{$manifest['status']}] to [failed].");
            }

            if ($discardRecords) {
                $manifest['resources'] = [];
                $manifest['aliases'] = [];
            }

            $manifest['status'] = 'failed';

            if ($failureStage !== null && $failureStage !== '') {
                if (preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/D', $failureStage) !== 1) {
                    throw new RuntimeException('Invalid fixture failure stage identifier.');
                }

                $manifest['failure_stage'] = $failureStage;
            }

            return $manifest;
        });
    }

    public function markCleaned(string $runId): void
    {
        $this->mutate($runId, function (array $manifest): array {
            if (in_array($manifest['status'], ['cleaning', 'cleanup_failed'], true) === false) {
                throw new RuntimeException("Invalid run status transition from [{$manifest['status']}] to [cleaned].");
            }

            $manifest['status'] = 'cleaned';

            return $manifest;
        });
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function assertPreparing(array $manifest): void
    {
        if ($manifest['status'] !== 'preparing') {
            throw new RuntimeException('Resources and aliases can only be changed while a run is preparing.');
        }
    }

    private function changeStatus(string $runId, string $expected, string $next): void
    {
        $this->mutate($runId, function (array $manifest) use ($expected, $next): array {
            if ($manifest['status'] !== $expected) {
                throw new RuntimeException("Invalid run status transition from [{$manifest['status']}] to [{$next}].");
            }

            $manifest['status'] = $next;

            return $manifest;
        });
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $callback
     */
    private function mutate(string $runId, callable $callback): void
    {
        $this->assertRunId($runId);
        $directory = $this->runPath($runId);
        $lockPath = $directory.'/.manifest.lock';
        $lock = @fopen($lockPath, 'c');

        if ($lock === false) {
            throw new RuntimeException('Could not lock the contract-fixture run manifest.');
        }

        try {
            if (flock($lock, LOCK_EX) === false) {
                throw new RuntimeException('Could not acquire the contract-fixture run manifest lock.');
            }

            $manifest = $this->readManifest($runId);
            $manifest = $callback($manifest);
            $manifest['updated_at'] = gmdate(DATE_ATOM);
            $this->writeManifest($runId, $manifest);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $runId): array
    {
        $this->assertRunId($runId);
        $path = $this->runPath($runId).'/manifest.json';

        if (is_file($path) === false) {
            throw new RuntimeException('Contract-fixture run manifest was not found.');
        }

        try {
            $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Contract-fixture run manifest is invalid JSON.', 0, $exception);
        }

        if (is_array($manifest) === false || ($manifest['run_id'] ?? null) !== $runId) {
            throw new RuntimeException('Contract-fixture run manifest identity is invalid.');
        }

        return $manifest;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function writeManifest(string $runId, array $manifest): void
    {
        $path = $this->runPath($runId).'/manifest.json';
        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';

        try {
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode contract-fixture run manifest.', 0, $exception);
        }

        if (file_put_contents($temporary, $json."\n", LOCK_EX) === false) {
            throw new RuntimeException('Could not write contract-fixture run manifest.');
        }

        @chmod($temporary, 0600);

        if (rename($temporary, $path) === false) {
            @unlink($temporary);
            throw new RuntimeException('Could not atomically publish contract-fixture run manifest.');
        }

        @chmod($path, 0600);
    }

    private function ensureRootDirectory(): void
    {
        if (is_dir($this->rootPath) === false && mkdir($this->rootPath, 0700, true) === false && is_dir($this->rootPath) === false) {
            throw new RuntimeException('Could not create the contract-fixture registry directory.');
        }

        @chmod($this->rootPath, 0700);
    }

    private function runPath(string $runId): string
    {
        $this->assertRunId($runId);

        return rtrim($this->rootPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$runId;
    }

    private function assertRunId(string $runId): void
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $runId) !== 1) {
            throw new RuntimeException('Invalid contract-fixture run ID.');
        }
    }

    private function assertIdentifier(string $value, string $label): void
    {
        // Fixture aliases are contract identifiers such as `U_A` or `UNIT_ROOT`;
        // resource types remain lowercase by convention.
        if (preg_match('/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/D', $value) !== 1) {
            throw new RuntimeException("Invalid {$label} identifier.");
        }
    }
}
