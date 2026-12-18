<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Issue #1998 — env templates must not drift on session config.
 *
 * Two shipped templates disagreed on session payload encryption: `.env.example`
 * had `SESSION_ENCRYPT=true` while `.env.example.pgsql` (the template the
 * production install guide copies) still carried `false` — an old opt-out of
 * the plan-011 security decision, undocumented and contrary to the
 * `config/session.php` default. `.env.example` also set `SESSION_DRIVER` twice
 * (`file` at the top, `redis` further down): dotenv lets the LAST assignment
 * win, so the first line was dead and editing it silently did nothing.
 *
 * The owner's decision (issue comment, 2026-12-02) is `SESSION_ENCRYPT=true`
 * and `SESSION_DRIVER=redis`. These tests pin that across every template so a
 * newly added one cannot reintroduce the drift; they read the SHIPPED files,
 * because a template nobody asserts on is exactly how this happened.
 */
class EnvTemplateConsistencyTest extends TestCase
{
    /**
     * Every git-tracked env template. `.env.example.mysql` went with the dead
     * MySQL install path (#1986).
     */
    private const TEMPLATES = [
        '.env.example',
        '.env.example.pgsql',
        '.env-example-github',
        '.env.testing',
        '.env.e2e.example',
    ];

    public function test_every_env_template_sets_session_driver_exactly_once(): void
    {
        foreach (self::TEMPLATES as $template) {
            $contents = file_get_contents(base_path($template));

            $this->assertIsString($contents, "{$template} must be readable");
            $this->assertSame(
                1,
                preg_match_all('/^SESSION_DRIVER=/m', $contents),
                "{$template} must set SESSION_DRIVER exactly once (a duplicate is dead: the last line wins)"
            );
        }
    }

    public function test_every_env_template_pins_the_same_session_encryption(): void
    {
        $values = [];

        foreach (self::TEMPLATES as $template) {
            $contents = file_get_contents(base_path($template));

            $this->assertIsString($contents, "{$template} must be readable");
            $this->assertSame(
                1,
                preg_match_all('/^SESSION_ENCRYPT=(\w+)$/m', $contents, $matches),
                "{$template} must set SESSION_ENCRYPT exactly once"
            );

            $values[$template] = $matches[1][0];
        }

        $this->assertSame(
            ['true'],
            array_values(array_unique($values)),
            'every env template must pin SESSION_ENCRYPT to the same value'
        );
    }

    public function test_the_session_encryption_pin_matches_the_config_default(): void
    {
        $config = file_get_contents(base_path('config/session.php'));

        $this->assertIsString($config, 'config/session.php must be readable');
        $this->assertStringContainsString("env('SESSION_ENCRYPT', true)", $config);
    }

    /**
     * Issue #2195 — the five templates must describe the same shared map
     * gateway, and no template may pin a public tile provider as an override.
     * A non-empty TILE_URL_TEMPLATE wins over MAP_SERVER_*, so leaving the
     * public OSM URL in the e2e template silently kept E2E off the on-prem
     * /tiles gateway.
     */
    public function test_every_env_template_uses_the_shared_map_gateway_contract(): void
    {
        $expected = [
            'MAP_SERVER_IP' => '127.0.0.1',
            'MAP_SERVER_SCHEME' => 'http',
            'MAP_TILES_PORT' => '8080',
            'MAP_TILES_PATH' => '/tiles',
            'MAP_ROUTING_PORT' => '8080',
            'MAP_ROUTING_PATH' => '/routing',
            'MAP_GEOCODING_PORT' => '8080',
            'MAP_GEOCODING_PATH' => '/nominatim',
        ];

        foreach (self::TEMPLATES as $template) {
            $contents = file_get_contents(base_path($template));

            $this->assertIsString($contents, "{$template} must be readable");

            foreach ($expected as $key => $value) {
                $this->assertSame(
                    1,
                    preg_match_all('/^'.preg_quote($key, '/').'=(.*)$/m', $contents, $matches),
                    "{$template} must set {$key} exactly once"
                );
                $this->assertSame($value, trim($matches[1][0]), "{$template} must pin {$key}={$value}");
            }

            $this->assertSame(
                1,
                preg_match_all('/^TILE_URL_TEMPLATE=(.*)$/m', $contents, $matches),
                "{$template} must set TILE_URL_TEMPLATE exactly once"
            );
            $this->assertSame(
                '',
                trim($matches[1][0]),
                "{$template} must leave TILE_URL_TEMPLATE empty so the shared gateway is used"
            );
            $this->assertStringNotContainsString(
                'tile.openstreetmap.org',
                $contents,
                "{$template} must not pin a public tile provider as an override"
            );
        }
    }

    /**
     * Issue #2348 — the generic template and the production pgsql template
     * drifted on database username, timezone and Sanctum keys. Both are shipped
     * starting points, so a key present in one must not be absent from the other.
     */
    public function test_generic_and_production_templates_share_timezone_database_user_and_sanctum_contract(): void
    {
        foreach (['.env.example', '.env.example.pgsql'] as $template) {
            $contents = (string) file_get_contents(base_path($template));

            foreach ([
                'APP_TIMEZONE=Asia/Tehran',
                'DB_USERNAME=h_dashboard',
                'SANCTUM_TOKEN_EXPIRATION=1440',
                'SANCTUM_MAX_TOKENS_PER_USER=10',
            ] as $line) {
                $this->assertSame(
                    1,
                    preg_match_all('/^'.preg_quote($line, '/').'$/m', $contents),
                    "{$template} must set {$line} exactly once"
                );
            }

            $this->assertSame(
                1,
                preg_match_all('/^SANCTUM_STATEFUL_DOMAINS=/m', $contents),
                "{$template} must expose SANCTUM_STATEFUL_DOMAINS exactly once"
            );
        }

        $pgsql = (string) file_get_contents(base_path('.env.example.pgsql'));

        $this->assertMatchesRegularExpression(
            '/^SANCTUM_STATEFUL_DOMAINS=$/m',
            $pgsql,
            '.env.example.pgsql must leave SANCTUM_STATEFUL_DOMAINS empty: only extra origins belong there'
        );
    }
}
