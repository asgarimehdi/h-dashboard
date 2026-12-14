<?php

namespace App\\Console\\Commands;

use App\\Support\\ContractFixtures\\EnvironmentGuard;
use App\\Support\\Testing\\TestDatabaseResolver;
use Illuminate\\Console\\Command;
use RuntimeException;

/**
 * Read-only entry point for the local contract-fixture preparation workflow.
 *
 * This command deliberately does not create fixtures, open a database
 * connection, run migrations, or mutate application data. It only verifies
 * that a future fixture operation would be confined to the dedicated test DB.
 */
class PrepareContractFixtures extends Command
{
    protected $signature = 'contract-fixtures:prepare
        {--confirm-test-environment : Explicitly confirm that only the dedicated test database may be used}';

    protected $description = 'Validate the environment for local contract fixtures without writing data';

    public function handle(
        ?TestDatabaseResolver $resolver = null,
        ?EnvironmentGuard $guard = null,
    ): int {
        $resolver ??= TestDatabaseResolver::forCurrentProcess();
        $guard ??= new EnvironmentGuard;

        try {
            $database = $resolver->resolve();
            $guard->assertSafe(
                (string) config('app.env'),
                $database,
                (string) config('verify.test_database', ''),
                (bool) $this->option('confirm-test-environment'),
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Environment is safe for contract-fixture preparation.');
        $this->line('Resolved target: '.$database->describe());
        $this->comment('Read-only check only: no database connection or data mutation was performed.');

        return self::SUCCESS;
    }
}
