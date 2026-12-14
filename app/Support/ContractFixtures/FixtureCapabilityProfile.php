<?php

namespace App\Support\ContractFixtures;

/**
 * Applies an explicit, auditable adapter slice to a shared contract fixture.
 *
 * Every account, unit and membership must be included or excluded by alias.
 * Unsupported collections/fields are removed only when the profile records a
 * non-empty reason for doing so.
 */
final class FixtureCapabilityProfile
{
    /**
     * @return array{
     *   valid: bool,
     *   errors: list<array{path: string, code: string, message: string}>,
     *   fixture: array<string, mixed>,
     *   overlay: array<string, mixed>,
     *   summary: array<string, mixed>
     * }
     */
    public /**
    public  * @param array<string, mixed> $fixture
    public  * @param array<string, mixed> $overlay
    public  * @param array<string, mixed> $profile
    public  */
    public function project(array $fixture, array $overlay, array $profile): array
    {
        $errors = [];

        if (($profile['schema_version'] ?? null) !== '1.0.0') {
            $errors[] = $this->issue('/schema_version', 'schema_version', 'Expected profile schema version 1.0.0.');
        }

        if (($profile['adapter'] ?? null) !== 'laravel-current-core') {
            $errors[] = $this->issue('/adapter', 'adapter', 'Expected adapter laravel-current-core.');
        }

        if (($profile['profile'] ?? null) !== 'identity-organization-v1') {
            $errors[] = $this->issue('/profile', 'profile', 'Expected identity-organization-v1 profile.');
        }

        $aliases = $fixture['aliases'] ?? [];
        if (! is_array($aliases)) {
            $errors[] = $this->issue('/aliases', 'fixture_aliases', 'Shared fixture aliases must be an object.');
            return $this->result($errors);
        }

        $includedAccounts = $this->stringList($profile, 'included_accounts', $errors);
        $excludedAccounts = $this->reasonMap($profile, 'excluded_accounts', $errors);
        $includedUnits = $this->stringList($profile, 'included_units', $errors);
        $excludedUnits = $this->reasonMap($profile, 'excluded_units', $errors);
        $includedMemberships = $this->stringList($profile, 'included_memberships', $errors);
        $excludedMemberships = $this->reasonMap($profile, 'excluded_memberships', $errors);

        $this->assertExactCoverage($aliases['accounts'] ?? [], $includedAccounts, $excludedAccounts, '/included_accounts', $errors);
        $this->assertExactCoverage($aliases['units'] ?? [], $includedUnits, $excludedUnits, '/included_units', $errors);
        $this->assertExactCoverage($aliases['memberships'] ?? [], $includedMemberships, $excludedMemberships, '/included_memberships', $errors);

        $ignoredCollections = $this->reasonMap($profile, 'ignored_collections', $errors);
        $ignoredAccountFields = $this->reasonMap($profile, 'ignored_account_fields', $errors);
        $ignoredMembershipFields = $this->reasonMap($profile, 'ignored_membership_fields', $errors);

        $allowedCollections = ['roles', 'grants', 'records', 'workflow_definitions', 'delegations'];
        foreach (array_keys($ignoredCollections) as $collection) {
            if (! in_array($collection, $allowedCollections, true)) {
                $errors[] = $this->issue('/ignored_collections/'.$collection, 'unknown_collection', 'This collection is not a supported profile exclusion.');
            }
        }

        foreach (['roles', 'direct_permissions', 'grants'] as $field) {
            if (! isset($ignoredAccountFields[$field])) {
                $errors[] = $this->issue('/ignored_account_fields/'.$field, 'missing_exclusion', 'Account field must be explicitly excluded in this adapter slice.');
            }
        }

        foreach (['valid_from', 'valid_until'] as $field) {
            if (! isset($ignoredMembershipFields[$field])) {
                $errors[] = $this->issue('/ignored_membership_fields/'.$field, 'missing_exclusion', 'Membership validity field must be explicitly excluded in this adapter slice.');
            }
        }

        foreach ($allowedCollections as $collection) {
            if (! isset($ignoredCollections[$collection]) && ($aliases[$collection] ?? []) !== []) {
                $errors[] = $this->issue('/ignored_collections/'.$collection, 'unsupported_collection', 'Non-empty collection must be explicitly excluded with a reason or supported by a later adapter profile.');
            }
        }

        foreach (['roles', 'direct_permissions', 'grants'] as $field) {
            if (! isset($ignoredAccountFields[$field])) {
                foreach (($aliases['accounts'] ?? []) as $index => $account) {
                    if (($account[$field] ?? []) !== []) {
                        $errors[] = $this->issue('/ignored_account_fields/'.$field, 'unsupported_account_field', 'Non-empty account field is not supported by this adapter slice.');
                        break;
                    }
                }
            }
        }

        if ($errors !== []) {
            return $this->result($errors);
        }

        $accountSet = array_fill_keys($includedAccounts, true);
        $unitSet = array_fill_keys($includedUnits, true);
        $membershipSet = array_fill_keys($includedMemberships, true);

        $projected = $fixture;
        foreach (['roles', 'grants', 'records', 'workflow_definitions', 'delegations'] as $collection) {
            if (isset($ignoredCollections[$collection])) {
                $projected['aliases'][$collection] = [];
            }
        }

        $projected['aliases']['accounts'] = array_values(array_map(
            function (array $account) use ($accountSet, $membershipSet): array {
                unset($account['roles'], $account['direct_permissions'], $account['grants']);
                $account['memberships'] = array_values(array_filter(
                    $account['memberships'] ?? [],
                    fn ($alias): bool => is_string($alias) && isset($membershipSet[$alias]),
                ));

                return $account;
            },
            array_filter(
                $aliases['accounts'] ?? [],
                fn (array $account): bool => isset($accountSet[$account['alias'] ?? '']),
            ),
        ));

        $projected['aliases']['units'] = array_values(array_filter(
            $aliases['units'] ?? [],
            fn (array $unit): bool => isset($unitSet[$unit['alias'] ?? '']),
        ));

        $projected['aliases']['memberships'] = array_values(array_map(
            function (array $membership): array {
                unset($membership['valid_from'], $membership['valid_until']);

                return $membership;
            },
            array_filter(
                $aliases['memberships'] ?? [],
                fn (array $membership): bool => isset($membershipSet[$membership['alias'] ?? '']),
            ),
        ));

        $projectedOverlay = $overlay;
        $projectedOverlay['accounts'] = array_values(array_filter(
            $overlay['accounts'] ?? [],
            fn (array $person): bool => isset($accountSet[$person['account'] ?? '']),
        ));

        return [
            'valid' => true,
            'errors' => [],
            'fixture' => $projected,
            'overlay' => $projectedOverlay,
            'summary' => [
                'included_accounts' => $includedAccounts,
                'excluded_accounts' => array_keys($excludedAccounts),
                'included_units' => $includedUnits,
                'excluded_units' => array_keys($excludedUnits),
                'included_memberships' => $includedMemberships,
                'excluded_memberships' => array_keys($excludedMemberships),
                'ignored_collections' => array_keys($ignoredCollections),
                'ignored_account_fields' => array_keys($ignoredAccountFields),
                'ignored_membership_fields' => array_keys($ignoredMembershipFields),
            ],
        ];
    }

