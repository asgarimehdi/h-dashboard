<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Issue #2334 — the shipped production compose must not expose pgAdmin or
 * phpRedisAdmin by default, must not commit a pgAdmin password, and its Redis
 * instance (which holds cache, sessions and the queue) must persist with AOF
 * and have a bounded memory policy.
 */
class ProductionComposeHardeningTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function composeFiles(): array
    {
        $files = glob(base_path('docker-compose*.yml')) ?: [];
        sort($files);

        $this->assertNotEmpty($files, 'no docker-compose*.yml files found');

        return $files;
    }

    private function compose(string $file): string
    {
        $path = str_starts_with($file, '/') ? $file : base_path($file);
        $contents = file_get_contents($path);

        $this->assertIsString($contents, "{$file} must be readable");

        return $contents;
    }

    /**
     * Extract a top-level service block (2-space indented key) from a compose file.
     */
    private function serviceBlock(string $yaml, string $service): ?string
    {
        if (! preg_match('/^  '.preg_quote($service, '/').':\s*$/m', $yaml, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $start = $match[0][1] + strlen($match[0][0]);
        $rest = substr($yaml, $start);

        if (preg_match('/^(?:  \S|\S)/m', $rest, $next, PREG_OFFSET_CAPTURE)) {
            return substr($rest, 0, $next[0][1]);
        }

        return $rest;
    }

    private function isToolsProfileGated(string $block): bool
    {
        return preg_match('/^\s+profiles:\s*\n(?:\s+-\s*["\']?tools["\']?\s*\n?)+/m', $block) === 1;
    }

    public function test_admin_uis_are_profile_gated_and_never_carry_a_literal_password(): void
    {
        $definitions = [];

        foreach ($this->composeFiles() as $file) {
            $yaml = $this->compose($file);

            foreach (['pgadmin', 'phpredisadmin'] as $service) {
                $block = $this->serviceBlock($yaml, $service);

                if ($block === null) {
                    continue;
                }

                $definitions[$service][] = [$file, $block];

                $this->assertTrue(
                    $this->isToolsProfileGated($block),
                    "{$file}: admin UI service '{$service}' must be gated behind the explicit 'tools' profile"
                );
            }

            preg_match_all('/^\s*PGADMIN_DEFAULT_PASSWORD:\s*(.+?)\s*$/m', $yaml, $passwords);

            foreach ($passwords[1] as $value) {
                $this->assertMatchesRegularExpression(
                    '/^\$\{PGADMIN_DEFAULT_PASSWORD(?::\?[^}]*)?\}$/',
                    trim($value),
                    "{$file}: PGADMIN_DEFAULT_PASSWORD must come from the environment with no literal or default value"
                );
            }
        }

        foreach (['pgadmin', 'phpredisadmin'] as $service) {
            $this->assertArrayHasKey($service, $definitions, "admin UI service '{$service}' must remain available behind the opt-in tools profile");
        }
    }

    public function test_redis_hardens_persistence_and_memory_policy_in_shipped_composes(): void
    {
        $checked = 0;

        foreach ($this->composeFiles() as $file) {
            $yaml = $this->compose($file);
            $block = $this->serviceBlock($yaml, 'redis');

            if ($block === null) {
                continue;
            }

            $checked++;

            $this->assertMatchesRegularExpression(
                '/["\']?--appendonly["\']?\s*[,\s\-]+\s*["\']?yes["\']?/i',
                $block,
                "{$file}: Redis must enable AOF (--appendonly yes)"
            );
            $this->assertMatchesRegularExpression(
                '/["\']?--appendfsync["\']?\s*[,\s\-]+\s*["\']?everysec["\']?/i',
                $block,
                "{$file}: Redis AOF must use the explicit everysec fsync policy"
            );
            $this->assertMatchesRegularExpression(
                '/["\']?--maxmemory["\']?\s*[,\s\-]+\s*["\']?(?:\$\{REDIS_MAXMEMORY:-[1-9]\d*[a-z]+\}|[1-9]\d*[a-z]+)["\']?/i',
                $block,
                "{$file}: Redis must set a non-zero --maxmemory bound"
            );
            $this->assertMatchesRegularExpression(
                '/["\']?--maxmemory-policy["\']?\s*[,\s\-]+\s*["\']?volatile-lru["\']?/i',
                $block,
                "{$file}: Redis must evict volatile keys with volatile-lru"
            );
        }

        $this->assertGreaterThanOrEqual(2, $checked, 'expected both pgsql compose files to define Redis');
    }

    public function test_install_guide_documents_aof_memory_tradeoff_and_optional_admin_tools(): void
    {
        $guide = file_get_contents(base_path('install-guid.md'));
        $this->assertIsString($guide, 'install-guid.md must be readable');

        $start = strpos($guide, '## 5. ');
        $this->assertNotFalse($start, 'install-guid.md has no `## 5. ` heading');
        $end = strpos($guide, '## 6. ', $start);
        $this->assertNotFalse($end, 'install-guid.md has no `## 6. ` heading after `## 5. `');

        $section = substr($guide, $start, $end - $start);

        foreach (['appendonly', 'maxmemory', 'volatile-lru', 'PGADMIN_DEFAULT_PASSWORD'] as $needle) {
            $this->assertStringContainsString($needle, $section, "install-guid.md §5 must document {$needle}");
        }

        $this->assertStringContainsString('docker-compose-pgsql-tools.yml', $section, 'install-guid.md §5 must document the optional tools override');
        $this->assertStringContainsString('--profile tools', $section, 'install-guid.md §5 must require the explicit tools profile');
    }
}
