<?php

namespace App\Support\ContractFixtures;

use App\Support\Testing\ResolvedTestDatabase;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ConfigurationUrlParser;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Fail-closed identity check for the database connection the Builder will use.
 *
 * Resolving a safe test database is not enough: `php artisan` does not load
 * phpunit.xml, so the application's default connection may still point at a
 * different database. Before any transaction or write, compare both the fresh
 * Laravel connection configuration and the live PDO connection against the
 * ResolvedTestDatabase, and refuse to continue on any difference or ambiguity.
 *
 * Error messages intentionally omit connection values and raw driver errors so
 * credentials, hosts and passwords never reach console output or manifests.
 */
final class DatabaseConnectionPreflight
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly ?EnvironmentGuard $guard = null,
    ) {}

    public function assertMatches(ResolvedTestDatabase $resolved): void
    {
        $guard = $this->guard ?? new EnvironmentGuard;
        $guard->assertDatabaseTarget($resolved, (string) config('verify.test_database', ''));

        if ($resolved->host === '' || $resolved->username === '' || $resolved->port < 1 || $resolved->port > 65535) {
            throw new RuntimeException('The resolved test database target is incomplete; refusing to write contract fixtures.');
        }

        $connectionName = $this->database->getDefaultConnection();
        if ($connectionName === '') {
            throw new RuntimeException('The Laravel default database connection is not configured; refusing to write contract fixtures.');
        }

        $configured = config('database.connections.'.$connectionName);
        if (is_array($configured) === false) {
            throw new RuntimeException('The Laravel default database connection configuration is missing; refusing to write contract fixtures.');
        }

        try {
            $parsedConfigured = (new ConfigurationUrlParser)->parseConfiguration($configured);
        } catch (Throwable) {
            throw new RuntimeException('The Laravel default database connection configuration is invalid; refusing to write contract fixtures.');
        }

        $configuredTarget = $this->identityFrom($parsedConfigured, 'configured default');
        $allowedDatabases = $this->allowedDatabaseNames($resolved);
        $this->assertIdentityMatches('configured default', $configuredTarget, $resolved, $allowedDatabases);

        try {
            $connection = $this->database->connection($connectionName);
        } catch (Throwable) {
            throw new RuntimeException('The actual Laravel database connection could not be resolved; refusing to write contract fixtures.');
        }

        $connectionConfig = $connection->getConfig();
        if (is_array($connectionConfig) === false) {
            throw new RuntimeException('The actual Laravel database connection configuration is missing; refusing to write contract fixtures.');
        }

        $connectionTarget = $this->identityFrom($connectionConfig, 'actual connection');
        $this->assertIdentityMatches('actual connection', $connectionTarget, $resolved, $allowedDatabases);

        try {
            $pdo = $connection->getPdo();
        } catch (Throwable) {
            throw new RuntimeException('The actual PostgreSQL connection could not be verified; refusing to write contract fixtures.');
        }

        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
                throw new RuntimeException('The actual connection is not PostgreSQL; refusing to write contract fixtures.');
            }

            $statement = $pdo->query('SELECT current_database() AS database, current_user AS username');
            $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException('The live PostgreSQL connection could not be verified; refusing to write contract fixtures.');
        }

        if (is_array($row) === false || is_string($row['database'] ?? null) === false || is_string($row['username'] ?? null) === false) {
            throw new RuntimeException('The live PostgreSQL connection identity could not be verified; refusing to write contract fixtures.');
        }

        if (! in_array($row['database'], $allowedDatabases, true)) {
            throw new RuntimeException('The live PostgreSQL connection does not match the resolved test database (database); refusing to write contract fixtures.');
        }

        if ($row['username'] !== $resolved->username) {
            throw new RuntimeException('The live PostgreSQL connection does not match the resolved test database (username); refusing to write contract fixtures.');
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{driver: string, database: string, host: string, port: int, username: string}
     */
    private function identityFrom(array $config, string $label): array
    {
        $driver = $config['driver'] ?? null;
        if (is_string($driver) === false || $driver === '') {
            throw new RuntimeException("The {$label} database driver is missing; refusing to write contract fixtures.");
        }

        $database = $config['database'] ?? null;
        if (is_string($database) === false || trim($database) === '') {
            throw new RuntimeException("The {$label} database name is missing; refusing to write contract fixtures.");
        }

        $host = $config['host'] ?? null;
        if (is_string($host) === false || trim($host) === '') {
            throw new RuntimeException("The {$label} database host is missing; refusing to write contract fixtures.");
        }

        $port = $this->normalizePort($config['port'] ?? null, $label);

        $username = $config['username'] ?? null;
        if (is_string($username) === false || trim($username) === '') {
            throw new RuntimeException("The {$label} database username is missing; refusing to write contract fixtures.");
        }

        return [
            'driver' => $driver,
            'database' => $database,
            'host' => $host,
            'port' => $port,
            'username' => $username,
        ];
    }

    private function normalizePort(mixed $port, string $label): int
    {
        if (is_int($port)) {
            $normalized = $port;
        } elseif (is_string($port) && preg_match('/\A[0-9]+\z/D', $port) === 1) {
            $normalized = (int) $port;
        } else {
            throw new RuntimeException("The {$label} database port is missing or invalid; refusing to write contract fixtures.");
        }

        if ($normalized < 1 || $normalized > 65535) {
            throw new RuntimeException("The {$label} database port is invalid; refusing to write contract fixtures.");
        }

        return $normalized;
    }

    /**
     * The exact resolved target, plus the isolated database Laravel's PHPUnit
     * parallel runner switches a worker to. The suffix is only accepted for
     * the token that Laravel actually injected into this worker process.
     *
     * @return list<string>
     */
    private function allowedDatabaseNames(ResolvedTestDatabase $resolved): array
    {
        $allowed = [$resolved->database];

        $token = $this->activeParallelWorkerToken();
        if ($token !== null) {
            $allowed[] = $resolved->database.'_test_'.$token;
        }

        return array_values(array_unique($allowed));
    }

    private function activeParallelWorkerToken(): ?string
    {
        $parallelTesting = $_SERVER['LARAVEL_PARALLEL_TESTING'] ?? null;
        if (! is_scalar($parallelTesting) || filter_var($parallelTesting, FILTER_VALIDATE_BOOLEAN) === false) {
            return null;
        }

        $token = $_SERVER['TEST_TOKEN'] ?? null;
        if (is_int($token)) {
            $token = (string) $token;
        }

        if (! is_string($token) || preg_match('/\A[1-9][0-9]*\z/D', $token) !== 1) {
            return null;
        }

        return $token;
    }

    /**
     * @param  array{driver: string, database: string, host: string, port: int, username: string}  $actual
     * @param  list<string>  $allowedDatabases
     */
    private function assertIdentityMatches(string $label, array $actual, ResolvedTestDatabase $resolved, array $allowedDatabases): void
    {
        if ($actual['driver'] !== $resolved->driver) {
            throw $this->mismatch($label, 'driver');
        }

        if (! in_array($actual['database'], $allowedDatabases, true)) {
            throw $this->mismatch($label, 'database');
        }

        $expected = [
            'host' => $resolved->host,
            'port' => $resolved->port,
            'username' => $resolved->username,
        ];

        foreach ($expected as $field => $value) {
            if ($actual[$field] !== $value) {
                throw $this->mismatch($label, $field);
            }
        }
    }

    private function mismatch(string $label, string $field): RuntimeException
    {
        return new RuntimeException(sprintf(
            'The %s database connection does not match the resolved test database (%s); refusing to write contract fixtures.',
            $label,
            $field,
        ));
    }
}
