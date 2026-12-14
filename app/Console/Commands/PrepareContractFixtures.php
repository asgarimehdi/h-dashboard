<?php

namespace App\Console\Commands;

use App\Support\ContractFixtures\EnvironmentGuard;
use App\Support\ContractFixtures\FixtureValidator;
use App\Support\ContractFixtures\LaravelOverlayValidator;
use App\Support\ContractFixtures\RunRegistry;
use App\Support\Testing\TestDatabaseResolver;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;

class PrepareContractFixtures extends Command
{
    protected $signature = 'contract-fixtures:prepare
        {--fixture= : Path to the language-independent contract fixture JSON}
        {--laravel-overlay= : Path to the Laravel-specific synthetic Person/lookup overlay JSON}
        {--confirm-test-environment : Explicitly confirm that only the dedicated test database may be used}';

    protected $description = 'Validate contract fixture inputs and create an isolated local run manifest';

    public function handle(
        ?TestDatabaseResolver $resolver = null,
        ?EnvironmentGuard $guard = null,
        ?FixtureValidator $fixtureValidator = null,
        ?LaravelOverlayValidator $overlayValidator = null,
    ): int {
        $resolver ??= TestDatabaseResolver::forCurrentProcess();
        $guard ??= new EnvironmentGuard;
        $fixtureValidator ??= new FixtureValidator;
        $overlayValidator ??= new LaravelOverlayValidator;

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

        $fixtureJson = $this->readInputFile('fixture');
        if ($fixtureJson === null) {
            return self::FAILURE;
        }

        $fixtureResult = $fixtureValidator->validateJson($fixtureJson);
        if (! $fixtureResult['valid']) {
            $this->error('Contract fixture validation failed; no run was created.');
            $this->renderIssues($fixtureResult['errors']);

            return self::FAILURE;
        }

        try {
            $fixture = json_decode($fixtureJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error('Contract fixture could not be decoded after validation.');

            return self::FAILURE;
        }

        $overlayJson = $this->readInputFile('laravel-overlay');
        if ($overlayJson === null) {
            return self::FAILURE;
        }

        $overlayResult = $overlayValidator->validateJson($overlayJson, $fixture);
        if (! $overlayResult['valid']) {
            $this->error('Laravel overlay validation failed; no run was created.');
            $this->renderIssues($overlayResult['errors']);

            return self::FAILURE;
        }

        if ($fixtureResult['unsupported'] !== []) {
            $this->error('The Laravel adapter does not support every capability requested by this fixture; no run was created.');
            $this->renderIssues($fixtureResult['unsupported']);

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

        $this->info('Contract-fixture inputs validated and run created.');
        $this->line('Run ID: '.$run['run_id']);
        $this->line('Resolved target: '.$database->describe());
        $this->comment('Filesystem manifest only: no database connection or data mutation was performed.');

        return self::SUCCESS;
    }

    private function readInputFile(string $option): ?string
    {
        $path = $this->option($option);

        if (! is_string($path) || trim($path) === '') {
            $this->error('The --'.$option.' option must point to a local JSON file.');

            return null;
        }

        $resolvedPath = realpath($path);
        if ($resolvedPath === false || ! is_file($resolvedPath) || ! is_readable($resolvedPath)) {
            $this->error('Input file for --'.$option.' does not exist or is not readable.');

            return null;
        }

        $contents = file_get_contents($resolvedPath);
        if ($contents === false) {
            $this->error('Unable to read input file for --'.$option.'.');

            return null;
        }

        return $contents;
    }

    /**
     * @param list<array{path: string, code: string, message: string}> $issues
     */
    private function renderIssues(array $issues): void
    {
        foreach ($issues as $issue) {
            $this->line(sprintf(
                '- [%s] %s: %s',
                $issue['code'],
                $issue['path'],
                $issue['message'],
            ));
        }
    }
}
