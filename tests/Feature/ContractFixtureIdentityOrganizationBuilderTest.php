<?php

use App\Models\Tahsil;
use App\Models\User;
use App\Support\ContractFixtures\AliasRegistry;
use App\Support\ContractFixtures\ContractFixtureBuildException;
use App\Support\ContractFixtures\IdentityOrganizationFixtureBuilder;
use App\Support\ContractFixtures\RunRegistry;
use App\Support\Testing\TestDatabaseResolver;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\EphemeralPostgresServer;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function contractBuilderFixture(): array
{
    return [
        'schema_version' => '1.0.0',
        'suite' => 'h-dashboard-contract-tests',
        'fixture_set' => 'core-mvp',
        'clock' => '2026-12-14T10:00:00Z',
        'aliases' => [
            'accounts' => [
                ['alias' => 'U_A', 'state' => 'active', 'memberships' => ['M_A'], 'roles' => [], 'direct_permissions' => [], 'grants' => []],
                ['alias' => 'U_MULTI', 'state' => 'active', 'memberships' => ['M_MULTI_A', 'M_MULTI_B'], 'roles' => [], 'direct_permissions' => [], 'grants' => []],
            ],
            'units' => [
                // Intentionally out of topological order: the builder owns ordering.
                ['alias' => 'UNIT_CHILD', 'parent' => 'UNIT_ROOT', 'active' => true],
                ['alias' => 'UNIT_ROOT', 'parent' => null, 'active' => true],
                ['alias' => 'UNIT_GRANDCHILD', 'parent' => 'UNIT_CHILD', 'active' => false],
            ],
            'memberships' => [
                ['alias' => 'M_A', 'account' => 'U_A', 'unit' => 'UNIT_CHILD', 'primary' => true, 'valid_from' => null, 'valid_until' => null],
                ['alias' => 'M_MULTI_A', 'account' => 'U_MULTI', 'unit' => 'UNIT_ROOT', 'primary' => true, 'valid_from' => null, 'valid_until' => null],
                ['alias' => 'M_MULTI_B', 'account' => 'U_MULTI', 'unit' => 'UNIT_CHILD', 'primary' => false, 'valid_from' => null, 'valid_until' => null],
            ],
            'roles' => [],
            'grants' => [],
            'records' => [],
            'workflow_definitions' => [],
            'delegations' => [],
        ],
    ];
}

function contractBuilderOverlay(): array
{
    return [
        'schema_version' => '1.0.0',
        'adapter' => 'laravel-current-core',
        'lookups' => [
            'tahsils' => [
                ['alias' => 'TAHSIL_TEST', 'name' => 'Contract Test Education'],
                ['alias' => 'TAHSIL_ALT', 'name' => 'Contract Test Education Alt'],
            ],
            'estekhdams' => [['alias' => 'ESTEKHDAM_TEST', 'name' => 'Contract Test Employment']],
            'radifs' => [['alias' => 'RADIF_TEST', 'name' => 'Contract Test Grade']],
            'semats' => [['alias' => 'SEMAT_TEST', 'name' => 'Contract Test Position']],
        ],
        'accounts' => [
            [
                'account' => 'U_A',
                'n_code' => '9900000101',
                'f_name' => 'Contract',
                'l_name' => 'User A',
                'tahsil' => 'TAHSIL_TEST',
                'estekhdam' => 'ESTEKHDAM_TEST',
                'radif' => 'RADIF_TEST',
                'semat' => 'SEMAT_TEST',
                'person_unit' => 'UNIT_CHILD',
            ],
            [
                'account' => 'U_MULTI',
                'n_code' => '9900000102',
                'f_name' => 'Contract',
                'l_name' => 'Multi',
                'tahsil' => 'TAHSIL_ALT',
                'estekhdam' => 'ESTEKHDAM_TEST',
                'radif' => 'RADIF_TEST',
                'semat' => 'SEMAT_TEST',
                'person_unit' => 'UNIT_ROOT',
            ],
        ],
    ];
}

function contractBuilderRunDirectories(string $path): array
{
    if (! is_dir($path)) {
        return [];
    }

    return array_values(array_filter(glob($path.'/*') ?: [], 'is_dir'));
}

