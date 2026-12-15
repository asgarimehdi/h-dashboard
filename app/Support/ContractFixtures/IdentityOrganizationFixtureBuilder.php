<?php

namespace App\Support\ContractFixtures;

use App\Models\Estekhdam;
use App\Models\Person;
use App\Models\Radif;
use App\Models\Semat;
use App\Models\Tahsil;
use App\Models\Unit;
use App\Models\User;
use App\Support\Testing\ResolvedTestDatabase;
use App\Support\Testing\TestDatabaseResolver;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Builds the `identity-organization-v1` Laravel contract slice.
 *
 * The builder is independent of Artisan and of input files. It only consumes
 * an already-validated, already-projected shared fixture and Laravel overlay,
 * creates exactly the explicit rows they describe, and records the resulting
 * resource identities and aliases in the same Run manifest.
 *
 * Construction runs inside one PostgreSQL transaction. The manifest's complete
 * resource/alias set is published atomically before commit; a failed build
 * rolls the database back and marks the Run as failed with no claimed rows.
 *
 * Supported: explicit lookup rows (`tahsils`, `estekhdams`, `radifs`, `semats`),
 * the fixture Unit hierarchy, Person then User rows preserving
 * `users.n_code -> persons.n_code`, and selected memberships. Primary membership
 * changes always go through `User::setPrimaryUnit()`.
 *
 * Explicitly unsupported (and rejected rather than silently mapped): disabled
 * accounts, roles/permissions, Grants, Records, Workflow definitions,
 * Delegations, and non-null Membership validity boundaries.
 */
final class IdentityOrganizationFixtureBuilder
{
    public const PROFILE = 'identity-organization-v1';

    /** @var list<string> */
    private const LOOKUP_TABLES = ['tahsils', 'estekhdams', 'radifs', 'semats'];

