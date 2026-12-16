<?php

namespace App\Console\Commands;

use App\Support\ContractFixtures\ContractFixtureCleanup;
use App\Support\ContractFixtures\DatabaseConnectionPreflight;
use App\Support\ContractFixtures\EnvironmentGuard;
use App\Support\ContractFixtures\RunRegistry;
use App\Support\Testing\TestDatabaseResolver;
use Illuminate\Console\Command;
use RuntimeException;

class CleanupContractFixtures extends Command
{
    protected $signature = 'contract-fixtures:cleanup
        {runId : The exact Run ID recorded by contract-fixtures:prepare}
        {--confirm-test-environment : Explicitly confirm that only the dedicated test database may be used}
        {--confirm-cleanup : Explicitly confirm actual deletion; without it the command is a dry-run}';

    protected $description = 'Validate and safely clean one isolated identity-organization-v1 contract fixture Run from its manifest';

    public function handle(
        ?TestDatabaseResolver $resolver = null,
        ?EnvironmentGuard $guard = null,
        ?DatabaseConnectionPreflight $connectionPreflight = null,
        ?RunRegistry $registry = null,
        ?ContractFixtureCleanup $cleanup = null,
    ): int {
        $resolver ??= TestDatabaseResolver::forCurrentProcess();
        $guard ??= new EnvironmentGuard;
        $connectionPreflight ??= app(DatabaseConnectionPreflight::class);

        try {
            $database = $resolver->resolve();

            if ($cleanup === null) {
                $registry ??= new RunRegistry((string) config(
                    'verify.contract_fixture_path',
                    storage_path('framework/testing/contract-runs'),
                ));
                $cleanup = new ContractFixtureCleanup($registry, $connectionPreflight, $guard);
            }

            $result = $cleanup->cleanup(
                (string) $this->argument('runId'),
                $database,
                (bool) $this->option('confirm-cleanup'),
                (bool) $this->option('confirm-test-environment'),
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Resolved target: '.$database->describe());

        if ($result['already_cleaned'] === true) {
            $this->info('Contract fixture cleanup already completed; no database changes were made.');
            $this->line('Run ID: '.$result['run_id']);
            $this->line('Run status: '.$result['status_after']);

            return self::SUCCESS;
        }

        if ($result['dry_run'] === true) {
            $this->info('Contract fixture cleanup dry-run completed; no database changes were made.');
            $this->line('Run ID: '.$result['run_id']);
            $this->line('Run status: '.$result['status_before']);
            $this->line('Resources in manifest: '.count($result['resources']));
            $this->line('Resources present: '.$result['present_count']);
            $this->line('Resources already absent: '.$result['missing_count']);
            $this->renderDeletionOrder($result['deletion_order'], 'Planned deletion order');
            $this->comment('Dry-run only. No database or manifest changes were made. Pass --confirm-cleanup to execute.');

            return self::SUCCESS;
        }

        $this->info('Contract fixture cleanup completed.');
        $this->line('Run ID: '.$result['run_id']);
        $this->line('Previous status: '.$result['status_before']);
        $this->line('Run status: '.$result['status_after']);
        $this->line('Deleted resources: '.$result['deleted_count']);
        $this->line('Resources already absent: '.$result['missing_count']);
        $this->line('Manifest resources remain recorded for audit.');
        $this->renderDeletionOrder($result['deletion_order'], 'Deleted resources');

        return self::SUCCESS;
    }

    /**
     * @param  list<array{type: string, id: string, table: string}>  $resources
     */
    private function renderDeletionOrder(array $resources, string $label): void
    {
        $this->line($label.' ('.count($resources).'):');
        if ($resources === []) {
            $this->line('- none');

            return;
        }

        foreach ($resources as $resource) {
            $this->line(sprintf('- %s:%s (%s)', $resource['type'], $resource['id'], $resource['table']));
        }
    }
}
