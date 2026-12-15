<?php

use App\Support\ContractFixtures\FixtureCapabilityProfile;

function capabilityProfileFixture(): array
{
    return [
        'schema_version' => '1.0.0',
        'suite' => 'h-dashboard-contract-tests',
        'fixture_set' => 'core-mvp',
        'clock' => '2026-12-14T10:00:00Z',
        'aliases' => [
            'accounts' => [
                ['alias' => 'U_A', 'state' => 'active', 'memberships' => ['M_A'], 'roles' => ['ROLE_X'], 'grants' => ['G_A']],
                ['alias' => 'U_DISABLED', 'state' => 'disabled', 'memberships' => ['M_DISABLED']],
            ],
            'units' => [
                ['alias' => 'UNIT_ROOT', 'parent' => null, 'active' => true],
            ],
            'memberships' => [
                ['alias' => 'M_A', 'account' => 'U_A', 'unit' => 'UNIT_ROOT', 'primary' => true, 'valid_from' => null, 'valid_until' => null],
                ['alias' => 'M_DISABLED', 'account' => 'U_DISABLED', 'unit' => 'UNIT_ROOT', 'primary' => true, 'valid_from' => null, 'valid_until' => null],
            ],
            'roles' => [['alias' => 'ROLE_X', 'permissions' => ['sample.read']]],
            'grants' => [['alias' => 'G_A', 'account' => 'U_A', 'permission' => 'sample.read', 'scope' => ['type' => 'global']]],
            'records' => [],
            'workflow_definitions' => [],
            'delegations' => [],
        ],
    ];
}

function capabilityProfileOverlay(): array
{
    return [
        'schema_version' => '1.0.0',
        'adapter' => 'laravel-current-core',
        'lookups' => [
            'tahsils' => [['alias' => 'T', 'name' => 'Education']],
            'estekhdams' => [['alias' => 'E', 'name' => 'Employment']],
            'radifs' => [['alias' => 'R', 'name' => 'Grade']],
            'semats' => [['alias' => 'S', 'name' => 'Position']],
        ],
        'accounts' => [
            ['account' => 'U_A', 'n_code' => '9900000001', 'f_name' => 'A', 'l_name' => 'User', 'tahsil' => 'T', 'estekhdam' => 'E', 'radif' => 'R', 'semat' => 'S', 'person_unit' => 'UNIT_ROOT'],
            ['account' => 'U_DISABLED', 'n_code' => '9900000002', 'f_name' => 'Disabled', 'l_name' => 'User', 'tahsil' => 'T', 'estekhdam' => 'E', 'radif' => 'R', 'semat' => 'S', 'person_unit' => 'UNIT_ROOT'],
        ],
    ];
}

function validIdentityOrganizationProfile(): array
{
    return [
        'schema_version' => '1.0.0',
        'adapter' => 'laravel-current-core',
        'profile' => 'identity-organization-v1',
        'included_accounts' => ['U_A'],
        'excluded_accounts' => ['U_DISABLED' => 'Disabled-account mapping is not supported.'],
        'included_units' => ['UNIT_ROOT'],
        'excluded_units' => [],
        'included_memberships' => ['M_A'],
        'excluded_memberships' => ['M_DISABLED' => 'Belongs to excluded account.'],
        'ignored_collections' => [
            'roles' => 'IAM is deferred.',
            'grants' => 'Domain grants are deferred.',
            'records' => 'Records are deferred.',
            'workflow_definitions' => 'Workflow is deferred.',
            'delegations' => 'Delegation is deferred.',
        ],
        'ignored_account_fields' => [
            'roles' => 'IAM is deferred.',
            'direct_permissions' => 'IAM is deferred.',
            'grants' => 'Domain grants are deferred.',
        ],
        'ignored_membership_fields' => [
            'valid_from' => 'Current schema has no validity start.',
            'valid_until' => 'Current schema has no validity end.',
        ],
    ];
}

it('projects only explicitly included identity and organization aliases', function () {
    $result = (new FixtureCapabilityProfile)->project(
        capabilityProfileFixture(),
        capabilityProfileOverlay(),
        validIdentityOrganizationProfile(),
    );

    expect($result['valid'])->toBeTrue()
        ->and(array_column($result['fixture']['aliases']['accounts'], 'alias'))->toBe(['U_A'])
        ->and(array_column($result['fixture']['aliases']['units'], 'alias'))->toBe(['UNIT_ROOT'])
        ->and(array_column($result['fixture']['aliases']['memberships'], 'alias'))->toBe(['M_A'])
        ->and($result['fixture']['aliases']['roles'])->toBe([])
        ->and($result['fixture']['aliases']['grants'])->toBe([])
        ->and($result['overlay']['accounts'])->toHaveCount(1)
        ->and($result['summary']['excluded_accounts'])->toBe(['U_DISABLED']);
});

it('rejects aliases not classified as included or excluded', function () {
    $profile = validIdentityOrganizationProfile();
    $profile['included_accounts'] = [];

    $result = (new FixtureCapabilityProfile)->project(
        capabilityProfileFixture(),
        capabilityProfileOverlay(),
        $profile,
    );

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('unclassified_alias');
});

it('requires a reason for every excluded alias', function () {
    $profile = validIdentityOrganizationProfile();
    $profile['excluded_accounts']['U_DISABLED'] = '';

    $result = (new FixtureCapabilityProfile)->project(
        capabilityProfileFixture(),
        capabilityProfileOverlay(),
        $profile,
    );

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('reason_required');
});

it('does not silently discard a non-empty unsupported collection', function () {
    $profile = validIdentityOrganizationProfile();
    unset($profile['ignored_collections']['grants']);

    $result = (new FixtureCapabilityProfile)->project(
        capabilityProfileFixture(),
        capabilityProfileOverlay(),
        $profile,
    );

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('unsupported_collection');
});

it('rejects aliases declared both included and excluded', function () {
    $profile = validIdentityOrganizationProfile();
    $profile['excluded_accounts']['U_A'] = 'Contradictory exclusion.';

    $result = (new FixtureCapabilityProfile)->project(
        capabilityProfileFixture(),
        capabilityProfileOverlay(),
        $profile,
    );

    expect($result['valid'])->toBeFalse()
        ->and(collect($result['errors'])->pluck('code'))->toContain('alias_overlap');
});
