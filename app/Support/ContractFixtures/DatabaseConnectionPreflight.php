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
 * A matching database name and role are not proof of a matching server: a PDO
 * that was established before the configuration changed can still point at a
 * different PostgreSQL server. The preflight therefore opens a second,
 * independent connection to the resolved target and compares what each server
 * reports about itself (`inet_server_addr()`/`inet_server_port()`, the cluster
 * system identifier and postmaster start time). Comparing two servers' own
 * reports — rather than the configured hostname against the server address —
 * keeps DNS names, IPv4/IPv6, NAT/port-forwarding, Unix sockets and parallel
 * worker databases working without ever trusting a string match.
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
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException('The live PostgreSQL connection could not be verified; refusing to write contract fixtures.');
        }

        $liveIdentity = $this->captureServerIdentity($pdo, 'live');

        if (! in_array($liveIdentity['database'], $allowedDatabases, true)) {
            throw new RuntimeException('The live PostgreSQL connection does not match the resolved test database (database); refusing to write contract fixtures.');
        }

        if ($liveIdentity['username'] !== $resolved->username) {
            throw new RuntimeException('The live PostgreSQL connection does not match the resolved test database (username); refusing to write contract fixtures.');
        }

        $this->assertLiveServerMatchesResolved($liveIdentity, $connectionConfig, $resolved);
    }

    /**
     * Compare the live connection's server with an independent connection to
     * the resolved target. Both connections travel the same network path, so
     * the comparison stays correct behind NAT, port-forwarding, DNS aliases,
     * IPv4/IPv6 and Unix sockets — none of which can be verified by comparing
     * the configured hostname with the address the server reports.
     *
     * @param  array{database: string, username: string, address: string|null, port: int|null, system_identifier: string|null, postmaster_started_at: string|null}  $live
     * @param  array<string, mixed>  $connectionConfig
     */
    private function assertLiveServerMatchesResolved(array $live, array $connectionConfig, ResolvedTestDatabase $resolved): void
    {
        $referencePdo = $this->openResolvedConnection($connectionConfig, $resolved);

        try {
            $reference = $this->captureServerIdentity($referencePdo, 'resolved target');
        } finally {
            $referencePdo = null;
        }

        if ($reference['database'] !== $resolved->database) {
            throw $this->mismatch('resolved target', 'server database');
        }

        if ($reference['username'] !== $resolved->username) {
            throw $this->mismatch('resolved target', 'server username');
        }

        $liveAddress = $live['address'];
        $referenceAddress = $reference['address'];

        if ($liveAddress === null || $referenceAddress === null) {
            // Neither side may mix a socket connection with a TCP connection.
            if ($liveAddress !== null || $referenceAddress !== null) {
                throw $this->mismatch('live server', 'server address');
            }

            if ($live['port'] !== $reference['port']) {
                throw $this->mismatch('live server', 'server port');
            }

            $this->assertClusterFingerprintMatches($live, $reference);

            return;
        }

        if ($this->normalizeAddress($liveAddress) !== $this->normalizeAddress($referenceAddress)) {
            throw $this->mismatch('live server', 'server address');
        }

        if ($live['port'] !== $reference['port']) {
            throw $this->mismatch('live server', 'server port');
        }

        // The endpoint matches; a cluster identity, when the server exposes
        // one, additionally proves both connections reached the same cluster.
        if ($live['system_identifier'] !== null && $reference['system_identifier'] !== null
            && $live['system_identifier'] !== $reference['system_identifier']) {
            throw $this->mismatch('live server', 'server identity');
        }
    }

    /**
     * Socket connections have no address or port to compare, so the cluster
     * itself must identify the server. When the server exposes neither a
     * system identifier nor its postmaster start time, the identity cannot be
     * established and the preflight fails closed.
     *
     * @param  array{database: string, username: string, address: string|null, port: int|null, system_identifier: string|null, postmaster_started_at: string|null}  $live
     * @param  array{database: string, username: string, address: string|null, port: int|null, system_identifier: string|null, postmaster_started_at: string|null}  $reference
     */
    private function assertClusterFingerprintMatches(array $live, array $reference): void
    {
        $liveIdentifier = $live['system_identifier'];
        $referenceIdentifier = $reference['system_identifier'];

        if ($liveIdentifier !== null && $referenceIdentifier !== null) {
            if ($liveIdentifier !== $referenceIdentifier) {
                throw $this->mismatch('live server', 'server identity');
            }

            return;
        }

        if (($liveIdentifier === null) !== ($referenceIdentifier === null)) {
            throw $this->mismatch('live server', 'server identity');
        }

        $liveStartedAt = $live['postmaster_started_at'];
        $referenceStartedAt = $reference['postmaster_started_at'];

        if ($liveStartedAt !== null && $referenceStartedAt !== null) {
            if ($liveStartedAt !== $referenceStartedAt) {
                throw $this->mismatch('live server', 'server start time');
            }

            return;
        }

        throw new RuntimeException('The live PostgreSQL server identity could not be verified; refusing to write contract fixtures.');
    }

    /**
     * @param  array<string, mixed>  $connectionConfig
     */
    private function openResolvedConnection(array $connectionConfig, ResolvedTestDatabase $resolved): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=5',
            $resolved->host,
            $resolved->port,
            $resolved->database,
        );

        $sslmode = $connectionConfig['sslmode'] ?? null;
        if (is_string($sslmode) && $sslmode !== '') {
            $dsn .= ';sslmode='.$sslmode;
        }

        try {
            return new PDO($dsn, $resolved->username, $resolved->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (Throwable) {
            throw new RuntimeException('The resolved test database server identity could not be verified; refusing to write contract fixtures.');
        }
    }

    /**
     * Ask the server to describe itself. Values are validated strictly so an
     * unexpected driver result fails closed instead of silently skipping the
     * comparison.
     *
     * @return array{database: string, username: string, address: string|null, port: int|null, system_identifier: string|null, postmaster_started_at: string|null}
     */
    private function captureServerIdentity(PDO $pdo, string $label): array
    {
        try {
            $statement = $pdo->query(
                'SELECT current_database() AS database, current_user AS username, host(inet_server_addr()) AS address, inet_server_port() AS port, pg_postmaster_start_time()::text AS postmaster_started_at'
            );
            $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            throw new RuntimeException("The {$label} PostgreSQL server identity could not be verified; refusing to write contract fixtures.");
        }

        if (is_array($row) === false) {
            throw new RuntimeException("The {$label} PostgreSQL server identity could not be verified; refusing to write contract fixtures.");
        }

        $database = $row['database'] ?? null;
        $username = $row['username'] ?? null;

        if (is_string($database) === false || $database === '' || is_string($username) === false || $username === '') {
            throw new RuntimeException("The {$label} PostgreSQL server identity could not be verified; refusing to write contract fixtures.");
        }

        $address = $row['address'] ?? null;
        if ($address !== null && (is_string($address) === false || trim($address) === '')) {
            throw new RuntimeException("The {$label} PostgreSQL server identity could not be verified; refusing to write contract fixtures.");
        }

        $normalizedPort = null;
        $port = $row['port'] ?? null;
        if ($port !== null) {
            if (is_int($port)) {
                $normalizedPort = $port;
            } elseif (is_string($port) && preg_match('/\A[0-9]+\z/D', $port) === 1) {
                $normalizedPort = (int) $port;
            } else {
                throw new RuntimeException("The {$label} PostgreSQL server identity could not be verified; refusing to write contract fixtures.");
            }
        }

        $postmasterStartedAt = $row['postmaster_started_at'] ?? null;
        if (is_string($postmasterStartedAt) === false) {
            $postmasterStartedAt = null;
        }

        return [
            'database' => $database,
            'username' => $username,
            'address' => $address,
            'port' => $normalizedPort,
            'system_identifier' => $this->captureSystemIdentifier($pdo),
            'postmaster_started_at' => $postmasterStartedAt,
        ];
    }

    /**
     * The cluster's system identifier is optional evidence: managed servers
     * may not expose `pg_control_system()` to the application role. A failure
     * here is not fatal by itself — address and port still identify a TCP
     * server — but `pg_control_system()` failing is recorded as "unknown".
     */
    private function captureSystemIdentifier(PDO $pdo): ?string
    {
        try {
            $statement = $pdo->query('SELECT system_identifier::text AS system_identifier FROM pg_control_system()');
            $row = $statement === false ? false : $statement->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return null;
        }

        if (is_array($row) === false) {
            return null;
        }

        $identifier = $row['system_identifier'] ?? null;

        return is_string($identifier) && $identifier !== '' ? $identifier : null;
    }

    /**
     * Compare addresses by their packed form so the textual rendering of IPv6
     * addresses and the `/prefix` mask PostgreSQL appends cannot cause a false
     * mismatch.
     */
    private function normalizeAddress(string $address): string
    {
        $address = trim($address);
        $address = explode('/', $address, 2)[0];

        $packed = @inet_pton($address);

        return is_string($packed) ? $packed : strtolower($address);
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
