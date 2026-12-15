<?php

namespace App\Support\ContractFixtures;

use RuntimeException;

/**
 * Validates the exact manifest shape and cleanup eligibility of one Run.
 *
 * The manifest is the only source of deletable resource identities. This
 * validator never trusts caller-supplied resource IDs and fails closed on any
 * missing, unknown, inconsistent or non-canonical value.
 */
final class ContractFixtureManifestValidator
{
    /** @var array<string, string> */
    public const RESOURCE_TYPES = [
        'tahsil' => 'tahsils',
        'estekhdam' => 'estekhdams',
        'radif' => 'radifs',
        'semat' => 'semats',
        'unit' => 'units',
        'person' => 'persons',
        'account' => 'users',
        'membership' => 'user_units',
    ];

    /** @var list<string> */
    private const ROOT_KEYS = [
        'schema_version',
        'run_id',
        'status',
        'created_at',
        'updated_at',
        'resources',
        'aliases',
        'failure_stage',
        'cleanup',
    ];

    /** @var list<string> */
    private const CLEANUP_KEYS = [
        'attempts',
        'planned_count',
        'started_at',
        'last_attempt_at',
        'completed_at',
        'deleted_count',
        'last_failure_stage',
        'last_failed_at',
    ];

    /**
     * @param  array<array-key, mixed>  $manifest
     * @return array{valid: bool, errors: list<array{path: string, code: string, message: string}>}
     */
    public function validate(array $manifest, string $expectedRunId = ''): array
    {
        $errors = [];

        if (array_is_list($manifest)) {
            $this->error($errors, '$', 'invalid_root', 'Manifest root must be a JSON object.');

            return ['valid' => false, 'errors' => $errors];
        }

        foreach (array_keys($manifest) as $key) {
            if (is_string($key) === false || in_array($key, self::ROOT_KEYS, true) === false) {
                $this->error($errors, '$', 'unknown_field', 'Manifest contains an unknown top-level field.');
            }
        }

        if (($manifest['schema_version'] ?? null) !== 1) {
            $this->error($errors, '$.schema_version', 'unsupported_schema', 'Manifest schema_version must be exactly 1.');
        }

        $runId = $manifest['run_id'] ?? null;
        if (is_string($runId) === false || preg_match('/\A[a-f0-9]{32}\z/D', $runId) !== 1) {
            $this->error($errors, '$.run_id', 'invalid_run_id', 'Manifest run_id must be a 32-character lowercase hexadecimal Run ID.');
        } elseif ($expectedRunId !== '' && $runId !== $expectedRunId) {
            $this->error($errors, '$.run_id', 'run_id_mismatch', 'Manifest run_id does not match the requested Run ID.');
        }

        $status = $manifest['status'] ?? null;
        if (is_string($status) === false || in_array($status, ['preparing', 'prepared', 'failed', 'cleaning', 'cleanup_failed', 'cleaned'], true) === false) {
            $this->error($errors, '$.status', 'invalid_status', 'Manifest status is not a supported Run status.');
        }

        foreach (['created_at', 'updated_at'] as $field) {
            if (is_string($manifest[$field] ?? null) === false || trim((string) $manifest[$field]) === '') {
                $this->error($errors, '$.'.$field, 'invalid_timestamp', "Manifest {$field} must be a non-empty timestamp string.");
            }
        }

        $resources = $manifest['resources'] ?? null;
        /** @var array<string, true> $resourceKeys */
        $resourceKeys = [];

        if (is_array($resources) === false || array_is_list($resources) === false) {
            $this->error($errors, '$.resources', 'invalid_resources', 'Manifest resources must be a JSON list.');
        } else {
            foreach ($resources as $index => $resource) {
                $path = '$.resources['.$index.']';

                if (is_array($resource) === false || array_is_list($resource)) {
                    $this->error($errors, $path, 'invalid_resource', 'Each manifest resource must be an object.');

                    continue;
                }

                if (array_keys($resource) !== ['type', 'id']) {
                    $this->error($errors, $path, 'invalid_resource_fields', 'Each manifest resource must contain exactly type and id.');
                }

                $type = $resource['type'] ?? null;
                $id = $resource['id'] ?? null;

                if (is_string($type) === false || array_key_exists($type, self::RESOURCE_TYPES) === false) {
                    $this->error($errors, $path.'.type', 'unsupported_resource_type', 'Manifest resource type is unsupported.');
                }

                if (is_string($id) === false || $this->isCanonicalPositiveId($id) === false) {
                    $this->error($errors, $path.'.id', 'invalid_resource_id', 'Manifest resource id must be a canonical positive integer string.');
                } elseif (is_string($type) === true && array_key_exists($type, self::RESOURCE_TYPES) === true) {
                    $key = $type.':'.$id;
                    if (isset($resourceKeys[$key])) {
                        $this->error($errors, $path, 'duplicate_resource', 'Manifest contains a duplicate resource identity.');
                    }
                    $resourceKeys[$key] = true;
                }
            }
        }

        $aliases = $manifest['aliases'] ?? null;
        if (is_array($aliases) === false) {
            $this->error($errors, '$.aliases', 'invalid_aliases', 'Manifest aliases must be a JSON object.');
        } else {
            if ($aliases !== [] && array_is_list($aliases)) {
                $this->error($errors, '$.aliases', 'invalid_aliases', 'Manifest aliases must be a JSON object keyed by alias.');
            }

            foreach ($aliases as $alias => $target) {
                $path = '$.aliases.'.$alias;

                if (is_string($alias) === false || preg_match('/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/D', $alias) !== 1) {
                    $this->error($errors, $path, 'invalid_alias', 'Manifest alias name is invalid.');
                }

                if (is_array($target) === false || array_is_list($target)) {
                    $this->error($errors, $path, 'invalid_alias_target', 'Manifest alias target must be an object.');

                    continue;
                }

                if (array_keys($target) !== ['type', 'id']) {
                    $this->error($errors, $path, 'invalid_alias_fields', 'Manifest alias target must contain exactly type and id.');
                }

                $type = $target['type'] ?? null;
                $id = $target['id'] ?? null;

                if (is_string($type) === false || array_key_exists($type, self::RESOURCE_TYPES) === false) {
                    $this->error($errors, $path.'.type', 'unsupported_resource_type', 'Manifest alias target type is unsupported.');
                }

                if (is_string($id) === false || $this->isCanonicalPositiveId($id) === false) {
                    $this->error($errors, $path.'.id', 'invalid_resource_id', 'Manifest alias target id must be a canonical positive integer string.');
                } elseif (is_string($type) === true && array_key_exists($type, self::RESOURCE_TYPES) === true) {
                    if (isset($resourceKeys[$type.':'.$id]) === false) {
                        $this->error($errors, $path, 'alias_outside_resources', 'Manifest alias target is not a resource recorded in this Run.');
                    }
                }
            }
        }

        if (array_key_exists('failure_stage', $manifest)) {
            $failureStage = $manifest['failure_stage'];
            if (is_string($failureStage) === false || preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/D', $failureStage) !== 1) {
                $this->error($errors, '$.failure_stage', 'invalid_failure_stage', 'Manifest failure_stage identifier is invalid.');
            }
        }

        if (array_key_exists('cleanup', $manifest)) {
            $this->validateCleanupMetadata($manifest['cleanup'], $errors);
        }

        if ($errors === [] && is_string($status) === true && is_array($resources) === true && is_array($aliases) === true) {
            $this->validateStatusSemantics($status, $manifest, $resources, $aliases, $errors);
        }

        return ['valid' => $errors === [], 'errors' => $errors];
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     */
    public function assertValid(array $manifest, string $expectedRunId = ''): void
    {
        $result = $this->validate($manifest, $expectedRunId);

        if ($result['valid'] === false) {
            $messages = array_map(
                static fn (array $issue): string => $issue['path'].': '.$issue['message'],
                array_slice($result['errors'], 0, 5),
            );

            throw new RuntimeException('Contract-fixture run manifest validation failed: '.implode(' ', $messages));
        }
    }

    public static function tableForType(string $type): string
    {
        return self::RESOURCE_TYPES[$type] ?? throw new RuntimeException('Unsupported fixture resource type.');
    }

    public static function typeForTable(string $table): ?string
    {
        $type = array_search($table, self::RESOURCE_TYPES, true);

        return is_string($type) ? $type : null;
    }

    public static function resourceKey(string $type, string $id): string
    {
        return $type.':'.$id;
    }

    private function isCanonicalPositiveId(string $id): bool
    {
        if (preg_match('/\A[1-9][0-9]{0,18}\z/D', $id) !== 1) {
            return false;
        }

        return (string) (int) $id === $id && (int) $id > 0;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<mixed>  $resources
     * @param  array<mixed>  $aliases
     * @param  list<array{path: string, code: string, message: string}>  $errors
     */
    private function validateStatusSemantics(
        string $status,
        array $manifest,
        array $resources,
        array $aliases,
        array &$errors,
    ): void {
        if ($status === 'preparing') {
            $this->error($errors, '$.status', 'not_cleanable', 'A preparing Run cannot be cleaned.');

            return;
        }

        if ($status === 'prepared') {
            if ($resources === []) {
                $this->error($errors, '$.resources', 'empty_resources', 'A prepared Run must record its exact resources.');
            }

            if ($aliases === []) {
                $this->error($errors, '$.aliases', 'empty_aliases', 'A prepared Run must record its exact aliases.');
            }

            return;
        }

        if ($status === 'failed') {
            $failureStage = $manifest['failure_stage'] ?? null;

            if (is_string($failureStage) === false || $failureStage === '') {
                $this->error($errors, '$.failure_stage', 'ambiguous_failed_run', 'A failed Run must record its failure_stage before cleanup can prove what remains.');

                return;
            }

            if ($failureStage === 'after_commit') {
                if ($resources === []) {
                    $this->error($errors, '$.resources', 'ambiguous_failed_run', 'A failed after_commit Run must record the exact committed resources.');
                }

                return;
            }

            if ($resources !== [] || $aliases !== []) {
                $this->error($errors, '$.resources', 'ambiguous_failed_run', 'A failed Run before commit must not claim remaining resources.');
            }
        }
    }

    /**
     * @param  list<array{path: string, code: string, message: string}>  $errors
     */
    private function validateCleanupMetadata(mixed $cleanup, array &$errors): void
    {
        if (is_array($cleanup) === false || ($cleanup !== [] && array_is_list($cleanup))) {
            $this->error($errors, '$.cleanup', 'invalid_cleanup_metadata', 'Manifest cleanup metadata must be an object.');

            return;
        }

        foreach (array_keys($cleanup) as $key) {
            if (is_string($key) === false || in_array($key, self::CLEANUP_KEYS, true) === false) {
                $this->error($errors, '$.cleanup', 'unknown_cleanup_field', 'Manifest cleanup metadata contains an unknown field.');
            }
        }

        foreach (['attempts', 'planned_count', 'deleted_count'] as $field) {
            if (array_key_exists($field, $cleanup) && (is_int($cleanup[$field]) === false || $cleanup[$field] < 0)) {
                $this->error($errors, '$.cleanup.'.$field, 'invalid_cleanup_metadata', "Manifest cleanup {$field} must be a non-negative integer.");
            }
        }

        foreach (['started_at', 'last_attempt_at'] as $field) {
            if (array_key_exists($field, $cleanup) && (is_string($cleanup[$field]) === false || trim($cleanup[$field]) === '')) {
                $this->error($errors, '$.cleanup.'.$field, 'invalid_cleanup_metadata', "Manifest cleanup {$field} must be a non-empty timestamp string.");
            }
        }

        foreach (['completed_at', 'last_failed_at'] as $field) {
            if (array_key_exists($field, $cleanup) && $cleanup[$field] !== null && is_string($cleanup[$field]) === false) {
                $this->error($errors, '$.cleanup.'.$field, 'invalid_cleanup_metadata', "Manifest cleanup {$field} must be a timestamp string or null.");
            }
        }

        if (array_key_exists('last_failure_stage', $cleanup)) {
            $stage = $cleanup['last_failure_stage'];
            if ($stage !== null && (is_string($stage) === false || preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/D', $stage) !== 1)) {
                $this->error($errors, '$.cleanup.last_failure_stage', 'invalid_cleanup_metadata', 'Manifest cleanup last_failure_stage is invalid.');
            }
        }
    }

    /**
     * @param  list<array{path: string, code: string, message: string}>  $errors
     */
    private function error(array &$errors, string $path, string $code, string $message): void
    {
        $errors[] = ['path' => $path, 'code' => $code, 'message' => $message];
    }
}
