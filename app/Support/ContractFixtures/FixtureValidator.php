<?php

namespace App\Support\ContractFixtures;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Validates the language-independent contract fixture without database access.
 *
 * Structural/reference errors are kept separate from adapter capability gaps.
 */
final class FixtureValidator
{
    /**
     * @return array{valid: bool, errors: list<array{path: string, code: string, message: string}>, unsupported: list<array{path: string, code: string, message: string}>}
     */
    public function validateJson(string $json): array
    {
        try {
            $fixture = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->errors = [];
            $this->unsupported = [];
            $this->aliases = [];
            $this->error('/', 'invalid_json', 'Fixture content is not valid JSON.');

            return $this->result();
        }

        if (is_array($fixture) === false || array_is_list($fixture)) {
            $this->errors = [];
            $this->unsupported = [];
            $this->aliases = [];
            $this->error('/', 'root_type', 'Fixture root must be a JSON object.');

            return $this->result();
        }

        return $this->validate($fixture);
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{valid: bool, errors: list<array{path: string, code: string, message: string}>, unsupported: list<array{path: string, code: string, message: string}>}
     */
    public function validate(array $fixture): array
    {
        $this->errors = [];
        $this->unsupported = [];
        $this->aliases = [];

        foreach (['schema_version', 'suite', 'fixture_set', 'clock', 'aliases'] as $key) {
            if (array_key_exists($key, $fixture) === false) {
                $this->error('/'.$key, 'required', 'This field is required.');
            }
        }

        foreach (['schema_version', 'suite', 'fixture_set'] as $key) {
            if (isset($fixture[$key]) && is_string($fixture[$key]) === false) {
                $this->error('/'.$key, 'type', 'Expected a string.');
            }
        }

        if (isset($fixture['clock'])) {
            $this->date($fixture['clock'], '/clock', false);
        }

        $collections = [
            'accounts', 'units', 'memberships', 'roles',
            'grants', 'records', 'workflow_definitions', 'delegations',
        ];

        if (is_array($fixture['aliases'] ?? null) === false) {
            $this->error('/aliases', 'type', 'Expected an object containing fixture collections.');

            return $this->result();
        }

        foreach ($collections as $collection) {
            $items = $fixture['aliases'][$collection] ?? [];
            if (is_array($items) === false || array_is_list($items) === false) {
                $this->error('/aliases/'.$collection, 'type', 'Expected an array.');

                continue;
            }

            foreach ($items as $index => $item) {
                $path = '/aliases/'.$collection.'/'.$index;
                if (is_array($item) === false) {
                    $this->error($path, 'type', 'Expected an object.');

                    continue;
                }

                $alias = $item['alias'] ?? null;
                if (is_string($alias) === false || preg_match('/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/D', $alias) !== 1) {
                    $this->error($path.'/alias', 'alias_format', 'Expected a valid non-empty alias.');

                    continue;
                }

                if (isset($this->aliases[$collection][$alias])) {
                    $this->error($path.'/alias', 'duplicate_alias', 'Alias is duplicated within this collection.');

                    continue;
                }

                $this->aliases[$collection][$alias] = $path;
            }
        }

        $this->validateAccounts($fixture);
        $this->validateUnits($fixture);
        $this->validateMemberships($fixture);
        $this->validateAccountMembershipConsistency($fixture);
        $this->validateRoles($fixture);
        $this->validateGrants($fixture);
        $this->validateRecords($fixture);
        $this->validateWorkflows($fixture);
        $this->validateDelegations($fixture);

        return $this->result();
    }

    /** @var array<string, array<string, string>> */
    private array $aliases = [];

    /** @var list<array{path: string, code: string, message: string}> */
    private array $errors = [];

    /** @var list<array{path: string, code: string, message: string}> */
    private array $unsupported = [];

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateAccounts(array $fixture): void
    {
        foreach ($this->items($fixture, 'accounts') as [$item, $path]) {
            if (in_array($item['state'] ?? null, ['active', 'disabled'], true) === false) {
                $this->error($path.'/state', 'enum', 'Expected active or disabled.');
            }

            if (($item['state'] ?? null) === 'disabled') {
                $this->unsupported($path.'/state', 'account_state', 'The current Laravel adapter has no approved disabled-account mapping.');
            }

            foreach (['memberships', 'roles', 'direct_permissions', 'grants'] as $field) {
                if (isset($item[$field]) && (is_array($item[$field]) === false || array_is_list($item[$field]) === false)) {
                    $this->error($path.'/'.$field, 'type', 'Expected a list of references.');

                    continue;
                }

                foreach (($item[$field] ?? []) as $i => $reference) {
                    if (is_string($reference) === false) {
                        $this->error($path.'/'.$field.'/'.$i, 'type', 'Expected a string reference.');

                        continue;
                    }

                    $target = match ($field) {
                        'memberships' => 'memberships',
                        'roles' => 'roles',
                        'grants' => 'grants',
                        default => null,
                    };
                    if ($target !== null) {
                        $this->reference($reference, $target, $path.'/'.$field.'/'.$i);
                    } elseif ($reference === '') {
                        $this->error($path.'/'.$field.'/'.$i, 'empty_permission', 'Permission names must not be empty.');
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateAccountMembershipConsistency(array $fixture): void
    {
        $membershipOwners = [];
        foreach ($this->items($fixture, 'memberships') as [$membership, $path]) {
            if (is_string($membership['alias'] ?? null) && is_string($membership['account'] ?? null)) {
                $membershipOwners[$membership['alias']] = $membership['account'];
            }
        }

        $accountMemberships = [];
        foreach ($this->items($fixture, 'accounts') as [$account, $path]) {
            $accountAlias = $account['alias'] ?? null;
            foreach (($account['memberships'] ?? []) as $index => $membershipAlias) {
                if (is_string($membershipAlias) === false || isset($membershipOwners[$membershipAlias]) === false) {

                    continue;
                }

                $accountMemberships[$membershipAlias] = true;
                if ($membershipOwners[$membershipAlias] !== $accountAlias) {
                    $this->error($path.'/memberships/'.$index, 'membership_owner_mismatch', 'Membership belongs to a different account.');
                }
            }
        }

        foreach ($membershipOwners as $membershipAlias => $accountAlias) {
            if (isset($accountMemberships[$membershipAlias]) === false) {
                $membershipPath = $this->aliases['memberships'][$membershipAlias] ?? '/aliases/memberships';
                $this->error($membershipPath.'/alias', 'membership_not_listed', 'Membership is not listed by its owning account.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateUnits(array $fixture): void
    {
        $parents = [];
        foreach ($this->items($fixture, 'units') as [$item, $path]) {
            if (is_bool($item['active'] ?? null) === false) {
                $this->error($path.'/active', 'type', 'Expected a boolean.');
            }
            $parent = $item['parent'] ?? null;
            if ($parent !== null && is_string($parent) === false) {
                $this->error($path.'/parent', 'type', 'Expected a unit alias or null.');
            } elseif (is_string($parent)) {
                $this->reference($parent, 'units', $path.'/parent');
                $parents[$item['alias'] ?? ''] = $parent;
            }
        }

        foreach ($parents as $alias => $parent) {
            $seen = [$alias => true];
            $cursor = $parent;
            while (isset($parents[$cursor])) {
                if (isset($seen[$cursor])) {
                    $this->error($this->aliases['units'][$alias] ?? '/aliases/units', 'unit_cycle', 'Unit hierarchy contains a cycle.');

                    break;
                }
                $seen[$cursor] = true;
                $cursor = $parents[$cursor];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateMemberships(array $fixture): void
    {
        $primary = [];
        $pairs = [];
        foreach ($this->items($fixture, 'memberships') as [$item, $path]) {
            $account = $item['account'] ?? null;
            $unit = $item['unit'] ?? null;
            if (is_string($account)) {
                $this->reference($account, 'accounts', $path.'/account');
            } else {
                $this->error($path.'/account', 'required_reference', 'Expected an account alias.');
            }
            if (is_string($unit)) {
                $this->reference($unit, 'units', $path.'/unit');
            } else {
                $this->error($path.'/unit', 'required_reference', 'Expected a unit alias.');
            }

            if (is_bool($item['primary'] ?? null) === false) {
                $this->error($path.'/primary', 'type', 'Expected a boolean.');
            } elseif ($item['primary'] && is_string($account)) {
                if (isset($primary[$account])) {
                    $this->error($path.'/primary', 'multiple_primary', 'An account may have at most one primary membership.');
                }
                $primary[$account] = true;
            }

            if (is_string($account) && is_string($unit)) {
                $pair = $account.'|'.$unit;
                if (isset($pairs[$pair])) {
                    $this->error($path, 'duplicate_membership', 'An account may have only one membership per unit.');
                }
                $pairs[$pair] = true;
            }

            foreach (['valid_from', 'valid_until'] as $field) {
                if (array_key_exists($field, $item)) {
                    $this->date($item[$field], $path.'/'.$field, true);
                    if ($item[$field] !== null) {
                        $this->unsupported($path.'/'.$field, 'membership_validity', 'The current user_units schema has no equivalent validity column.');
                    }
                }
            }
            $this->validateDateRange($item, $path);
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateRoles(array $fixture): void
    {
        foreach ($this->items($fixture, 'roles') as [$item, $path]) {
            if (is_array($item['permissions'] ?? null) === false || array_is_list($item['permissions']) === false) {
                $this->error($path.'/permissions', 'type', 'Expected an array of permission names.');

                continue;
            }
            foreach ($item['permissions'] as $index => $permission) {
                if (is_string($permission) === false || $permission === '') {
                    $this->error($path.'/permissions/'.$index, 'type', 'Expected a non-empty permission name.');
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateGrants(array $fixture): void
    {
        foreach ($this->items($fixture, 'grants') as [$item, $path]) {
            if (is_string($item['account'] ?? null)) {
                $this->reference($item['account'], 'accounts', $path.'/account');
            } else {
                $this->error($path.'/account', 'required_reference', 'Expected an account alias.');
            }
            $this->scope($item['scope'] ?? null, $path.'/scope');
            $this->unsupported($path, 'domain_grant', 'No confirmed Laravel domain Grant model is available in this adapter slice.');
            foreach (['valid_from', 'valid_until'] as $field) {
                if (array_key_exists($field, $item)) {
                    $this->date($item[$field], $path.'/'.$field, true);
                }
            }
            $this->validateDateRange($item, $path);
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateRecords(array $fixture): void
    {
        foreach ($this->items($fixture, 'records') as [$item, $path]) {
            foreach (['recording_unit', 'subject_unit'] as $field) {
                $value = $item[$field] ?? null;
                if ($value !== null && is_string($value)) {
                    $this->reference($value, 'units', $path.'/'.$field);
                } elseif ($value !== null) {
                    $this->error($path.'/'.$field, 'type', 'Expected a unit alias or null.');
                }
            }
            foreach (['owner', 'creator', 'assignee'] as $field) {
                $value = $item[$field] ?? null;
                if ($value !== null && is_string($value)) {
                    $this->reference($value, 'accounts', $path.'/'.$field);
                } elseif ($value !== null) {
                    $this->error($path.'/'.$field, 'type', 'Expected an account alias or null.');
                }
            }
            if (is_int($item['version'] ?? null) === false || $item['version'] < 1) {
                $this->error($path.'/version', 'positive_integer', 'Expected a positive integer version.');
            }
            $this->unsupported($path, 'record_model', 'Record persistence is outside the confirmed Laravel adapter slice.');
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateWorkflows(array $fixture): void
    {
        foreach ($this->items($fixture, 'workflow_definitions') as [$item, $path]) {
            $states = $item['states'] ?? null;
            if (is_array($states) === false || array_is_list($states) === false || $states === []) {
                $this->error($path.'/states', 'type', 'Expected a non-empty list of states.');
                $states = [];
            }
            $transitions = $item['transitions'] ?? [];
            if (is_array($transitions) === false || array_is_list($transitions) === false) {
                $this->error($path.'/transitions', 'type', 'Expected a list of transitions.');
                $transitions = [];
            }
            foreach ($transitions as $index => $transition) {
                $transitionPath = $path.'/transitions/'.$index;
                if (is_array($transition) === false) {
                    $this->error($transitionPath, 'type', 'Expected a transition object.');

                    continue;
                }
                foreach (['from', 'to'] as $field) {
                    if (in_array($transition[$field] ?? null, $states, true) === false) {
                        $this->error($transitionPath.'/'.$field, 'unknown_state', 'Transition state is not declared in workflow states.');
                    }
                }
                if (is_string($transition['operation'] ?? null) === false || is_string($transition['permission'] ?? null) === false) {
                    $this->error($transitionPath, 'transition_fields', 'Transition requires operation and permission strings.');
                }
            }
            $this->unsupported($path, 'workflow_model', 'Workflow persistence is outside the confirmed Laravel adapter slice.');
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     */
    private function validateDelegations(array $fixture): void
    {
        foreach ($this->items($fixture, 'delegations') as [$item, $path]) {
            foreach (['grantor', 'delegate'] as $field) {
                if (is_string($item[$field] ?? null)) {
                    $this->reference($item[$field], 'accounts', $path.'/'.$field);
                } else {
                    $this->error($path.'/'.$field, 'required_reference', 'Expected an account alias.');
                }
            }
            if (is_array($item['permissions'] ?? null) === false || array_is_list($item['permissions']) === false) {
                $this->error($path.'/permissions', 'type', 'Expected a list of permission names.');
            } else {
                foreach ($item['permissions'] as $index => $permission) {
                    if (is_string($permission) === false || $permission === '') {
                        $this->error($path.'/permissions/'.$index, 'type', 'Expected a non-empty permission name.');
                    }
                }
            }
            $this->scope($item['scope'] ?? null, $path.'/scope');
            if (is_bool($item['redelegation'] ?? null) === false) {
                $this->error($path.'/redelegation', 'type', 'Expected a boolean.');
            }
            foreach (['valid_from', 'valid_until'] as $field) {
                if (array_key_exists($field, $item)) {
                    $this->date($item[$field], $path.'/'.$field, true);
                }
            }
            $this->validateDateRange($item, $path);
            $this->unsupported($path, 'delegation_model', 'No confirmed Laravel Delegation model is available in this adapter slice.');
        }
    }

    private function scope(mixed $scope, string $path): void
    {
        if (is_array($scope) === false || is_string($scope['type'] ?? null) === false) {
            $this->error($path, 'scope_type', 'Expected a scope object with a type.');

            return;
        }
        if (in_array($scope['type'], ['unit', 'unit_and_descendants'], true)) {
            if (is_string($scope['unit'] ?? null) === false) {
                $this->error($path.'/unit', 'required_reference', 'Expected a unit alias.');
            } else {
                $this->reference($scope['unit'], 'units', $path.'/unit');
            }
        } elseif ($scope['type'] !== 'global') {
            $this->error($path.'/type', 'scope_enum', 'Unsupported scope type.');
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function validateDateRange(array $item, string $path): void
    {
        if (is_string($item['valid_from'] ?? null) === false || is_string($item['valid_until'] ?? null) === false) {

            return;
        }

        try {
            if (new DateTimeImmutable($item['valid_until']) < new DateTimeImmutable($item['valid_from'])) {
                $this->error($path.'/valid_until', 'invalid_date_range', 'valid_until must not be earlier than valid_from.');
            }
        } catch (Throwable) {
            // The individual date validator already reports malformed values.
        }
    }

    private function reference(string $alias, string $collection, string $path): void
    {
        if (isset($this->aliases[$collection][$alias]) === false) {
            $this->error($path, 'unknown_reference', 'Reference does not resolve to an alias in '.$collection.'.');
        }
    }

    private function date(mixed $value, string $path, bool $nullable): void
    {
        if ($value === null && $nullable) {

            return;
        }
        if (is_string($value) === false || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})\z/D', $value) !== 1) {
            $this->error($path, 'datetime_format', 'Expected an ISO-8601 datetime string'.($nullable ? ' or null.' : '.'));

            return;
        }
        try {
            new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable) {
            $this->error($path, 'datetime_invalid', 'Datetime value is not valid.');

            return;
        }

        $lastErrors = DateTimeImmutable::getLastErrors();

        if (is_array($lastErrors) && ($lastErrors['warning_count'] > 0 || $lastErrors['error_count'] > 0)) {
            $this->error($path, 'datetime_invalid', 'Datetime value is not valid.');
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return list<array{0: array<string, mixed>, 1: string}>
     */
    private function items(array $fixture, string $collection): array
    {
        $items = $fixture['aliases'][$collection] ?? [];
        if (is_array($items) === false || array_is_list($items) === false) {

            return [];
        }

        $result = [];
        foreach ($items as $index => $item) {
            if (is_array($item)) {
                $result[] = [$item, '/aliases/'.$collection.'/'.$index];
            }
        }

        return $result;
    }

    private function error(string $path, string $code, string $message): void
    {
        $this->errors[] = compact('path', 'code', 'message');
    }

    private function unsupported(string $path, string $code, string $message): void
    {
        $this->unsupported[] = compact('path', 'code', 'message');
    }

    /**
     * @return array{valid: bool, errors: list<array{path: string, code: string, message: string}>, unsupported: list<array{path: string, code: string, message: string}>}
     */
    private function result(): array
    {
        return [
            'valid' => $this->errors === [],
            'errors' => $this->errors,
            'unsupported' => $this->unsupported,
        ];
    }
}
