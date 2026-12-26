<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CacheInvalidationService implements CacheInvalidationServiceInterface
{
    /**
     * Pending namespace increments during a batch scope.
     *
     * @var array<string, true>
     */
    private array $pending = [];

    /**
     * Whether a batch scope is currently active.
     */
    private bool $batching = false;

    /**
     * Bump the version counter for a namespace.
     *
     * Cache keys follow the pattern: {namespace}:v{version}:{scopeHash}:{extra}
     * Incrementing the version makes all existing keys unreachable; they expire via TTL.
     *
     * When inside a batch scope, increments are collected and flushed once
     * at the end — repeated increments for the same namespace are deduplicated.
     */
    public function increment(string $namespace): int
    {
        if ($this->batching) {
            $this->pending[$namespace] = true;

            return $this->getVersion($namespace);
        }

        return $this->bump($namespace);
    }

    public function flushPending(): int
    {
        $count = count($this->pending);

        foreach (array_keys($this->pending) as $ns) {
            $this->bump($ns);
        }
        $this->pending = [];

        return $count;
    }

    /**
     * Bump a namespace version immediately and, when inside a transaction,
     * once more after that transaction commits.
     *
     * The immediate bump preserves read-after-write in the current request.
     * The deferred bump makes any payload a concurrent reader pinned under the
     * new version from a pre-commit snapshot unreachable after the commit.
     *
     * No deduplication state is kept: the service is bound as a singleton, so
     * per-service state could leak across requests/jobs and a rollback never
     * runs the after-commit callback that would clear it.
     */
    private function bump(string $namespace): int
    {
        $version = Cache::increment("{$namespace}_version");

        if (DB::transactionLevel() > 0) {
            $registration = new class
            {
                public bool $inProgress = true;
            };

            DB::afterCommit(function () use ($namespace, $registration) {
                // Some managers (e.g. RefreshDatabase's wrapper) run the
                // callback synchronously before DB::afterCommit returns. That
                // is not a real deferred commit boundary, so skip the second
                // bump to keep exactly one bump for a plain write.
                if ($registration->inProgress) {
                    return;
                }

                Cache::increment("{$namespace}_version");
            });

            $registration->inProgress = false;
        }

        return $version;
    }

    public function batch(\Closure $callback): mixed
    {
        $this->batching = true;
        $this->pending = [];

        try {
            $result = $callback();
        } finally {
            $this->flushPending();
            $this->batching = false;
        }

        return $result;
    }

    public function getVersion(string $namespace): int
    {
        return Cache::get("{$namespace}_version", 0);
    }

    public function cacheKey(string $namespace, string $scopeHash, string $extra = 'none'): string
    {
        $version = $this->getVersion($namespace);

        return "{$namespace}:v{$version}:{$scopeHash}:{$extra}";
    }

    public function remember(string $namespace, string $scopeHash, \Closure $callback, int $ttlMinutes = 60, array $extra = []): mixed
    {
        $extraHash = empty($extra) ? 'none' : md5(serialize($extra));
        $key = $this->cacheKey($namespace, $scopeHash, $extraHash);

        return Cache::remember($key, now()->addMinutes($ttlMinutes), $callback);
    }
}