    /**
     * @param  (Closure(string): void)|null  $failureInjector
     *                                                         Test hook receiving each construction stage name before it runs.
     */
    public function __construct(
        private readonly RunRegistry $runs,
        private readonly ?Closure $failureInjector = null,
        private readonly ?DatabaseConnectionPreflight $connectionPreflight = null,
    ) {}

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $overlay
     * @return array{
     *     run_id: string,
     *     status: string,
     *     resources: list<array{type: string, id: string}>,
     *     aliases: array<string, array{type: string, id: string}>,
     *     manifest: array<string, mixed>
     * }
     */
    public function prepare(array $fixture, array $overlay, ?ResolvedTestDatabase $expectedDatabase = null): array
    {
        $plan = $this->plan($fixture, $overlay);
        $resolvedDatabase = $expectedDatabase ?? TestDatabaseResolver::forCurrentProcess()->resolve();
        $preflight = $this->connectionPreflight ?? new DatabaseConnectionPreflight(app(DatabaseManager::class));

        // Fail before creating a run directory or opening a transaction when
        // the actual Laravel connection is not the resolved test database.
        $preflight->assertMatches($resolvedDatabase);

        $run = $this->runs->create();
        $runId = (string) $run['run_id'];
        $stage = 'collision_check';
        $committed = false;

        /** @var list<array{type: string, id: string}> $resources */
        $resources = [];
        /** @var array<string, array{type: string, id: string}> $aliases */
        $aliases = [];

        try {
            // Re-check immediately before the transaction so a connection
            // switch after the first preflight cannot redirect the write.
            $stage = 'connection_preflight';
            $preflight->assertMatches($resolvedDatabase);

            $stage = 'collision_check';
            DB::transaction(function () use ($plan, $runId, &$resources, &$aliases, &$stage): void {
                // Read-only collision check happens before the first write.
                // Existing fixture rows are never silently reused.
                $this->assertNoCollisions($plan['accounts']);

                $stage = 'before_lookups';
                $this->trigger($stage);
                $lookupIds = [];
                foreach ($plan['lookups'] as $lookup) {
                    $id = $this->createLookup($lookup['table'], $lookup['name']);
                    $lookupIds[$lookup['table']][$lookup['alias']] = $id;
                    $resources[] = ['type' => $lookup['type'], 'id' => (string) $id];
                    $aliases[$lookup['alias']] = ['type' => $lookup['type'], 'id' => (string) $id];
                }
                $stage = 'after_lookups';
                $this->trigger($stage);

                $stage = 'before_units';
                $this->trigger($stage);
                /** @var array<string, int> $unitIds */
                $unitIds = [];
                foreach ($plan['units'] as $unit) {
                    $parentId = $unit['parent'] === null
                        ? null
                        : $this->unitId($unitIds, $unit['parent']);

                    $createdUnit = Unit::query()->create([
                        'name' => $unit['alias'],
                        'parent_id' => $parentId,
                        'is_active' => $unit['active'],
                    ]);
                    $unitId = (int) $createdUnit->id;
                    $unitIds[$unit['alias']] = $unitId;
                    $resources[] = ['type' => 'unit', 'id' => (string) $unitId];
                    $aliases[$unit['alias']] = ['type' => 'unit', 'id' => (string) $unitId];
                }
                $stage = 'after_units';
                $this->trigger($stage);

                $stage = 'before_persons';
                $this->trigger($stage);
                /** @var array<string, int> $personIds */
                $personIds = [];
                /** @var array<string, string> $personNCodes */
                $personNCodes = [];
                foreach ($plan['accounts'] as $account) {
                    $createdPerson = Person::query()->create([
                        'n_code' => $account['n_code'],
                        'f_name' => $account['f_name'],
                        'l_name' => $account['l_name'],
                        't_id' => $this->lookupId($lookupIds, 'tahsils', $account['tahsil']),
                        'e_id' => $this->lookupId($lookupIds, 'estekhdams', $account['estekhdam']),
                        'r_id' => $this->lookupId($lookupIds, 'radifs', $account['radif']),
                        's_id' => $this->lookupId($lookupIds, 'semats', $account['semat']),
                        'u_id' => $this->unitId($unitIds, $account['person_unit']),
                    ]);
                    $personId = (int) $createdPerson->id;
                    $personIds[$account['alias']] = $personId;
                    $personNCodes[$account['alias']] = (string) $createdPerson->n_code;
                    $resources[] = ['type' => 'person', 'id' => (string) $personId];
                    $aliases[$account['person_alias']] = ['type' => 'person', 'id' => (string) $personId];
                }
                $stage = 'after_persons';
                $this->trigger($stage);

                $stage = 'before_users';
                $this->trigger($stage);
                /** @var array<string, User> $usersByAccount */
                $usersByAccount = [];
                foreach ($plan['accounts'] as $account) {
                    // The raw random value is ephemeral and never logged or
                    // persisted; the User password cast stores only its hash.
                    $createdUser = User::query()->create([
                        'n_code' => $personNCodes[$account['alias']],
                        'password' => bin2hex(random_bytes(32)),
                    ]);
                    $userId = (int) $createdUser->id;
                    $usersByAccount[$account['alias']] = $createdUser;
                    $resources[] = ['type' => 'account', 'id' => (string) $userId];
                    $aliases[$account['alias']] = ['type' => 'account', 'id' => (string) $userId];
                }
                $stage = 'after_users';
                $this->trigger($stage);

                $stage = 'before_memberships';
                $this->trigger($stage);
                foreach ($plan['memberships'] as $membership) {
                    $user = $usersByAccount[$membership['account']] ?? null;
                    if ($user === null) {
                        throw new RuntimeException('Membership references an account that was not created.');
                    }

                    $unitId = $this->unitId($unitIds, $membership['unit']);

                    if ($membership['primary']) {
                        // The sanctioned writer; it clears any old primary and
                        // attaches a missing pivot as staff before promoting it.
                        $user->setPrimaryUnit($unitId);
                    } else {
                        // Never write `is_primary = true` directly: the partial
                        // unique index allows one primary per user. A false row
                        // cannot violate it and does not bypass setPrimaryUnit.
                        $user->units()->attach($unitId, ['role' => 'staff', 'is_primary' => false]);
                    }

                    $pivotId = DB::table('user_units')
                        ->where('user_id', (int) $user->getKey())
                        ->where('unit_id', $unitId)
                        ->value('id');

                    if ($pivotId === null) {
                        throw new RuntimeException('A created membership row could not be identified.');
                    }

                    $normalizedPivotId = (string) $pivotId;
                    $resources[] = ['type' => 'membership', 'id' => $normalizedPivotId];
                    $aliases[$membership['alias']] = ['type' => 'membership', 'id' => $normalizedPivotId];
                }
                $stage = 'after_memberships';
                $this->trigger($stage);

                $stage = 'before_manifest';
                $this->trigger($stage);
                // One atomic manifest write while the transaction is open. If
                // this fails, the throwable rolls the database back.
                $this->runs->recordRun($runId, $resources, $aliases);

                $stage = 'before_commit';
                $this->trigger($stage);
            });

            $committed = true;

            $stage = 'after_commit';
            $this->trigger($stage);

            $this->runs->markPrepared($runId);
            $manifest = $this->runs->get($runId);

            return [
                'run_id' => $runId,
                'status' => (string) ($manifest['status'] ?? ''),
                'resources' => $resources,
                'aliases' => $aliases,
                'manifest' => $manifest,
            ];
        } catch (Throwable $exception) {
            try {
                // Before commit the database transaction rolled back, so the
                // manifest must drop any staged identities. After commit the
                // rows are real and stay recorded for exact future cleanup.
                $this->runs->markFailed($runId, ! $committed, $stage);
            } catch (Throwable) {
                // Preserve the original build failure; do not mask it with a
                // secondary manifest-update error.
            }

            throw new ContractFixtureBuildException(
                sprintf('Contract fixture build failed at stage [%s]: %s', $stage, $exception->getMessage()),
                $runId,
                $stage,
                $exception,
            );
        }
    }