    private /**
    private  * @param array<string, mixed> $profile
    private  * @param list<array{path: string, code: string, message: string}> $errors
    private  * @return list<string>
    private  */
    private function stringList(array $profile, string $key, array &$errors): array
    {
        $value = $profile[$key] ?? null;
        if (! is_array($value) || ! array_is_list($value) || array_filter($value, 'is_string') !== $value) {
            $errors[] = $this->issue('/'.$key, 'string_list', 'Expected a list of aliases.');
            return [];
        }

        if (count($value) !== count(array_unique($value))) {
            $errors[] = $this->issue('/'.$key, 'duplicate_alias', 'Alias list contains duplicates.');
        }

        return $value;
    }

    private /**
    private  * @param array<string, mixed> $profile
    private  * @param list<array{path: string, code: string, message: string}> $errors
    private  * @return array<string, string>
    private  */
    private function reasonMap(array $profile, string $key, array &$errors): array
    {
        $value = $profile[$key] ?? null;
        if (! is_array($value)) {
            $errors[] = $this->issue('/'.$key, 'reason_map', 'Expected an object mapping aliases or fields to non-empty reasons.');
            return [];
        }

        foreach ($value as $alias => $reason) {
            if (! is_string($alias) || $alias === '' || ! is_string($reason) || trim($reason) === '') {
                $errors[] = $this->issue('/'.$key, 'reason_required', 'Every exclusion must have a non-empty reason.');
                return [];
            }
        }

        return $value;
    }

    private /**
    private  * @param list<array<string, mixed>> $items
    private  * @param list<string> $included
    private  * @param array<string, string> $excluded
    private  * @param list<array{path: string, code: string, message: string}> $errors
    private  */
    private function assertExactCoverage(array $items, array $included, array $excluded, string $path, array &$errors): void
    {
        $actual = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['alias'] ?? null)) {
                $actual[] = $item['alias'];
            }
        }

        $declared = array_merge($included, array_keys($excluded));
        $missing = array_values(array_diff($actual, $declared));
        $unknown = array_values(array_diff($declared, $actual));

        if ($missing !== []) {
            $errors[] = $this->issue($path, 'unclassified_alias', 'Aliases are neither included nor explicitly excluded: '.implode(', ', $missing).'.');
        }

        if ($unknown !== []) {
            $errors[] = $this->issue($path, 'unknown_alias', 'Profile references aliases absent from the shared fixture: '.implode(', ', $unknown).'.');
        }

        $overlap = array_values(array_intersect($included, array_keys($excluded)));
        if ($overlap !== []) {
            $errors[] = $this->issue($path, 'alias_overlap', 'Aliases cannot be both included and excluded: '.implode(', ', $overlap).'.');
        }
    }

    private /**
    private  * @return array{path: string, code: string, message: string}
    private  */
    private function issue(string $path, string $code, string $message): array
    {
        return compact('path', 'code', 'message');
    }

    private /**
    private  * @param list<array{path: string, code: string, message: string}> $errors
    private  * @return array{valid: bool, errors: list<array{path: string, code: string, message: string}>, fixture: array<string, mixed>, overlay: array<string, mixed>, summary: array<string, mixed>}
    private  */
    private function result(array $errors): array
    {
        return [
            'valid' => false,
            'errors' => $errors,
            'fixture' => [],
            'overlay' => [],
            'summary' => [],
        ];
    }
}
