<?php

namespace App\Support\ContractFixtures;

use App\Support\Testing\ResolvedTestDatabase;
use RuntimeException;

/**
 * Fail-closed gate for local contract-fixture write operations.
 *
 * The caller must pass the effective database resolved by
 * TestDatabaseResolver, not values read directly from .env.
 */
class EnvironmentGuard
{
    public function assertSafe(
        string $applicationEnvironment,
        ResolvedTestDatabase $database,
        string $expectedDatabase,
        bool $confirmed,
    ): void {
        if (! $confirmed) {
            throw new RuntimeException('Explicit --confirm-test-environment confirmation is required.');
        }

        if ($applicationEnvironment !== 'testing') {
            throw new RuntimeException('Contract fixtures are only allowed when APP_ENV is exactly testing.');
        }

        $this->assertDatabaseTarget($database, $expectedDatabase);
    }

    /**
     * Validate the resolved target itself, independent of the caller's
     * confirmation/environment checks. The connection preflight reuses this
     * so the database-name allowlist has one definition.
     */
    public function assertDatabaseTarget(ResolvedTestDatabase $database, string $expectedDatabase): void
    {
        if ($expectedDatabase === '') {
            throw new RuntimeException('The expected test database name is not configured.');
        }

        if ($database->driver !== 'pgsql') {
            throw new RuntimeException('Contract fixtures require the pgsql test database driver.');
        }

        if (! $this->isAllowedDatabaseName($database->database, $expectedDatabase)) {
            throw new RuntimeException(sprintf(
                'Unsafe database [%s]. Expected [%s] or an isolated PHPUnit worker database.',
                $database->database,
                $expectedDatabase,
            ));
        }
    }

    private function isAllowedDatabaseName(string $actual, string $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }

        // PHPUnit parallel workers use the documented {base}_test_{worker} suffix.
        return preg_match('/\A'.preg_quote($expected, '/').'_test_[1-9][0-9]*\z/D', $actual) === 1;
    }
}