function removeContractBuilderDirectory(string $path): void
{
    if (! is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($path);
}

beforeEach(function () {
    $this->runStorage = sys_get_temp_dir().'/contract-builder-'.bin2hex(random_bytes(8));
    config(['verify.contract_fixture_path' => $this->runStorage]);
    $this->runs = new RunRegistry($this->runStorage);
});

afterEach(function () {
    removeContractBuilderDirectory($this->runStorage);
});

it('builds explicit lookups, ordered units, persons, accounts and memberships with exact manifest identities', function () {
    $insertOrder = [];
    DB::listen(function ($query) use (&$insertOrder): void {
        if (preg_match('/\Ainsert\s+into\s+"?(persons|users)"?\s/i', $query->sql, $matches) === 1) {
            $insertOrder[] = $matches[1];
        }
    });

    $result = (new IdentityOrganizationFixtureBuilder($this->runs))
        ->prepare(contractBuilderFixture(), contractBuilderOverlay());

    $runId = $result['run_id'];
    expect($result['status'])->toBe('prepared')
        ->and($runId)->toMatch('/\A[a-f0-9]{32}\z/');

    expect(DB::table('tahsils')->count())->toBe(2)
        ->and(DB::table('estekhdams')->count())->toBe(1)
        ->and(DB::table('radifs')->count())->toBe(1)
        ->and(DB::table('semats')->count())->toBe(1)
        ->and(DB::table('units')->count())->toBe(3)
        ->and(DB::table('persons')->count())->toBe(2)
        ->and(DB::table('users')->count())->toBe(2)
        ->and(DB::table('user_units')->count())->toBe(3);

    $aliases = $result['aliases'];
    $rootId = (int) $aliases['UNIT_ROOT']['id'];
    $childId = (int) $aliases['UNIT_CHILD']['id'];
    $grandchildId = (int) $aliases['UNIT_GRANDCHILD']['id'];

    // Parent-before-child creation also shows up as monotonic serial IDs;
    // the foreign key proves each parent row existed at insert time.
    expect($rootId)->toBeLessThan($childId);
    expect($childId)->toBeLessThan($grandchildId);
    expect(DB::table('units')->where('id', $rootId)->value('parent_id'))->toBeNull();
    expect((int) DB::table('units')->where('id', $childId)->value('parent_id'))->toBe($rootId);
    expect((int) DB::table('units')->where('id', $grandchildId)->value('parent_id'))->toBe($childId);
    expect((bool) DB::table('units')->where('id', $grandchildId)->value('is_active'))->toBeFalse();

    $personA = DB::table('persons')->where('n_code', '9900000101')->first();
    $personMulti = DB::table('persons')->where('n_code', '9900000102')->first();
    expect($personA)->not->toBeNull()
        ->and($personMulti)->not->toBeNull();

    expect((int) $personA->t_id)->toBe((int) $aliases['TAHSIL_TEST']['id'])
        ->and((int) $personA->e_id)->toBe((int) $aliases['ESTEKHDAM_TEST']['id'])
        ->and((int) $personA->r_id)->toBe((int) $aliases['RADIF_TEST']['id'])
        ->and((int) $personA->s_id)->toBe((int) $aliases['SEMAT_TEST']['id'])
        ->and((int) $personA->u_id)->toBe($childId);
    expect((int) $personMulti->t_id)->toBe((int) $aliases['TAHSIL_ALT']['id'])
        ->and((int) $personMulti->u_id)->toBe($rootId);

    // Every Person insert precedes the first User insert, and the User's
    // n_code foreign key resolves to the exact Person row.
    expect($insertOrder)->not->toBeEmpty();
    $firstPerson = array_search('persons', $insertOrder, true);
    $firstUser = array_search('users', $insertOrder, true);
    expect($firstPerson)->not->toBeFalse();
    expect($firstUser)->not->toBeFalse();
    expect($firstPerson)->toBeLessThan($firstUser);

    $accountAId = (int) $aliases['U_A']['id'];
    $accountMultiId = (int) $aliases['U_MULTI']['id'];
    $userA = User::query()->findOrFail($accountAId);
    $userMulti = User::query()->findOrFail($accountMultiId);
    expect($userA->n_code)->toBe($personA->n_code)
        ->and($userA->person?->id)->toBe((int) $personA->id)
        ->and($userMulti->n_code)->toBe($personMulti->n_code)
        ->and($userMulti->person?->id)->toBe((int) $personMulti->id);

    $membershipRows = DB::table('user_units')->get()->keyBy('id');
    $expectMembership = function (string $alias, int $userId, int $unitId, bool $primary) use ($aliases, $membershipRows): void {
        $pivotId = (int) $aliases[$alias]['id'];
        $row = $membershipRows->get($pivotId);
        expect($row)->not->toBeNull();
        expect((int) $row->user_id)->toBe($userId)
            ->and((int) $row->unit_id)->toBe($unitId)
            ->and($row->role)->toBe('staff')
            ->and((bool) $row->is_primary)->toBe($primary);
    };
    $expectMembership('M_A', $accountAId, $childId, true);
    $expectMembership('M_MULTI_A', $accountMultiId, $rootId, true);
    $expectMembership('M_MULTI_B', $accountMultiId, $childId, false);

    expect(DB::table('user_units')->where('user_id', $accountAId)->where('is_primary', true)->count())->toBe(1)
        ->and(DB::table('user_units')->where('user_id', $accountMultiId)->where('is_primary', true)->count())->toBe(1);
    expect((int) $userA->primaryUnit()?->id)->toBe($childId)
        ->and((int) $userMulti->primaryUnit()?->id)->toBe($rootId);

    $manifestPath = $this->runStorage.'/'.$runId.'/manifest.json';
    $manifestJson = (string) file_get_contents($manifestPath);
    $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);

    expect($manifest['run_id'])->toBe($runId)
        ->and($manifest['status'])->toBe('prepared')
        ->and($manifest['resources'])->toBe($result['resources'])
        ->and($manifest['aliases'])->toBe($result['aliases'])
        ->and($manifest['resources'])->toHaveCount(15)
        ->and($manifest['aliases'])->toHaveCount(15);
    expect(array_column($manifest['resources'], 'type'))->toBe([
        'tahsil', 'tahsil', 'estekhdam', 'radif', 'semat',
        'unit', 'unit', 'unit',
        'person', 'person',
        'account', 'account',
        'membership', 'membership', 'membership',
    ]);

    $aliasRegistry = new AliasRegistry($this->runs);
    expect($aliasRegistry->resolve($runId, 'U_A', 'account'))
        ->toBe(['type' => 'account', 'id' => (string) $accountAId]);
    expect($aliasRegistry->resolve($runId, 'U_MULTI', 'account'))
        ->toBe(['type' => 'account', 'id' => (string) $accountMultiId]);
    expect($aliasRegistry->resolve($runId, 'P_U_A', 'person'))
        ->toBe(['type' => 'person', 'id' => (string) $personA->id]);
    expect($aliasRegistry->resolve($runId, 'P_U_MULTI', 'person'))
        ->toBe(['type' => 'person', 'id' => (string) $personMulti->id]);
    expect($manifest['aliases']['P_U_A'])->toBe(['type' => 'person', 'id' => (string) $personA->id]);
    expect($this->runs->resolveAlias($runId, 'P_U_A', 'person'))
        ->toBe(['type' => 'person', 'id' => (string) $personA->id]);
    expect(fn () => $aliasRegistry->resolve($runId, 'P_U_A', 'account'))
        ->toThrow(RuntimeException::class, 'expected type [account]');
    expect($aliasRegistry->resolve($runId, 'UNIT_ROOT', 'unit'))
        ->toBe(['type' => 'unit', 'id' => (string) $rootId]);

    // No credential material or password hash is ever published in the manifest.
    expect($manifestJson)->not->toContain('"password"');
    foreach (User::query()->get() as $user) {
        expect($user->password)->not->toBe('');
        expect($manifestJson)->not->toContain((string) $user->password);
    }
});

