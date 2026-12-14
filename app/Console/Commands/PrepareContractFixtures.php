<?php

namespace App\Console\Commands;

use App\Support\ContractFixtures\EnvironmentGuard;
use App\Support\ContractFixtures\RunRegistry;
use App\Support\Testing\TestDatabaseResolver;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Local entry point for creating an isolated contract-fixture run.
 *
 * This command creates only a private filesystem run manifest. It does not
 * open a database connection, create fixture records, run migrations, or
 * mutate application data.
 */
class PrepareContractFixtures extends Command
{
    protected $signature = 'contract-fixtures:prepare
        {--confirm-test-environment : Explicitly confirm that only the dedicated test database may be used}';

    protected $description = 'Create an isolated local contract-fixture run after validating the test environment';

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

        try {
            $registry = new RunRegistry((string) config(
                'verify.contract_fixture_path',
                storage_path('framework/testing/contract-runs'),
            ));
            $run = $registry->create();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Contract-fixture run created.');
        $this->line('Run ID: '.$run['run_id']);
        $this->line('Resolved target: '.$database->describe());
        $this->comment('Filesystem manifest only: no database connection or data mutation was performed.');

        return self::SUCCESS;
    }
}
