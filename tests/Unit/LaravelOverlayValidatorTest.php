<?php

use App\Support\ContractFixtures\LaravelOverlayValidator;

function validLaravelOverlay(array $fixture): array
{
    $accounts = [];
    foreach ($fixture['aliases']['accounts'] as $index => $account) {
        $accounts[] = [
            'account' => $account['alias'],
            'n_code' => sprintf('990000%04d', $index + 1),
            'f_name' => 'Contract',
            'l_name' => 'User '.$index,
            'tahsil' => 'TAHSIL_TEST',
            'estekhdam' => 'ESTEKHDAM_TEST',
            'radif' => 'RADIF_TEST',
            'semat' => 'SEMAT_TEST',
            'person_unit' => $fixture['aliases']['units'][0]['alias'],
        ];
    }

    return [
        'schema_version' => '1.0.0',
        'adapter' => 'laravel-current-core',
        'lookups' => [
            'tahsils' => [['alias' => 'TAHSIL_TEST', 'name' => 'Contract Test Education']],
            'estekhdams' => [['alias' => 'ESTEKHDAM_TEST', 'name' => 'Contract Test Employment']],
            'radifs' => [['alias' => 'RADIF_TEST', 'name' => 'Contract Test Grade']],
            'semats' => [['alias' => 'SEMAT_TEST', 'name' => 'Contract Test Position']],
        ],
        'accounts' => $accounts,
    ];
}

it('validates a complete synthetic Person overlay without database access', function () {
    $fixture = validContractFixture();
    $overlay = validLaravelOverlay($fixture);

    $result = (new LaravelOverlayValidator)->validate($overlay, $fixture);

    expect($result['valid'])->toBeTrue()
        ->and($result['errors'])->toBe([]);
});

it('requires exactly one Person profile for every fixture account', function () {
    $fixture = validContractFixture();
    $overlay = validLaravelOverlay($fixture);
    array_pop($overlay['accounts']);

    $result = (new LaravelOverlayValidator)->validate($overlay, $fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('missing_profile');
});

it('rejects malformed synthetic national codes', function () {
    $fixture = validContractFixture();
    $overlay = validLaravelOverlay($fixture);
    $overlay['accounts'][0]['n_code'] = '123';

    $result = (new LaravelOverlayValidator)->validate($overlay, $fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('n_code_format');
});

it('rejects duplicate synthetic national codes across accounts', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['accounts'][] = [
        'alias' => 'U_B',
        'state' => 'active',
        'memberships' => [],
        'roles' => [],
    ];
    $overlay = validLaravelOverlay($fixture);
    $overlay['accounts'][1]['n_code'] = $overlay['accounts'][0]['n_code'];

    $result = (new LaravelOverlayValidator)->validate($overlay, $fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('duplicate_n_code');
});

it('rejects lookup and Person unit references that do not resolve', function () {
    $fixture = validContractFixture();
    $overlay = validLaravelOverlay($fixture);
    $overlay['accounts'][0]['semat'] = 'MISSING';
    $overlay['accounts'][0]['person_unit'] = 'MISSING_UNIT';

    $result = (new LaravelOverlayValidator)->validate($overlay, $fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('unknown_lookup', 'unknown_unit');
});

it('reports malformed overlay JSON without throwing', function () {
    $result = (new LaravelOverlayValidator)->validateJson('{invalid', validContractFixture());

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'][0]['code'])->toBe('invalid_json');
});
