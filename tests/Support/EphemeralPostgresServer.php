<?php

namespace Tests\Support;

use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * A disposable, real PostgreSQL cluster listening on 127.0.0.1.
 *
 * The connection-safety tests must prove that a live connection to a *different*
 * PostgreSQL server is rejected even when it reports the same database name and
 * role. A second cluster started from the server binaries installed next to the
 * real test server provides exactly that: its own system identifier, listen port
 * and postmaster start time, with no Docker or external service required.
 *
 * One cluster per test process (PHPUnit parallel workers are separate processes)
 * is started lazily and stopped when the process exits.
 */
final class EphemeralPostgresServer
{
    private static ?self $instance = null;

    private function __construct(
        private readonly string $binDirectory,
        private readonly string $dataDirectory,
        private readonly int $port,
    ) {}

    public static function shared(): self
    {
        if (self::$instance === null) {
            self::$instance = self::boot();
        }

        return self::$instance;
    }

    public function port(): int
    {
        return $this->port;
    }

    /**
     * Create the given login role and database on this disposable server, so a
     * connection here can present the exact database name and role of the
     * application's real test target.
     */
    public function ensureDatabase(string $database, string $username, string $password): void
    {
        $pdo = $this->connection('postgres', 'postgres', '');

        if ($username !== 'postgres') {
            $statement = $pdo->prepare('SELECT 1 FROM pg_roles WHERE rolname = :name');
            $statement->execute(['name' => $username]);

            if ($statement->fetchColumn() === false) {
                $pdo->exec(sprintf(
                    'CREATE ROLE %s LOGIN PASSWORD %s',
                    self::quoteIdentifier($username),
                    self::quoteLiteral($password),
                ));
            }
        }

        $statement = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = :name');
        $statement->execute(['name' => $database]);

        if ($statement->fetchColumn() === false) {
            $pdo->exec(sprintf(
                'CREATE DATABASE %s OWNER %s',
                self::quoteIdentifier($database),
                self::quoteIdentifier($username),
            ));
        }
    }

    public function connection(string $database, string $username, string $password): PDO
    {
        return new PDO(
            sprintf('pgsql:host=127.0.0.1;port=%d;dbname=%s;connect_timeout=5', $this->port, $database),
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    public function stop(): void
    {
        if (! is_dir($this->dataDirectory)) {
            return;
        }

        try {
            self::run([
                $this->binDirectory.'/pg_ctl',
                '-D', $this->dataDirectory,
                '-m', 'immediate',
                '-w', '-t', '20',
                'stop',
            ], 'stop');
        } catch (Throwable) {
            // A cluster that is already gone is the desired end state.
        }

        self::removeDirectory($this->dataDirectory);
    }

    private static function boot(): self
    {
        $binDirectory = self::locateBinDirectory();
        $dataDirectory = sys_get_temp_dir().'/h-dashboard-ephemeral-postgres-'.getmypid().'-'.bin2hex(random_bytes(6));

        if (! mkdir($dataDirectory, 0700, true) && ! is_dir($dataDirectory)) {
            throw new RuntimeException('Unable to create a data directory for the disposable PostgreSQL server.');
        }

        try {
            $port = self::freePort();

            self::run([
                $binDirectory.'/initdb',
                '-D', $dataDirectory,
                '-U', 'postgres',
                '--auth=trust',
                '--no-sync',
                '--encoding=UTF8',
                '--locale=C',
            ], 'initialise');

            self::appendConfiguration($dataDirectory, $port);

            self::run([
                $binDirectory.'/pg_ctl',
                '-D', $dataDirectory,
                '-l', $dataDirectory.'/server.log',
                '-w', '-t', '60',
                'start',
            ], 'start');
        } catch (Throwable $exception) {
            self::removeDirectory($dataDirectory);

            throw $exception;
        }

        $server = new self($binDirectory, $dataDirectory, $port);

        register_shutdown_function(static function () use ($server): void {
            $server->stop();
        });

        return $server;
    }

    private static function appendConfiguration(string $dataDirectory, int $port): void
    {
        $configuration = implode("\n", [
            "listen_addresses = '127.0.0.1'",
            "port = {$port}",
            "unix_socket_directories = ''",
            'fsync = off',
            'synchronous_commit = off',
            'full_page_writes = off',
            "shared_buffers = '16MB'",
            'max_connections = 20',
            '',
        ]);

        if (file_put_contents($dataDirectory.'/postgresql.conf', $configuration, FILE_APPEND) === false) {
            throw new RuntimeException('Unable to configure the disposable PostgreSQL server.');
        }
    }

    private static function locateBinDirectory(): string
    {
        $initdbPaths = glob('/usr/lib/postgresql/*/bin/initdb') ?: [];
        $initdbPaths = array_values(array_filter($initdbPaths, 'is_file'));

        usort($initdbPaths, static function (string $left, string $right): int {
            return version_compare(self::versionFromPath($right), self::versionFromPath($left));
        });

        if ($initdbPaths !== []) {
            return dirname($initdbPaths[0]);
        }

        $discovered = trim((string) shell_exec('command -v initdb 2>/dev/null'));
        if ($discovered !== '' && is_file($discovered)) {
            return dirname($discovered);
        }

        throw new RuntimeException(
            'No PostgreSQL server binaries (initdb) were found; the live server identity tests need a real second PostgreSQL server.'
        );
    }

    private static function versionFromPath(string $path): string
    {
        return basename(dirname(dirname($path)));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

        if ($socket === false) {
            throw new RuntimeException('Unable to reserve a local port for the disposable PostgreSQL server.');
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $separator = strrpos($name, ':');

        return $separator === false ? 0 : (int) substr($name, $separator + 1);
    }

    /**
     * @param  list<string>  $command
     */
    private static function run(array $command, string $action): void
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException("Unable to {$action} the disposable PostgreSQL server.");
        }

        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = proc_close($process);

        if ($status !== 0) {
            throw new RuntimeException(sprintf(
                'Unable to %s the disposable PostgreSQL server (exit %d): %s',
                $action,
                $status,
                trim($errors !== '' ? $errors : $output),
            ));
        }
    }

    private static function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private static function quoteLiteral(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private static function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($directory);
    }
}