    private function trigger(string $stage): void
    {
        if ($this->failureInjector !== null) {
            ($this->failureInjector)($stage);
        }
    }

    /**
     * @param  list<array{alias: string, person_alias: string, n_code: string, f_name: string, l_name: string, tahsil: string, estekhdam: string, radif: string, semat: string, person_unit: string}>  $accounts
     */
    private function assertNoCollisions(array $accounts): void
    {
        if ($accounts === []) {
            return;
        }

        $nCodes = array_map(
            static fn (array $account): string => $account['n_code'],
            $accounts,
        );

        $personConflicts = DB::table('persons')->whereIn('n_code', $nCodes)->pluck('n_code')->all();
        if ($personConflicts !== []) {
            throw new RuntimeException('Existing Person row(s) already use synthetic national code(s): '.implode(', ', array_map('strval', $personConflicts)).'.');
        }

        $userConflicts = DB::table('users')->whereIn('n_code', $nCodes)->pluck('n_code')->all();
        if ($userConflicts !== []) {
            throw new RuntimeException('Existing User row(s) already use synthetic national code(s): '.implode(', ', array_map('strval', $userConflicts)).'.');
        }
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $overlay
     * @return array{
     *     lookups: list<array{table: string, type: string, alias: string, name: string}>,
     *     units: list<array{alias: string, parent: ?string, active: bool}>,
     *     accounts: list<array{alias: string, person_alias: string, n_code: string, f_name: string, l_name: string, tahsil: string, estekhdam: string, radif: string, semat: string, person_unit: string}>,
     *     memberships: list<array{alias: string, account: string, unit: string, primary: bool}>
     * }
     */
    private function plan(array $fixture, array $overlay): array
    {
        $aliases = $fixture['aliases'] ?? null;
        if (is_array($aliases) === false) {
            throw new RuntimeException('Fixture aliases must be an object.');
        }

        foreach (['roles', 'grants', 'records', 'workflow_definitions', 'delegations'] as $collection) {
            if (($aliases[$collection] ?? []) !== []) {
                throw new RuntimeException("Fixture collection [{$collection}] is not supported by the identity-organization-v1 builder.");
            }
        }

        /** @var array<string, true> $seenAliases */
        $seenAliases = [];

        $lookups = $this->planLookups($overlay, $seenAliases);
        $lookupAliases = [];
        foreach ($lookups as $lookup) {
            $lookupAliases[$lookup['table']][$lookup['alias']] = true;
        }

        $units = $this->planUnits($aliases, $seenAliases);
        $unitAliases = [];
        foreach ($units as $unit) {
            $unitAliases[$unit['alias']] = true;
        }

        $accounts = $this->planAccounts($aliases, $overlay, $lookupAliases, $unitAliases, $seenAliases);
        $accountAliases = [];
        foreach ($accounts as $account) {
            $accountAliases[$account['alias']] = true;
        }

        $memberships = $this->planMemberships($aliases, $accountAliases, $unitAliases, $seenAliases);

        return [
            'lookups' => $lookups,
            'units' => $units,
            'accounts' => $accounts,
            'memberships' => $memberships,
        ];
    }

    /**
     * @param  array<string, mixed>  $overlay
     * @param  array<string, true>  $seenAliases
     * @return list<array{table: string, type: string, alias: string, name: string}>
     */
    private function planLookups(array $overlay, array &$seenAliases): array
    {
        $lookupDefinitions = $overlay['lookups'] ?? null;
        if (is_array($lookupDefinitions) === false) {
            throw new RuntimeException('Laravel overlay lookups must be an object.');
        }

        $planned = [];
        foreach (self::LOOKUP_TABLES as $table) {
            $entries = $lookupDefinitions[$table] ?? null;
            if (is_array($entries) === false || array_is_list($entries) === false || $entries === []) {
                throw new RuntimeException("Laravel overlay lookups [{$table}] must be a non-empty list.");
            }

            foreach ($entries as $entry) {
                if (is_array($entry) === false) {
                    throw new RuntimeException("Laravel overlay lookup [{$table}] entry must be an object.");
                }

                $alias = $entry['alias'] ?? null;
                $name = $entry['name'] ?? null;
                if (is_string($alias) === false || $alias === '') {
                    throw new RuntimeException("Laravel overlay lookup [{$table}] requires an alias.");
                }
                if (is_string($name) === false || trim($name) === '') {
                    throw new RuntimeException("Laravel overlay lookup alias [{$alias}] requires a name.");
                }

                $this->claimAlias($alias, 'lookup', $seenAliases);
                $planned[] = [
                    'table' => $table,
                    'type' => $this->lookupType($table),
                    'alias' => $alias,
                    'name' => $name,
                ];
            }
        }

        return $planned;
    }

    /**
     * @param  array<string, mixed>  $aliases
     * @param  array<string, true>  $seenAliases
     * @return list<array{alias: string, parent: ?string, active: bool}>
     */
    private function planUnits(array $aliases, array &$seenAliases): array
    {
        $rawUnits = $aliases['units'] ?? null;
        if (is_array($rawUnits) === false || array_is_list($rawUnits) === false) {
            throw new RuntimeException('Fixture units must be an array.');
        }

        $unitMap = [];
        foreach ($rawUnits as $unit) {
            if (is_array($unit) === false) {
                throw new RuntimeException('Fixture unit entry must be an object.');
            }

            $alias = $unit['alias'] ?? null;
            if (is_string($alias) === false || $alias === '') {
                throw new RuntimeException('Fixture unit requires an alias.');
            }
            if (isset($unitMap[$alias])) {
                throw new RuntimeException("Fixture unit alias [{$alias}] is duplicated.");
            }

            $parent = $unit['parent'] ?? null;
            if ($parent !== null && is_string($parent) === false) {
                throw new RuntimeException("Fixture unit [{$alias}] parent must be an alias or null.");
            }

            $active = $unit['active'] ?? null;
            if (is_bool($active) === false) {
                throw new RuntimeException("Fixture unit [{$alias}] active flag must be a boolean.");
            }

            $this->claimAlias($alias, 'unit', $seenAliases);
            $unitMap[$alias] = ['alias' => $alias, 'parent' => $parent, 'active' => $active];
        }

        foreach ($unitMap as $unit) {
            if ($unit['parent'] !== null && isset($unitMap[$unit['parent']]) === false) {
                throw new RuntimeException("Fixture unit [{$unit['alias']}] references missing parent [{$unit['parent']}].");
            }
        }

        // Stable parent-before-child order regardless of input order. The
        // loop failing to make progress means the hierarchy contains a cycle.
        $ordered = [];
        $resolved = [];
        $pending = array_keys($unitMap);
        while ($pending !== []) {
            $remaining = [];
            $progress = false;
            foreach ($pending as $alias) {
                $parent = $unitMap[$alias]['parent'];
                if ($parent === null || isset($resolved[$parent])) {
                    $ordered[] = $unitMap[$alias];
                    $resolved[$alias] = true;
                    $progress = true;
                } else {
                    $remaining[] = $alias;
                }
            }

            if ($progress === false) {
                throw new RuntimeException('Fixture unit hierarchy contains a cycle.');
            }

            $pending = $remaining;
        }

        return $ordered;
    }

    /**
     * @param  array<string, mixed>  $aliases
     * @param  array<string, mixed>  $overlay
     * @param  array<string, array<string, true>>  $lookupAliases
     * @param  array<string, true>  $unitAliases
     * @param  array<string, true>  $seenAliases
     * @return list<array{alias: string, person_alias: string, n_code: string, f_name: string, l_name: string, tahsil: string, estekhdam: string, radif: string, semat: string, person_unit: string}>
     */
    private function planAccounts(
        array $aliases,
        array $overlay,
        array $lookupAliases,
        array $unitAliases,
        array &$seenAliases,
    ): array {
        $profiles = $overlay['accounts'] ?? null;
        if (is_array($profiles) === false || array_is_list($profiles) === false) {
            throw new RuntimeException('Laravel overlay accounts must be an array.');
        }

        $profilesByAccount = [];
        foreach ($profiles as $profile) {
            if (is_array($profile) === false) {
                throw new RuntimeException('Laravel overlay account profile must be an object.');
            }

            $accountAlias = $profile['account'] ?? null;
            if (is_string($accountAlias) === false || $accountAlias === '') {
                throw new RuntimeException('Laravel overlay account profile requires an account alias.');
            }
            if (isset($profilesByAccount[$accountAlias])) {
                throw new RuntimeException("Laravel overlay account alias [{$accountAlias}] is duplicated.");
            }

            $profilesByAccount[$accountAlias] = $profile;
        }

        $rawAccounts = $aliases['accounts'] ?? null;
        if (is_array($rawAccounts) === false || array_is_list($rawAccounts) === false) {
            throw new RuntimeException('Fixture accounts must be an array.');
        }

        $planned = [];
        $seenAccounts = [];
        $seenNCodes = [];

        foreach ($rawAccounts as $account) {
            if (is_array($account) === false) {
                throw new RuntimeException('Fixture account entry must be an object.');
            }

            $accountAlias = $account['alias'] ?? null;
            if (is_string($accountAlias) === false || $accountAlias === '') {
                throw new RuntimeException('Fixture account requires an alias.');
            }
            if (isset($seenAccounts[$accountAlias])) {
                throw new RuntimeException("Fixture account alias [{$accountAlias}] is duplicated.");
            }

            $this->claimAlias($accountAlias, 'account', $seenAliases);
            $personAlias = 'P_'.$accountAlias;
            $this->claimAlias($personAlias, 'person', $seenAliases);
            $seenAccounts[$accountAlias] = true;

            if (($account['state'] ?? null) !== 'active') {
                throw new RuntimeException("Account [{$accountAlias}] state is not supported by the identity-organization-v1 builder; only active accounts are allowed.");
            }

            foreach (['roles', 'direct_permissions', 'grants'] as $field) {
                if (($account[$field] ?? []) !== []) {
                    throw new RuntimeException("Account field [{$field}] is not supported by the identity-organization-v1 builder.");
                }
            }

            $profile = $profilesByAccount[$accountAlias] ?? null;
            if (is_array($profile) === false) {
                throw new RuntimeException("Laravel overlay is missing a Person profile for account [{$accountAlias}].");
            }

            $nCode = $profile['n_code'] ?? null;
            if (is_string($nCode) === false || preg_match('/\A\d{10}\z/D', $nCode) !== 1) {
                throw new RuntimeException("Account [{$accountAlias}] requires a 10-digit synthetic national code.");
            }
            if (isset($seenNCodes[$nCode])) {
                throw new RuntimeException("Synthetic national code [{$nCode}] is duplicated in the build plan.");
            }
            $seenNCodes[$nCode] = true;

            $fName = $profile['f_name'] ?? null;
            $lName = $profile['l_name'] ?? null;
            if (is_string($fName) === false || trim($fName) === '' || is_string($lName) === false || trim($lName) === '') {
                throw new RuntimeException("Account [{$accountAlias}] requires non-empty first and last names.");
            }

            foreach (['tahsil' => 'tahsils', 'estekhdam' => 'estekhdams', 'radif' => 'radifs', 'semat' => 'semats'] as $field => $table) {
                $reference = $profile[$field] ?? null;
                if (is_string($reference) === false || isset($lookupAliases[$table][$reference]) === false) {
                    throw new RuntimeException("Account [{$accountAlias}] references an undeclared {$table} alias.");
                }
            }

            $personUnit = $profile['person_unit'] ?? null;
            if (is_string($personUnit) === false || isset($unitAliases[$personUnit]) === false) {
                throw new RuntimeException("Account [{$accountAlias}] references an undeclared Person unit alias.");
            }

            $planned[] = [
                'alias' => $accountAlias,
                'person_alias' => $personAlias,
                'n_code' => $nCode,
                'f_name' => $fName,
                'l_name' => $lName,
                'tahsil' => (string) $profile['tahsil'],
                'estekhdam' => (string) $profile['estekhdam'],
                'radif' => (string) $profile['radif'],
                'semat' => (string) $profile['semat'],
                'person_unit' => $personUnit,
            ];
        }

        foreach (array_keys($profilesByAccount) as $profileAccount) {
            if (isset($seenAccounts[$profileAccount]) === false) {
                throw new RuntimeException("Laravel overlay reference to unknown fixture account [{$profileAccount}].");
            }
        }

        return $planned;
    }

    /**
     * @param  array<string, mixed>  $aliases
     * @param  array<string, true>  $accountAliases
     * @param  array<string, true>  $unitAliases
     * @param  array<string, true>  $seenAliases
     * @return list<array{alias: string, account: string, unit: string, primary: bool}>
     */
    private function planMemberships(
        array $aliases,
        array $accountAliases,
        array $unitAliases,
        array &$seenAliases,
    ): array {
        $rawMemberships = $aliases['memberships'] ?? null;
        if (is_array($rawMemberships) === false || array_is_list($rawMemberships) === false) {
            throw new RuntimeException('Fixture memberships must be an array.');
        }

        $planned = [];
        $seenMembershipAliases = [];
        $seenPairs = [];
        $primaryAccounts = [];

        foreach ($rawMemberships as $membership) {
            if (is_array($membership) === false) {
                throw new RuntimeException('Fixture membership entry must be an object.');
            }

            $alias = $membership['alias'] ?? null;
            if (is_string($alias) === false || $alias === '') {
                throw new RuntimeException('Fixture membership requires an alias.');
            }
            if (isset($seenMembershipAliases[$alias])) {
                throw new RuntimeException("Fixture membership alias [{$alias}] is duplicated.");
            }
            $this->claimAlias($alias, 'membership', $seenAliases);
            $seenMembershipAliases[$alias] = true;

            $account = $membership['account'] ?? null;
            $unit = $membership['unit'] ?? null;
            if (is_string($account) === false || isset($accountAliases[$account]) === false) {
                throw new RuntimeException("Membership [{$alias}] references an account that is not in the build plan.");
            }
            if (is_string($unit) === false || isset($unitAliases[$unit]) === false) {
                throw new RuntimeException("Membership [{$alias}] references a unit that is not in the build plan.");
            }

            $pair = $account.'|'.$unit;
            if (isset($seenPairs[$pair])) {
                throw new RuntimeException("Membership [{$alias}] duplicates another membership for the same account and unit.");
            }
            $seenPairs[$pair] = true;

            $primary = $membership['primary'] ?? null;
            if (is_bool($primary) === false) {
                throw new RuntimeException("Membership [{$alias}] primary flag must be a boolean.");
            }

            if ($primary) {
                if (isset($primaryAccounts[$account])) {
                    throw new RuntimeException("Account [{$account}] has more than one primary membership in the build plan.");
                }
                $primaryAccounts[$account] = true;
            }

            foreach (['valid_from', 'valid_until'] as $field) {
                if (array_key_exists($field, $membership) && $membership[$field] !== null) {
                    throw new RuntimeException("Membership field [{$field}] is not supported by the identity-organization-v1 builder.");
                }
            }

            $planned[] = [
                'alias' => $alias,
                'account' => $account,
                'unit' => $unit,
                'primary' => $primary,
            ];
        }

        return $planned;
    }

    /**
     * @param  array<string, true>  $seenAliases
     */
    private function claimAlias(string $alias, string $label, array &$seenAliases): void
    {
        if (preg_match('/\A[A-Za-z][A-Za-z0-9_.-]{0,63}\z/D', $alias) !== 1) {
            throw new RuntimeException("Invalid {$label} alias [{$alias}].");
        }

        if (isset($seenAliases[$alias])) {
            throw new RuntimeException("Alias [{$alias}] is duplicated across the fixture slice.");
        }

        $seenAliases[$alias] = true;
    }

    private function createLookup(string $table, string $name): int
    {
        return match ($table) {
            'tahsils' => (int) Tahsil::query()->create(['name' => $name])->id,
            'estekhdams' => (int) Estekhdam::query()->create(['name' => $name])->id,
            'radifs' => (int) Radif::query()->create(['name' => $name])->id,
            'semats' => (int) Semat::query()->create(['name' => $name])->id,
            default => throw new RuntimeException("Unsupported lookup table [{$table}]."),
        };
    }

    private function lookupType(string $table): string
    {
        return match ($table) {
            'tahsils' => 'tahsil',
            'estekhdams' => 'estekhdam',
            'radifs' => 'radif',
            'semats' => 'semat',
            default => throw new RuntimeException("Unsupported lookup table [{$table}]."),
        };
    }

    /**
     * @param  array<string, array<string, int>>  $lookupIds
     */
    private function lookupId(array $lookupIds, string $table, string $alias): int
    {
        $id = $lookupIds[$table][$alias] ?? null;
        if ($id === null) {
            throw new RuntimeException("Lookup alias [{$alias}] for [{$table}] was not created.");
        }

        return $id;
    }

    /**
     * @param  array<string, int>  $unitIds
     */
    private function unitId(array $unitIds, string $alias): int
    {
        $id = $unitIds[$alias] ?? null;
        if ($id === null) {
            throw new RuntimeException("Unit alias [{$alias}] was not created before its dependent record.");
        }

        return $id;
    }
}