it('creates explicit overlay lookup rows without resolving or reusing an existing same-named row', function () {
    $existing = Tahsil::query()->create(['name' => 'Contract Test Education']);
    $existingId = (int) $existing->id;

    $result = (new IdentityOrganizationFixtureBuilder($this->runs))
        ->prepare(contractBuilderFixture(), contractBuilderOverlay());

    $createdId = (int) $result['aliases']['TAHSIL_TEST']['id'];
    expect($createdId)->not->toBe($existingId)
        ->and(DB::table('tahsils')->where('name', 'Contract Test Education')->count())->toBe(2);
    expect((int) DB::table('persons')->where('n_code', '9900000101')->value('t_id'))->toBe($createdId);
});

it('fails on existing person/user key collisions instead of reusing rows and leaves no claimed records', function () {
    $first = (new IdentityOrganizationFixtureBuilder($this->runs))
        ->prepare(contractBuilderFixture(), contractBuilderOverlay());

    $personCount = DB::table('persons')->count();
    $userCount = DB::table('users')->count();
    $unitCount = DB::table('units')->count();
    $lookupCount = DB::table('tahsils')->count();

    $exception = null;

    try {
        (new IdentityOrganizationFixtureBuilder($this->runs))
            ->prepare(contractBuilderFixture(), contractBuilderOverlay());
    } catch (ContractFixtureBuildException $caught) {
        $exception = $caught;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->stage)->toBe('collision_check')
        ->and($exception->getMessage())->toContain('already use synthetic national code')
        ->and($exception->getMessage())->toContain('9900000101');

    expect(DB::table('persons')->count())->toBe($personCount)
        ->and(DB::table('users')->count())->toBe($userCount)
        ->and(DB::table('units')->count())->toBe($unitCount)
        ->and(DB::table('tahsils')->count())->toBe($lookupCount);

    $failedManifest = $this->runs->get($exception->runId);
    expect($failedManifest['status'])->toBe('failed')
        ->and($failedManifest['failure_stage'])->toBe('collision_check')
        ->and($failedManifest['resources'])->toBe([])
        ->and($failedManifest['aliases'])->toBe([]);
    expect($first['status'])->toBe('prepared');
});

