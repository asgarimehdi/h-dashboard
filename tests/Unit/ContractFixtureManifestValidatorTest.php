<?php

use App\Support\ContractFixtures\ContractFixtureManifestValidator;

function cleanupManifest(array $overrides = []): array
{
    return array_replace([
        'schema_version' => 1,
        'run_id' => str_repeat('a', 32),
        'status' => 'prepared',
        'created_at' => '2026-12-15T10:00:00+00:00',
        'updated_at' => '2026-12-15T10:00:00+00:00',
        'resources' => [
            ['type' => 'tahsil', 'id' => '1'],
            ['type' => 'unit', 'id' => '2'],
            ['type' => 'person', 'id' => '3'],
            ['type' => 'account', 'id' => '4'],
            ['type' => 'membership', 'id' => '5'],
        ],
        'aliases' => [
            'TAHSIL' => ['type' => 'tahsil', 'id' => '1'],
            'UNIT' => ['type' => 'unit', 'id' => '2'],
            'P_U_A' => ['type' => 'person', 'id' => '3'],
            'U_A' => ['type' => 'account', 'id' => '4'],
            'M_A' => ['type' => 'membership', 'id' => '5'],
        ],
    ], $overrides);
}

it('validates a complete prepared manifest and exact resources', function () {
    $validator = new ContractFixtureManifestValidator;
    $manifest = cleanupManifest();

    $result = $validator->validate($manifest, $manifest['run_id']);

    expect($result['valid'])->toBeTrue()
        ->and($result['errors'])->toBe([]);
    expect(fn () => $validator->assertValid($manifest, $manifest['run_id']))->not->toThrow(Throwable::class);
});

it('accepts a committed after_commit failed manifest and an empty pre-commit failed manifest', function () {
    $validator = new ContractFixtureManifestValidator;

    $afterCommit = cleanupManifest(['status' => 'failed', 'failure_stage' => 'after_commit']);
    expect($validator->validate($afterCommit, $afterCommit['run_id'])['valid'])->toBeTrue();

    $beforeCommit = cleanupManifest([
        'status' => 'failed',
        'failure_stage' => 'before_commit',
        'resources' => [],
        'aliases' => [],
    ]);
    expect($validator->validate($beforeCommit, $beforeCommit['run_id'])['valid'])->toBeTrue();
});

it('rejects manifest corruption, unsupported values and ambiguous failed states', function (string $case, string $expectedCode) {
    $validator = new ContractFixtureManifestValidator;
    $manifest = cleanupManifest();

    match ($case) {
        'wrong schema version' => $manifest['schema_version'] = 2,
        'run id mismatch' => $manifest['run_id'] = str_repeat('b', 32),
        'unknown status' => $manifest['status'] = 'cleaned_elsewhere',
        'preparing run' => $manifest['status'] = 'preparing',
        'unknown resource type' => $manifest['resources'][0]['type'] = 'ticket',
        'invalid resource id' => $manifest['resources'][0]['id'] = '001',
        'duplicate resource' => $manifest['resources'][] = ['type' => 'tahsil', 'id' => '1'],
        'alias outside resources' => $manifest['aliases']['OUT'] = ['type' => 'unit', 'id' => '999'],
        'failed missing failure stage' => $manifest['status'] = 'failed',
        'failed after_commit empty resources' => (function () use (&$manifest): void {
            $manifest['status'] = 'failed';
            $manifest['failure_stage'] = 'after_commit';
            $manifest['resources'] = [];
            $manifest['aliases'] = [];
        })(),
        'failed pre-commit with resources' => (function () use (&$manifest): void {
            $manifest['status'] = 'failed';
            $manifest['failure_stage'] = 'before_commit';
        })(),
        'prepared without resources' => (function () use (&$manifest): void {
            $manifest['resources'] = [];
            $manifest['aliases'] = [];
        })(),
        'unknown top-level field' => $manifest['secret_token'] = 'x',
        'unknown cleanup metadata field' => $manifest['cleanup'] = ['password' => 'x'],
        default => throw new InvalidArgumentException("Unknown validator case [{$case}]."),
    };

    $result = $validator->validate($manifest, str_repeat('a', 32));

    expect($result['valid'])->toBeFalse();
    $codes = array_column($result['errors'], 'code');
    expect($codes)->toContain($expectedCode);
})->with([
    'wrong schema version' => ['wrong schema version', 'unsupported_schema'],
    'run id mismatch' => ['run id mismatch', 'run_id_mismatch'],
    'unknown status' => ['unknown status', 'invalid_status'],
    'preparing run' => ['preparing run', 'not_cleanable'],
    'unknown resource type' => ['unknown resource type', 'unsupported_resource_type'],
    'invalid resource id' => ['invalid resource id', 'invalid_resource_id'],
    'duplicate resource' => ['duplicate resource', 'duplicate_resource'],
    'alias outside resources' => ['alias outside resources', 'alias_outside_resources'],
    'failed missing failure stage' => ['failed missing failure stage', 'ambiguous_failed_run'],
    'failed after_commit empty resources' => ['failed after_commit empty resources', 'ambiguous_failed_run'],
    'failed pre-commit with resources' => ['failed pre-commit with resources', 'ambiguous_failed_run'],
    'prepared without resources' => ['prepared without resources', 'empty_resources'],
    'unknown top-level field' => ['unknown top-level field', 'unknown_field'],
    'unknown cleanup metadata field' => ['unknown cleanup metadata field', 'unknown_cleanup_field'],
]);

it('rejects malformed resource and alias field shapes without trusting arbitrary values', function () {
    $validator = new ContractFixtureManifestValidator;
    $manifest = cleanupManifest([
        'resources' => [['type' => 'tahsil', 'id' => '1', 'extra' => 'value']],
        'aliases' => ['TAHSIL' => ['type' => 'tahsil', 'id' => '1', 'extra' => true]],
    ]);

    $result = $validator->validate($manifest);

    expect($result['valid'])->toBeFalse();
    $codes = array_column($result['errors'], 'code');
    expect($codes)->toContain('invalid_resource_fields')
        ->and($codes)->toContain('invalid_alias_fields');
});
