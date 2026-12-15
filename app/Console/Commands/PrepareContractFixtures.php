<?php

namespace App\Console\Commands;

use App\Support\ContractFixtures\ContractFixtureBuildException;
use App\Support\ContractFixtures\DatabaseConnectionPreflight;
use App\Support\ContractFixtures\EnvironmentGuard;
use App\Support\ContractFixtures\FixtureCapabilityProfile;
use App\Support\ContractFixtures\FixtureValidator;
use App\Support\ContractFixtures\IdentityOrganizationFixtureBuilder;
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
        {--capability-profile= : Explicit adapter profile defining included and excluded fixture scope}
        {--confirm-test-environment : Explicitly confirm that only the dedicated test database may be used}';

    protected $description = 'Validate contract fixture inputs and build an isolated identity-organization-v1 fixture run';

    public function handle(
        ?TestDatabaseResolver $resolver = null,
        ?EnvironmentGuard $guard = null,
        ?FixtureValidator $fixtureValidator = null,
        ?LaravelOverlayValidator $overlayValidator = null,
        ?FixtureCapabilityProfile $capabilityProfile = null,
        ?IdentityOrganizationFixtureBuilder $builder = null,
        ?DatabaseConnectionPreflight $connectionPreflight = null,
    ): int {
        $resolver ??= TestDatabaseResolver::forCurrentProcess();
        $guard ??= new EnvironmentGuard;
        $fixtureValidator ??= new FixtureValidator;
        $overlayValidator ??= new LaravelOverlayValidator;
        $capabilityProfile ??= new FixtureCapabilityProfile;
        $connectionPreflight ??= app(DatabaseConnectionPreflight::class);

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
        if ($fixtureResult['valid'] === false) {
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
        if ($overlayResult['valid'] === false) {
            $this->error('Laravel overlay validation failed; no run was created.');
            $this->renderIssues($overlayResult['errors']);

            return self::FAILURE;
        }

        $profileJson = $this->readInputFile('capability-profile');
        if ($profileJson === null) {
            return self::FAILURE;
        }

        try {
            $profile = json_decode($profileJson, true, 512, JSON_THROW_ON_ERROR);
            $overlay = json_decode($overlayJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error('Capability profile or Laravel overlay is not valid JSON; no run was created.');

            return self::FAILURE;
        }

        if (is_array($profile) === false || array_is_list($profile)) {
            $this->error('Capability profile root must be a JSON object; no run was created.');

            return self::FAILURE;
        }

        $projection = $capabilityProfile->project($fixture, $overlay, $profile);
        if ($projection['valid'] === false) {
            $this->error('Capability profile validation failed; no run was created.');
            $this->renderIssues($projection['errors']);

            return self::FAILURE;
        }

        $projectedFixtureResult = $fixtureValidator->validate($projection['fixture']);
        if ($projectedFixtureResult['valid'] === false || $projectedFixtureResult['unsupported'] !== []) {
            $this->error('Projected adapter fixture is invalid or still requests unsupported capabilities; no run was created.');
            $this->renderIssues($projectedFixtureResult['errors']);
            $this->renderIssues($projectedFixtureResult['unsupported']);

            return self::FAILURE;
        }

        $projectedOverlayResult = $overlayValidator->validate($projection['overlay'], $projection['fixture']);
        if ($projectedOverlayResult['valid'] === false) {
            $this->error('Projected Laravel overlay is invalid; no run was created.');
            $this->renderIssues($projectedOverlayResult['errors']);

            return self::FAILURE;
        }

        if ($builder === null) {
            try {
                $registry = new RunRegistry((string) config(
                    'verify.contract_fixture_path',
                    storage_path('framework/testing/contract-runs'),
                ));
                $builder = new IdentityOrganizationFixtureBuilder($registry);
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        try {
            $connectionPreflight->assertMatches($database);
            $result = $builder->prepare($projection['fixture'], $projection['overlay'], $database);
        } catch (ContractFixtureBuildException $exception) {
            $this->error($exception->getMessage());
            $this->line('Failed Run ID: '.$exception->runId);

            return self::FAILURE;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Contract fixtures prepared in isolated run.');
        $this->line('Capability profile: '.IdentityOrganizationFixtureBuilder::PROFILE);
        $this->line('Included accounts: '.count($projection['summary']['included_accounts']));
        $this->line('Included units: '.count($projection['summary']['included_units']));
        $this->line('Included memberships: '.count($projection['summary']['included_memberships']));
        $this->line('Run ID: '.$result['run_id']);
        $this->line('Run status: '.$result['status']);
        $this->line('Created resources: '.count($result['resources']));
        $this->line('Created aliases: '.count($result['aliases']));
        $this->line('Resolved target: '.$database->describe());
        $this->comment('Manifest records only exact resources created by this run for this target.');

        return self::SUCCESS;
    }

    private function readInputFile(string $option): ?string
    {
        $path = $this->option($option);

        if (is_string($path) === false || trim($path) === '') {
            $this->error('The --'.$option.' option must point to a local JSON file.');

            return null;
        }

        $resolvedPath = realpath($path);
        if ($resolvedPath === false || is_file($resolvedPath) === false || is_readable($resolvedPath) === false) {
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
     * @param  list<array{path: string, code: string, message: string}>  $issues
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
