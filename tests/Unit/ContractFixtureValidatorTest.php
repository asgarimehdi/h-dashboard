<?php

use App\Support\ContractFixtures\FixtureValidator;

it('validates a structurally and referentially correct fixture without database access', function () {
    $result = (new FixtureValidator)->validate(validContractFixture());

    expect($result['valid'])->toBeTrue()
        ->and($result['errors'])->toBe([])
        ->and($result['unsupported'])->toContain([
            'path' => '/aliases/memberships/0/valid_from',
            'code' => 'membership_validity',
            'message' => 'The current user_units schema has no equivalent validity column.',
        ]);
});

it('reports unknown references with a precise path', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['memberships'][0]['account'] = 'U_MISSING';

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toContain([
            'path' => '/aliases/memberships/0/account',
            'code' => 'unknown_reference',
            'message' => 'Reference does not resolve to an alias in accounts.',
        ]);
});

it('rejects duplicate aliases within a collection', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['units'][] = ['alias' => 'UNIT_ROOT', 'parent' => null, 'active' => true];

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('duplicate_alias');
});

it('rejects multiple primary memberships for one account', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['memberships'][] = [
        'alias' => 'M_A2',
        'account' => 'U_A',
        'unit' => 'UNIT_ROOT',
        'primary' => true,
    ];

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('multiple_primary');
});

it('rejects cycles in the unit hierarchy', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['units'][0]['parent'] = 'UNIT_CHILD';

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('unit_cycle');
});

it('separates structurally valid but unsupported domain capabilities', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['accounts'][0]['state'] = 'disabled';
    $fixture['aliases']['grants'][] = [
        'alias' => 'G_A',
        'account' => 'U_A',
        'permission' => 'record.read',
        'scope' => ['type' => 'unit', 'unit' => 'UNIT_CHILD'],
        'valid_from' => '2026-01-01T00:00:00Z',
        'valid_until' => null,
    ];

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeTrue()
        ->and(collect($result['unsupported'])->pluck('code'))->toContain('account_state', 'domain_grant');
});

it('rejects malformed ISO-8601 timestamps', function () {
    $fixture = validContractFixture();
    $fixture['clock'] = 'not-a-date';

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('datetime_format');
});

it('rejects a calendar date that does not exist in the fixture clock', function () {
    $fixture = validContractFixture();
    $fixture['clock'] = '2026-02-31T10:00:00Z';

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toContain([
            'path' => '/clock',
            'code' => 'datetime_invalid',
            'message' => 'Datetime value is not valid.',
        ]);
});

it('rejects a calendar date that does not exist in a nullable membership boundary', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['memberships'][0]['valid_from'] = '2026-02-31T10:00:00Z';
    $fixture['aliases']['memberships'][0]['valid_until'] = null;

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toContain([
            'path' => '/aliases/memberships/0/valid_from',
            'code' => 'datetime_invalid',
            'message' => 'Datetime value is not valid.',
        ]);
});

it('accepts a real leap day and a null nullable boundary', function () {
    $fixture = validContractFixture();
    $fixture['clock'] = '2024-02-29T10:00:00Z';
    $fixture['aliases']['memberships'][0]['valid_from'] = '2024-02-29T00:00:00Z';
    $fixture['aliases']['memberships'][0]['valid_until'] = null;

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeTrue()
        ->and($result['errors'])->toBe([]);
});

it('rejects a validity end earlier than its start', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['memberships'][0]['valid_until'] = '2025-12-31T23:59:59Z';

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('invalid_date_range');
});

it('reports malformed JSON without throwing', function () {
    $result = (new FixtureValidator)->validateJson('{invalid');

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'][0]['code'])->toBe('invalid_json');
});

it('validates decoded JSON objects', function () {
    $result = (new FixtureValidator)->validateJson(json_encode(validContractFixture(), JSON_THROW_ON_ERROR));

    expect($result['valid'])->toBeTrue();
});

it('rejects an account that references another account membership', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['accounts'][0]['memberships'] = ['M_OTHER'];
    $fixture['aliases']['memberships'][] = [
        'alias' => 'M_OTHER',
        'account' => 'U_OTHER',
        'unit' => 'UNIT_ROOT',
        'primary' => true,
    ];
    $fixture['aliases']['accounts'][] = [
        'alias' => 'U_OTHER',
        'state' => 'active',
        'memberships' => ['M_OTHER'],
    ];

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('membership_owner_mismatch');
});

it('reports malformed workflow transition collections without iterating invalid values', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['workflow_definitions'][] = [
        'alias' => 'WF_INVALID',
        'states' => ['draft'],
        'transitions' => 'not-a-list',
    ];

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('type');
});

it('rejects memberships omitted from their owning account reference list', function () {
    $fixture = validContractFixture();
    $fixture['aliases']['memberships'][] = [
        'alias' => 'M_UNLISTED',
        'account' => 'U_A',
        'unit' => 'UNIT_ROOT',
        'primary' => false,
    ];

    $result = (new FixtureValidator)->validate($fixture);

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('membership_not_listed');
});
