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
}