it('rolls back database rows and clears manifest records for every pre-commit failure stage', function (string $failingStage) {
    $fixture = contractBuilderFixture();
    $overlay = contractBuilderOverlay();

    $builder = new IdentityOrganizationFixtureBuilder(
        $this->runs,
        static function (string $stage) use ($failingStage): void {
            if ($stage === $failingStage) {
                throw new RuntimeException('injected failure');
            }
        },
    );

    $exception = null;

    try {
        $builder->prepare($fixture, $overlay);
    } catch (ContractFixtureBuildException $caught) {
        $exception = $caught;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->stage)->toBe($failingStage)
        ->and($exception->getMessage())->toContain('injected failure');

    $manifest = $this->runs->get($exception->runId);
    expect($manifest['status'])->toBe('failed')
        ->and($manifest['failure_stage'])->toBe($failingStage)
        ->and($manifest['resources'])->toBe([])
        ->and($manifest['aliases'])->toBe([]);

    foreach (['tahsils', 'estekhdams', 'radifs', 'semats', 'units', 'persons', 'users', 'user_units'] as $table) {
        expect(DB::table($table)->count())->toBe(0, "Table [{$table}] was not rolled back for stage [{$failingStage}].");
    }
})->with([
    'before_lookups',
    'after_lookups',
    'before_units',
    'after_units',
    'before_persons',
    'after_persons',
    'before_users',
    'after_users',
    'before_memberships',
    'after_memberships',
    'before_manifest',
    'before_commit',
]);

it('keeps exact committed manifest identities manageable when failure is injected after commit', function () {
    $builder = new IdentityOrganizationFixtureBuilder(
        $this->runs,
        static function (string $stage): void {
            if ($stage === 'after_commit') {
                throw new RuntimeException('injected post-commit failure');
            }
        },
    );

    $exception = null;

    try {
        $builder->prepare(contractBuilderFixture(), contractBuilderOverlay());
    } catch (ContractFixtureBuildException $caught) {
        $exception = $caught;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->stage)->toBe('after_commit');

    $manifest = $this->runs->get($exception->runId);
    expect($manifest['status'])->toBe('failed')
        ->and($manifest['failure_stage'])->toBe('after_commit')
        ->and($manifest['resources'])->toHaveCount(15)
        ->and($manifest['aliases'])->toHaveCount(15);
    expect(DB::table('users')->count())->toBe(2)
        ->and(DB::table('user_units')->count())->toBe(3);
});

it('rolls back database rows and clears manifest records when manifest publication fails', function () {
    $failingRegistry = new class($this->runStorage) extends RunRegistry
    {
        public function recordRun(string $runId, array $resources, array $aliases): void
        {
            parent::recordRun($runId, $resources, $aliases);
            throw new RuntimeException('simulated manifest publication failure');
        }
    };
    $builder = new IdentityOrganizationFixtureBuilder($failingRegistry);

    $exception = null;

    try {
        $builder->prepare(contractBuilderFixture(), contractBuilderOverlay());
    } catch (ContractFixtureBuildException $caught) {
        $exception = $caught;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->stage)->toBe('before_manifest')
        ->and($exception->getMessage())->toContain('simulated manifest publication failure');

    $manifest = $failingRegistry->get($exception->runId);
    expect($manifest['status'])->toBe('failed')
        ->and($manifest['failure_stage'])->toBe('before_manifest')
        ->and($manifest['resources'])->toBe([])
        ->and($manifest['aliases'])->toBe([]);

    foreach (['tahsils', 'estekhdams', 'radifs', 'semats', 'units', 'persons', 'users', 'user_units'] as $table) {
        expect(DB::table($table)->count())->toBe(0, "Table [{$table}] was not rolled back after manifest failure.");
    }
});

