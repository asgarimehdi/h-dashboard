<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Issue #2323 — §5 of install-guid.md started the Docker stack before §6
 * created `.env`, yet `docker-compose-pgsql-.yml` interpolates
 * `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` and `REDIS_PASSWORD` from
 * `.env`, and `POSTGRES_PASSWORD` is only honoured on the first volume init.
 * Following the guide literally initialised the volume with blank/template
 * credentials that then mismatched the edited `.env`.
 *
 * Like the other InstallGuide* tests, this reads the SHIPPED text: an
 * out-of-order command in the guide is the failure mode.
 */
class InstallGuideComposeOrderTest extends TestCase
{
    private function guide(): string
    {
        $guide = file_get_contents(base_path('install-guid.md'));

        $this->assertIsString($guide, 'install-guid.md must be readable');

        return $guide;
    }

    private function environmentSection(): string
    {
        $guide = $this->guide();

        $start = strpos($guide, '## 6. ');
        $this->assertNotFalse($start, 'install-guid.md has no `## 6. ` heading');

        $end = strpos($guide, '## 7. ', $start);
        $this->assertNotFalse($end, 'install-guid.md has no `## 7. ` heading after `## 6. `');

        return substr($guide, $start, $end - $start);
    }

    /**
     * Byte offset of the first `docker compose ... up -d` command in the guide.
     */
    private function firstComposeUpOffset(string $guide): int
    {
        $this->assertSame(
            1,
            preg_match('/^docker compose -f docker-compose-pgsql-\.yml up -d$/m', $guide, $matches, PREG_OFFSET_CAPTURE),
            'install-guid.md must contain the compose up command exactly once'
        );

        return $matches[0][1];
    }

    public function test_env_is_created_and_template_passwords_changed_before_first_compose_up(): void
    {
        $guide = $this->guide();

        $envCreated = strpos($guide, 'cp .env.example.pgsql .env');
        $this->assertNotFalse($envCreated, 'install-guid.md must create .env from the template');

        $warning = strpos($guide, 'Change the template passwords before the first `up`.');
        $this->assertNotFalse($warning, 'the first-volume-init password warning is missing');

        $firstUp = $this->firstComposeUpOffset($guide);

        $this->assertTrue(
            $envCreated < $warning && $warning < $firstUp,
            '.env creation and the template-password warning must precede the first compose up'
        );
    }

    public function test_migrate_and_seed_follow_a_running_stack(): void
    {
        $guide = $this->guide();
        $firstUp = $this->firstComposeUpOffset($guide);

        foreach (['php artisan migrate --force', 'php artisan db:seed --force'] as $command) {
            $offset = strpos($guide, $command);

            $this->assertNotFalse($offset, "install-guid.md is missing `{$command}`");
            $this->assertTrue(
                $firstUp < $offset,
                "`{$command}` must run after the first compose up"
            );
        }
    }

    public function test_every_compose_interpolation_variable_is_covered_in_the_env_step(): void
    {
        $compose = file_get_contents(base_path('docker-compose-pgsql-.yml'));
        $this->assertIsString($compose, 'docker-compose-pgsql-.yml must be readable');

        preg_match_all('/\$\{([A-Z0-9_]+)\}/', $compose, $matches);
        $variables = array_values(array_unique($matches[1]));

        $this->assertNotEmpty($variables, 'docker-compose-pgsql-.yml should interpolate .env variables');

        $envSection = $this->environmentSection();

        foreach ($variables as $variable) {
            $this->assertMatchesRegularExpression(
                '/^'.$variable.'=/m',
                $envSection,
                "§6 must assign {$variable}, which the compose file interpolates from .env"
            );
        }
    }

    public function test_first_volume_init_warning_is_retained(): void
    {
        $guide = $this->guide();

        $warning = strpos($guide, 'POSTGRES_PASSWORD');
        $this->assertNotFalse($warning, 'the POSTGRES_PASSWORD first-init warning was removed');

        $this->assertStringContainsString('only applies on FIRST init', $guide);
        $this->assertTrue(
            $warning < $this->firstComposeUpOffset($guide),
            'the first-init warning must appear before the first compose up'
        );
    }
}
