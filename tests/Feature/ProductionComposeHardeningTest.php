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

        if (preg_match('/^(?:  \S|(?![#\s])\S)/m', $rest, $next, PREG_OFFSET_CAPTURE)) {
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

    /**
     * @return list<string>
     */
    private function serviceNames(string $yaml): array
    {
        if (! preg_match('/^services:\s*\n(.*?)(?=^[^\s#]|\z)/ms', $yaml, $section)) {
            return [];
        }

        preg_match_all('/^  ([A-Za-z0-9_.-]+):\s*$/m', $section[1], $matches);

        return $matches[1];
    }

    /**
     * @return list<string>
     */
    private function portMappings(string $block): array
    {
        if (! preg_match('/^    ports:\s*\n((?:\s+-\s*.+\n?)+)/m', $block, $section)) {
            return [];
        }

        preg_match_all('/^\s+-\s*["\']?([^"\'\s]+)["\']?\s*$/m', $section[1], $ports);

        return array_values($ports[1]);
    }

    public function test_admin_ui_services_only_exist_in_the_optional_tools_override(): void
    {
        foreach ($this->composeFiles() as $file) {
            if (basename($file) === 'docker-compose-pgsql-tools.yml') {
                continue;
            }

            $yaml = $this->compose($file);

            foreach (['pgadmin', 'phpredisadmin'] as $service) {
                $this->assertNull(
                    $this->serviceBlock($yaml, $service),
                    "{$file}: admin UI service '{$service}' must only live in docker-compose-pgsql-tools.yml"
                );
            }
        }
    }

    public function test_tools_admin_images_are_digest_pinned_and_pullable(): void
    {
        $yaml = $this->compose('docker-compose-pgsql-tools.yml');

        foreach (['pgadmin', 'phpredisadmin'] as $service) {
            $block = $this->serviceBlock($yaml, $service);
            $this->assertNotNull($block, "docker-compose-pgsql-tools.yml must define '{$service}'");
            assert($block !== null);

            $this->assertTrue(
                $this->isToolsProfileGated($block),
                "docker-compose-pgsql-tools.yml: admin UI service '{$service}' must stay behind the opt-in tools profile"
            );
            $this->assertMatchesRegularExpression(
                '/^    image:\s*\S+@sha256:[0-9a-f]{64}\s*$/m',
                $block,
                "docker-compose-pgsql-tools.yml: admin UI service '{$service}' must keep a tagged, digest-pinned image"
            );
            $this->assertDoesNotMatchRegularExpression(
                '/^\s+pull_policy:\s*["\']?never["\']?\s*$/m',
                $block,
                "docker-compose-pgsql-tools.yml: admin UI service '{$service}' must remain pullable on a clean host"
            );
        }
    }

    public function test_digest_pinned_services_never_forbid_pulling(): void
    {
        $checked = 0;

        foreach ($this->composeFiles() as $file) {
            $yaml = $this->compose($file);

            foreach ($this->serviceNames($yaml) as $service) {
                $block = $this->serviceBlock($yaml, $service);
                $this->assertNotNull($block, "{$file}: could not read service '{$service}'");
                assert($block !== null);

                $image = null;
                if (preg_match('/^    image:\s*["\']?(\S+?)["\']?\s*$/m', $block, $match)) {
                    $image = $match[1];
                }

                if ($image === null || ! str_contains($image, '@sha256:')) {
                    continue;
                }

                $checked++;
                $this->assertDoesNotMatchRegularExpression(
                    '/^\s+pull_policy:\s*["\']?never["\']?\s*$/m',
                    $block,
                    "{$file}: digest-pinned service '{$service}' must not set pull_policy: never"
                );
            }
        }

        $this->assertGreaterThanOrEqual(4, $checked, 'expected both Redis services and both admin UIs to be digest-pinned');
    }

    public function test_compose_ports_are_localhost_only(): void
    {
        $checked = 0;

        foreach ($this->composeFiles() as $file) {
            $yaml = $this->compose($file);

            foreach ($this->serviceNames($yaml) as $service) {
                $block = $this->serviceBlock($yaml, $service);
                $this->assertNotNull($block, "{$file}: could not read service '{$service}'");
                assert($block !== null);

                foreach ($this->portMappings($block) as $mapping) {
                    $checked++;
                    $this->assertStringStartsWith(
                        '127.0.0.1:',
                        $mapping,
                        "{$file}: service '{$service}' port '{$mapping}' must bind to 127.0.0.1 only"
                    );
                }

                if ($service === 'pgadmin') {
                    $this->assertSame(['127.0.0.1:8082:80'], $this->portMappings($block));
                }

                if ($service === 'phpredisadmin') {
                    $this->assertSame(['127.0.0.1:8083:80'], $this->portMappings($block));
                }
            }
        }

        $this->assertGreaterThanOrEqual(6, $checked, 'expected localhost ports on PostGIS, Redis and both admin UIs');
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