it('rejects a runtime connection that does not match the resolved test database before creating a run', function () {
    $originalDatabase = config('database.connections.pgsql.database');
    config(['database.connections.pgsql.database' => 'h_dashboard']);

    try {
        expect(fn () => (new IdentityOrganizationFixtureBuilder($this->runs))
            ->prepare(contractBuilderFixture(), contractBuilderOverlay()))
            ->toThrow(RuntimeException::class, 'does not match the resolved test database (database)');
    } finally {
        config(['database.connections.pgsql.database' => $originalDatabase]);
    }

    expect(contractBuilderRunDirectories($this->runStorage))->toBe([]);
    foreach (['tahsils', 'estekhdams', 'radifs', 'semats', 'units', 'persons', 'users', 'user_units'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('stops before the transaction when the default connection changes after the first preflight', function () {
    $originalDatabase = config('database.connections.pgsql.database');
    $registry = new class($this->runStorage) extends RunRegistry
    {
        public function create(): array
        {
            config(['database.connections.pgsql.database' => 'h_dashboard']);

            return parent::create();
        }
    };
    $builder = new IdentityOrganizationFixtureBuilder($registry);

    $exception = null;

    try {
        $builder->prepare(contractBuilderFixture(), contractBuilderOverlay());
    } catch (ContractFixtureBuildException $caught) {
        $exception = $caught;
    } finally {
        config(['database.connections.pgsql.database' => $originalDatabase]);
    }

    expect($exception)->not->toBeNull()
        ->and($exception->stage)->toBe('connection_preflight')
        ->and($exception->getMessage())->toContain('does not match the resolved test database (database)');

    $manifest = $registry->get($exception->runId);
    expect($manifest['status'])->toBe('failed')
        ->and($manifest['failure_stage'])->toBe('connection_preflight')
        ->and($manifest['resources'])->toBe([])
        ->and($manifest['aliases'])->toBe([]);

    foreach (['tahsils', 'estekhdams', 'radifs', 'semats', 'units', 'persons', 'users', 'user_units'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
});

it('fails before creating a run, writing or opening a transaction when the live server identity differs', function () {
    $resolved = TestDatabaseResolver::forCurrentProcess()->resolve();
    $server = EphemeralPostgresServer::shared();
    $server->ensureDatabase($resolved->database, $resolved->username, $resolved->password);
    $foreignPdo = $server->connection($resolved->database, $resolved->username, $resolved->password);

    $originalDefault = config('database.default');
    $configuration = config('database.connections.pgsql');
    $events = [];

    Event::listen(TransactionBeginning::class, function () use (&$events): void {
        $events[] = 'transaction-beginning';
    });
    DB::listen(function ($query) use (&$events): void {
        $events[] = $query->sql;
    });

    try {
        config([
            'database.connections.contract_foreign_server' => $configuration,
            'database.default' => 'contract_foreign_server',
        ]);
        $connection = DB::connection('contract_foreign_server');
        $connection->setPdo($foreignPdo);

        expect(fn () => (new IdentityOrganizationFixtureBuilder($this->runs))
            ->prepare(contractBuilderFixture(), contractBuilderOverlay(), $resolved))
            ->toThrow(RuntimeException::class, '(server');

        expect($connection->transactionLevel())->toBe(0);
    } finally {
        DB::purge('contract_foreign_server');
        config([
            'database.default' => $originalDefault,
            'database.connections.contract_foreign_server' => null,
        ]);
    }

    $writes = array_values(array_filter(
        $events,
        static fn (string $event): bool => preg_match('/\A\s*(insert|update|delete|create|alter|drop|truncate)\b/i', $event) === 1,
    ));

    expect($writes)->toBe([])
        ->and($events)->not->toContain('transaction-beginning')
        ->and(contractBuilderRunDirectories($this->runStorage))->toBe([]);
});

it('rejects unsupported or invalid build plans before creating any run or database rows', function (string $case, string $message) {
    $fixture = contractBuilderFixture();
    $overlay = contractBuilderOverlay();

    match ($case) {
        'roles' => $fixture['aliases']['roles'] = [['alias' => 'ROLE_READER', 'permissions' => ['record.read']]],
        'disabled' => $fixture['aliases']['accounts'][0]['state'] = 'disabled',
        'validity' => $fixture['aliases']['memberships'][0]['valid_from'] = '2026-01-01T00:00:00Z',
        'multiple_primary' => $fixture['aliases']['memberships'][2]['primary'] = true,
        'duplicate_pair' => (function () use (&$fixture): void {
            $fixture['aliases']['memberships'][] = [
                'alias' => 'M_DUP', 'account' => 'U_A', 'unit' => 'UNIT_CHILD', 'primary' => false,
                'valid_from' => null, 'valid_until' => null,
            ];
            $fixture['aliases']['accounts'][0]['memberships'][] = 'M_DUP';
        })(),
        'duplicate_n_code' => $overlay['accounts'][1]['n_code'] = '9900000101',
        'unit_cycle' => $fixture['aliases']['units'][1]['parent'] = 'UNIT_GRANDCHILD',
        'duplicate_lookup_alias' => $overlay['lookups']['estekhdams'][0]['alias'] = 'TAHSIL_TEST',
        'person_alias_collision' => $overlay['lookups']['tahsils'][0]['alias'] = 'P_U_A',
        'duplicate_unit_alias' => $fixture['aliases']['units'][] = ['alias' => 'UNIT_ROOT', 'parent' => null, 'active' => true],
        'duplicate_membership_alias' => $fixture['aliases']['memberships'][] = [
            'alias' => 'M_A', 'account' => 'U_A', 'unit' => 'UNIT_ROOT', 'primary' => false,
            'valid_from' => null, 'valid_until' => null,
        ],
        'missing_lookup_reference' => $overlay['accounts'][0]['tahsil'] = 'MISSING_TAHSIL',
        'unknown_overlay_account' => $overlay['accounts'][] = [
            'account' => 'U_GHOST', 'n_code' => '9900000199', 'f_name' => 'Ghost', 'l_name' => 'Account',
            'tahsil' => 'TAHSIL_TEST', 'estekhdam' => 'ESTEKHDAM_TEST', 'radif' => 'RADIF_TEST',
            'semat' => 'SEMAT_TEST', 'person_unit' => 'UNIT_ROOT',
        ],
        default => throw new InvalidArgumentException("Unknown builder rejection case [{$case}]."),
    };

    expect(fn () => (new IdentityOrganizationFixtureBuilder($this->runs))->prepare($fixture, $overlay))
        ->toThrow(RuntimeException::class, $message);

    expect(contractBuilderRunDirectories($this->runStorage))->toBe([]);
    foreach (['tahsils', 'estekhdams', 'radifs', 'semats', 'units', 'persons', 'users', 'user_units'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
})->with([
    'roles' => ['roles', 'collection [roles] is not supported'],
    'disabled account' => ['disabled', 'only active accounts are allowed'],
    'membership validity' => ['validity', 'field [valid_from] is not supported'],
    'multiple primary memberships' => ['multiple_primary', 'more than one primary membership'],
    'duplicate account-unit membership' => ['duplicate_pair', 'duplicates another membership for the same account and unit'],
    'duplicate synthetic n_code' => ['duplicate_n_code', 'duplicated in the build plan'],
    'unit cycle' => ['unit_cycle', 'hierarchy contains a cycle'],
    'duplicate lookup alias across tables' => ['duplicate_lookup_alias', 'duplicated across the fixture slice'],
    'person alias collides across fixture slice' => ['person_alias_collision', 'Alias [P_U_A] is duplicated across the fixture slice'],
    'duplicate unit alias' => ['duplicate_unit_alias', 'Fixture unit alias [UNIT_ROOT] is duplicated'],
    'duplicate membership alias' => ['duplicate_membership_alias', 'Fixture membership alias [M_A] is duplicated'],
    'missing lookup reference' => ['missing_lookup_reference', 'references an undeclared tahsils alias'],
    'unknown overlay account' => ['unknown_overlay_account', 'reference to unknown fixture account [U_GHOST]'],
]);
