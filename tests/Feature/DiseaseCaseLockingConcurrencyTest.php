<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\DiseaseFieldDef;
use App\Models\Patient;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * #2329 — real two-connection contention for the disease-case write path and
 * the disease-definition guards.
 *
 * Every fixture is committed (the class opts out of transaction wrapping) so a
 * second database session can see it. Side locks are held on the `pgsql_race`
 * connection; competing writers run in real child PHP processes with their own
 * PostgreSQL backends. Cleanup is explicit in `finally`.
 */
class DiseaseCaseLockingConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    /** @var list<int> */
    private array $createdDiseaseIds = [];

    /** @var list<int> */
    private array $createdPatientIds = [];

    private const UPDATE_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$caseId = (int) $argv[2];
$patientId = (int) $argv[3];
$subjectUnitId = (int) $argv[4];
$accessible = array_map('intval', array_filter(explode(',', (string) $argv[5]), static fn ($v) => $v !== ''));
$prefix = (string) $argv[6];

file_put_contents($prefix.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

try {
    $case = app(App\Services\Disease\DiseaseCaseService::class)->update($caseId, [
        'patient_id' => $patientId,
        'subject_unit_id' => $subjectUnitId,
        'diagnosed_at' => '2026-03-11',
        'fields' => ['sys' => 150],
    ], $accessible);
    echo 'updated|'.$case->disease_id.'|'.$case->recorded_at->format('Y-m-d').'|'.json_encode($case->fields);
} catch (Illuminate\Database\Eloquent\ModelNotFoundException) {
    echo 'not_found';
} catch (Throwable $e) {
    echo 'error|'.get_class($e).'|'.$e->getMessage();
}

touch($prefix.'.done');
PHP;

    private const CREATE_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$patientId = (int) $argv[2];
$diseaseId = (int) $argv[3];
$subjectUnitId = (int) $argv[4];
$recorderUnitId = (int) $argv[5];
$accessible = array_map('intval', array_filter(explode(',', (string) $argv[6]), static fn ($v) => $v !== ''));
$fields = json_decode((string) $argv[7], true, 512, JSON_THROW_ON_ERROR);
$diagnosedAt = (string) $argv[8];
$prefix = (string) $argv[9];
$pauseDiseases = $argv[10] === '1';

file_put_contents($prefix.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

if ($pauseDiseases) {
    $armed = true;
    Illuminate\Support\Facades\DB::listen(function ($query) use (&$armed, $prefix): void {
        if (! $armed) {
            return;
        }

        $sql = strtolower(ltrim($query->sql));

        if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'from "diseases"')) {
            return;
        }

        $armed = false;
        touch($prefix.'.paused');
        $deadline = microtime(true) + 30;

        while (! is_file($prefix.'.proceed') && microtime(true) < $deadline) {
            usleep(20_000);
        }

        if (! is_file($prefix.'.proceed')) {
            fwrite(STDERR, 'proceed timeout');

            exit(4);
        }
    });
}

try {
    $case = app(App\Services\Disease\DiseaseCaseService::class)->create([
        'patient_id' => $patientId,
        'disease_id' => $diseaseId,
        'subject_unit_id' => $subjectUnitId,
        'diagnosed_at' => $diagnosedAt,
        'fields' => $fields,
    ], $recorderUnitId, $accessible);
    echo 'created|'.$case->id;
} catch (Illuminate\Validation\ValidationException $e) {
    echo 'rejected|'.json_encode(array_keys($e->errors()));
} catch (Throwable $e) {
    echo 'error|'.get_class($e).'|'.$e->getMessage();
}

touch($prefix.'.done');
PHP;

    private const MANAGE_FIELD_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$action = (string) $argv[2];
$diseaseId = (int) $argv[3];
$defId = (int) $argv[4];
$optionsText = (string) $argv[5];
$actorId = (int) $argv[6];
$unitId = (int) $argv[7];
$prefix = (string) $argv[8];

file_put_contents($prefix.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$armed = true;
Illuminate\Support\Facades\DB::listen(function ($query) use (&$armed, $prefix): void {
    if (! $armed) {
        return;
    }

    $sql = strtolower(ltrim($query->sql));

    if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'from "disease_cases"')) {
        return;
    }

    $armed = false;
    touch($prefix.'.paused');
    $deadline = microtime(true) + 30;

    while (! is_file($prefix.'.proceed') && microtime(true) < $deadline) {
        usleep(20_000);
    }

    if (! is_file($prefix.'.proceed')) {
        fwrite(STDERR, 'proceed timeout');

        exit(4);
    }
});

session(['current_unit_id' => $unitId]);
$actor = App\Models\User::findOrFail($actorId);
Livewire\Livewire::actingAs($actor);

if ($action === 'save') {
    Livewire\Livewire::test('disease.manage')
        ->call('selectDisease', $diseaseId)
        ->call('editFieldDef', $defId)
        ->set('optionsText', $optionsText)
        ->call('saveFieldDef');
} else {
    Livewire\Livewire::test('disease.manage')->call('deleteFieldDef', $defId);
}

echo 'ok';
touch($prefix.'.done');
PHP;

    private const MANAGE_RENAME_CHILD = <<<'PHP'
$base = $argv[1];
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$diseaseId = (int) $argv[2];
$newSlug = (string) $argv[3];
$actorId = (int) $argv[4];
$unitId = (int) $argv[5];
$prefix = (string) $argv[6];

file_put_contents($prefix.'.pid', (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

session(['current_unit_id' => $unitId]);
$actor = App\Models\User::findOrFail($actorId);
Livewire\Livewire::actingAs($actor);

Livewire\Livewire::test('disease.manage')
    ->call('editDisease', $diseaseId)
    ->set('slug', $newSlug)
    ->call('saveDisease');

echo 'ok';
touch($prefix.'.done');
PHP;

    public function test_concurrent_updates_serialise_on_the_case_row_and_audit_the_locked_state(): void
    {
        $fixture = $this->createFixture();
        $diseaseA = $this->createDisease('race-update-a');
        $diseaseB = $this->createDisease('race-update-b');

        $case = DiseaseCase::factory()->create([
            'patient_id' => $fixture['patient']->id,
            'disease_id' => $diseaseA->id,
            'unit_id' => $fixture['unit']->id,
            'subject_unit_id' => $fixture['unit']->id,
            'diagnosed_at' => '2026-03-11',
            'recorded_at' => '2026-04-01',
            'fields' => ['sys' => 140],
        ]);

        $dir = $this->makeDir('update-race');
        $processes = [];
        $side = $this->sideConnection();

        try {
            // Session A moves the case to disease B, changes its recorded
            // date and leaves a historical orphan key in `fields`, holding the
            // row lock until B's update is parked.
            $side->beginTransaction();
            $side->statement(
                'UPDATE disease_cases SET disease_id = ?, fields = CAST(? AS jsonb), recorded_at = ?, updated_at = now() WHERE id = ?',
                [$diseaseB->id, json_encode(['sys' => 180, 'legacy' => 'from-a']), '2026-04-02', $case->id],
            );

            $prefix = $dir.'/update';
            $child = $this->startChild(self::UPDATE_CHILD, [
                $case->id,
                $fixture['patient']->id,
                $fixture['unit']->id,
                (string) $fixture['unit']->id,
                $prefix,
            ]);
            $processes[] = $child;

            $this->awaitWaitingOn($prefix);

            $side->commit();

            $result = $child->wait();
            $this->assertSame(0, $result->exitCode(), 'Update child failed: '.$result->errorOutput());
            $this->assertStringStartsWith('updated|', trim($result->output()), trim($result->output()));

            $fresh = $case->fresh();
            $this->assertNotNull($fresh);
            $this->assertSame((int) $diseaseB->id, (int) $fresh->disease_id);
            $this->assertSame('2026-04-02', $fresh->recorded_at->format('Y-m-d'));
            $this->assertSame('from-a', $fresh->fields['legacy'] ?? null);
            $this->assertSame(150, $fresh->fields['sys'] ?? null);
            $this->assertCount(2, $fresh->fields);

            $audit = ActivityLog::query()
                ->where('type', 'updated')
                ->where('subject_type', DiseaseCase::class)
                ->where('subject_id', $case->id)
                ->latest('id')
                ->firstOrFail();

            $this->assertSame((int) $diseaseB->id, $audit->old_values['disease_id']);
            $this->assertSame((int) $diseaseB->id, $audit->new_values['disease_id']);
            $this->assertSame('2026-04-02', $audit->old_values['recorded_at']);
            $this->assertSame('2026-04-02', $audit->new_values['recorded_at']);
        } finally {
            if ($side->transactionLevel() > 0) {
                $side->rollBack();
            }
            $this->cleanUp($fixture, $dir, $processes);
        }
    }

    public function test_concurrent_update_against_delete_fails_cleanly_without_a_phantom_audit(): void
    {
        $fixture = $this->createFixture();
        $disease = $this->createDisease('race-delete');

        $case = DiseaseCase::factory()->create([
            'patient_id' => $fixture['patient']->id,
            'disease_id' => $disease->id,
            'unit_id' => $fixture['unit']->id,
            'subject_unit_id' => $fixture['unit']->id,
            'diagnosed_at' => '2026-03-11',
            'recorded_at' => '2026-04-01',
            'fields' => ['sys' => 140],
        ]);

        $dir = $this->makeDir('delete-race');
        $processes = [];
        $side = $this->sideConnection();

        try {
            $side->beginTransaction();
            $side->table('disease_cases')->where('id', $case->id)->delete();

            $prefix = $dir.'/update';
            $child = $this->startChild(self::UPDATE_CHILD, [
                $case->id,
                $fixture['patient']->id,
                $fixture['unit']->id,
                (string) $fixture['unit']->id,
                $prefix,
            ]);
            $processes[] = $child;

            $this->awaitWaitingOn($prefix);

            $side->commit();

            $result = $child->wait();
            $this->assertSame(0, $result->exitCode(), 'Update child failed: '.$result->errorOutput());
            $this->assertSame('not_found', trim($result->output()));

            $this->assertDatabaseMissing('disease_cases', ['id' => $case->id]);
            $this->assertSame(0, ActivityLog::query()
                ->where('type', 'updated')
                ->where('subject_type', DiseaseCase::class)
                ->where('subject_id', $case->id)
                ->count());
        } finally {
            if ($side->transactionLevel() > 0) {
                $side->rollBack();
            }
            $this->cleanUp($fixture, $dir, $processes);
        }
    }

    public function test_visibility_race_for_a_caseless_patient_allows_only_one_side_to_create(): void
    {
        $fixture = $this->createFixture();
        $disease = $this->createDisease('race-visibility');

        $dir = $this->makeDir('visibility-race');
        $processes = [];
        $side = $this->sideConnection();

        try {
            // Unit X (outside the child's scope) creates the first case for the
            // caseless patient and holds the patient row lock until the child is
            // parked trying to create the same patient's first case.
            $side->beginTransaction();
            $side->statement('SELECT id FROM patients WHERE id = ? FOR UPDATE', [$fixture['patient']->id]);
            $side->statement(
                'INSERT INTO disease_cases (patient_id, disease_id, unit_id, subject_unit_id, diagnosed_at, recorded_at, fields, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), now(), now())',
                [
                    $fixture['patient']->id,
                    $disease->id,
                    $fixture['otherUnit']->id,
                    $fixture['otherUnit']->id,
                    '2026-03-11',
                    '2026-03-11',
                    json_encode(['sys' => 140]),
                ],
            );

            $prefix = $dir.'/create';
            $child = $this->startChild(self::CREATE_CHILD, [
                $fixture['patient']->id,
                $disease->id,
                $fixture['unit']->id,
                $fixture['unit']->id,
                (string) $fixture['unit']->id,
                json_encode(['sys' => 145]),
                '2026-03-12',
                $prefix,
                '0',
            ]);
            $processes[] = $child;

            $this->awaitWaitingOn($prefix);

            $side->commit();

            $result = $child->wait();
            $this->assertSame(0, $result->exitCode(), 'Create child failed: '.$result->errorOutput());
            $output = trim($result->output());
            $this->assertStringStartsWith('rejected|', $output, $output);
            $this->assertStringContainsString('patient_id', $output);

            $this->assertSame(1, DiseaseCase::query()->where('patient_id', $fixture['patient']->id)->count());
            $this->assertSame(
                (int) $fixture['otherUnit']->id,
                (int) DiseaseCase::query()->where('patient_id', $fixture['patient']->id)->value('unit_id'),
            );
            $this->assertSame(0, ActivityLog::query()
                ->where('type', 'created')
                ->where('subject_type', DiseaseCase::class)
                ->where('subject_id', DiseaseCase::query()->where('patient_id', $fixture['patient']->id)->value('id'))
                ->count());
        } finally {
            if ($side->transactionLevel() > 0) {
                $side->rollBack();
            }
            $this->cleanUp($fixture, $dir, $processes);
        }
    }

    public function test_removing_a_select_option_serialises_with_a_concurrent_case_create(): void
    {
        $fixture = $this->createFixture();
        $disease = $this->createDisease('race-option', [[
            'field_key' => 'stage',
            'label_fa' => 'مرحله',
            'type' => 'select',
            'options' => ['I', 'II'],
            'required' => true,
            'sort' => 1,
        ]]);
        $def = DiseaseFieldDef::query()->where('disease_id', $disease->id)->where('field_key', 'stage')->firstOrFail();

        $dir = $this->makeDir('option-race');
        $processes = [];

        try {
            $managePrefix = $dir.'/manage';
            $manage = $this->startChild(self::MANAGE_FIELD_CHILD, [
                'save',
                $disease->id,
                $def->id,
                'I',
                $fixture['user']->id,
                $fixture['unit']->id,
                $managePrefix,
            ]);
            $processes[] = $manage;

            $this->awaitFile($managePrefix.'.paused', 'option-removal guard scan');

            $createPrefix = $dir.'/create';
            $create = $this->startChild(self::CREATE_CHILD, [
                $fixture['patient']->id,
                $disease->id,
                $fixture['unit']->id,
                $fixture['unit']->id,
                (string) $fixture['unit']->id,
                json_encode(['stage' => 'II']),
                '2026-03-15',
                $createPrefix,
                '0',
            ]);
            $processes[] = $create;

            $this->awaitDoneOrWaitingOn($createPrefix, $create);

            touch($managePrefix.'.proceed');

            $manageResult = $manage->wait();
            $createResult = $create->wait();

            $this->assertSame(0, $manageResult->exitCode(), 'Manage child failed: '.$manageResult->errorOutput());
            $this->assertSame(0, $createResult->exitCode(), 'Create child failed: '.$createResult->errorOutput());
            $this->assertSame('ok', trim($manageResult->output()));

            $createOutput = trim($createResult->output());
            $this->assertStringStartsWith('rejected|', $createOutput, $createOutput);
            $this->assertStringContainsString('fields.stage', $createOutput);

            $def->refresh();
            $this->assertSame(['I'], $def->options);
            $this->assertSame(0, DiseaseCase::query()->where('patient_id', $fixture['patient']->id)->count());
        } finally {
            $this->cleanUp($fixture, $dir, $processes);
        }
    }

    public function test_deleting_a_field_definition_serialises_with_a_concurrent_case_create(): void
    {
        $fixture = $this->createFixture();
        $disease = $this->createDisease('race-field-delete', [
            [
                'field_key' => 'sys',
                'label_fa' => 'سیستولیک',
                'type' => 'number',
                'required' => true,
                'sort' => 1,
            ],
            [
                'field_key' => 'extra',
                'label_fa' => 'فیلد اضافه',
                'type' => 'text',
                'required' => false,
                'sort' => 2,
            ],
        ]);
        $def = DiseaseFieldDef::query()->where('disease_id', $disease->id)->where('field_key', 'extra')->firstOrFail();

        $dir = $this->makeDir('field-delete-race');
        $processes = [];

        try {
            $managePrefix = $dir.'/manage';
            $manage = $this->startChild(self::MANAGE_FIELD_CHILD, [
                'delete',
                $disease->id,
                $def->id,
                '',
                $fixture['user']->id,
                $fixture['unit']->id,
                $managePrefix,
            ]);
            $processes[] = $manage;

            $this->awaitFile($managePrefix.'.paused', 'field-delete guard scan');

            $createPrefix = $dir.'/create';
            $create = $this->startChild(self::CREATE_CHILD, [
                $fixture['patient']->id,
                $disease->id,
                $fixture['unit']->id,
                $fixture['unit']->id,
                (string) $fixture['unit']->id,
                json_encode(['sys' => 140, 'extra' => 'x']),
                '2026-03-15',
                $createPrefix,
                '0',
            ]);
            $processes[] = $create;

            $this->awaitDoneOrWaitingOn($createPrefix, $create);

            touch($managePrefix.'.proceed');

            $manageResult = $manage->wait();
            $createResult = $create->wait();

            $this->assertSame(0, $manageResult->exitCode(), 'Manage child failed: '.$manageResult->errorOutput());
            $this->assertSame(0, $createResult->exitCode(), 'Create child failed: '.$createResult->errorOutput());
            $this->assertSame('ok', trim($manageResult->output()));

            $createOutput = trim($createResult->output());
            $this->assertStringStartsWith('rejected|', $createOutput, $createOutput);
            $this->assertStringContainsString('fields.extra', $createOutput);

            $this->assertDatabaseMissing('disease_field_defs', ['id' => $def->id]);
            $this->assertSame(0, DiseaseCase::query()->where('patient_id', $fixture['patient']->id)->count());
            $this->assertSame(0, ActivityLog::query()->where('type', 'created')->count());
        } finally {
            $this->cleanUp($fixture, $dir, $processes);
        }
    }

    public function test_slug_rename_waits_for_a_concurrent_first_case_and_keeps_the_consumed_slug(): void
    {
        $fixture = $this->createFixture();
        $disease = $this->createDisease('race-slug-old');

        $dir = $this->makeDir('slug-race');
        $processes = [];

        try {
            // The create locks the disease row, reads its defs and pauses
            // before inserting the case. The rename must then block until the
            // first case commits, and keep the original slug because the slug
            // is now a consumed machine key.
            $createPrefix = $dir.'/create';
            $create = $this->startChild(self::CREATE_CHILD, [
                $fixture['patient']->id,
                $disease->id,
                $fixture['unit']->id,
                $fixture['unit']->id,
                (string) $fixture['unit']->id,
                json_encode(['sys' => 140]),
                '2026-03-15',
                $createPrefix,
                '1',
            ]);
            $processes[] = $create;

            $this->awaitFile($createPrefix.'.paused', 'case-create disease-row pause');

            $renamePrefix = $dir.'/rename';
            $rename = $this->startChild(self::MANAGE_RENAME_CHILD, [
                $disease->id,
                'race-slug-new',
                $fixture['user']->id,
                $fixture['unit']->id,
                $renamePrefix,
            ]);
            $processes[] = $rename;

            $this->awaitDoneOrWaitingOn($renamePrefix, $rename);

            touch($createPrefix.'.proceed');

            $createResult = $create->wait();
            $renameResult = $rename->wait();

            $this->assertSame(0, $createResult->exitCode(), 'Create child failed: '.$createResult->errorOutput());
            $this->assertSame(0, $renameResult->exitCode(), 'Rename child failed: '.$renameResult->errorOutput());
            $this->assertStringStartsWith('created|', trim($createResult->output()), trim($createResult->output()));
            $this->assertSame('ok', trim($renameResult->output()));

            $this->assertSame('race-slug-old', $disease->fresh()->slug);
            $this->assertSame(1, DiseaseCase::query()->where('disease_id', $disease->id)->count());
        } finally {
            $this->cleanUp($fixture, $dir, $processes);
        }
    }

    /**
     * @return array{unit: Unit, otherUnit: Unit, user: User, person: Person, patient: Patient, permissionCreated: bool, emptyLookupTables: list<string>}
     */
    private function createFixture(): array
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $permission = Permission::firstOrCreate(['name' => 'manage_diseases', 'guard_name' => 'web']);
        $permissionCreated = $permission->wasRecentlyCreated;
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::factory()->create();
        $otherUnit = Unit::factory()->create();
        $person = Person::factory()->create(['u_id' => $unit->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo('manage_diseases');
        $user->units()->attach($unit->id, ['role' => 'staff', 'is_primary' => true]);
        $patient = Patient::factory()->create();

        $this->createdDiseaseIds = [];
        $this->createdPatientIds = [(int) $patient->id];

        return [
            'unit' => $unit,
            'otherUnit' => $otherUnit,
            'user' => $user,
            'person' => $person,
            'patient' => $patient,
            'permissionCreated' => $permissionCreated,
            'emptyLookupTables' => $emptyLookupTables,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $defs
     */
    private function createDisease(string $slug, array $defs = []): Disease
    {
        if ($defs === []) {
            $defs = [[
                'field_key' => 'sys',
                'label_fa' => 'سیستولیک',
                'type' => 'number',
                'required' => true,
                'sort' => 1,
            ]];
        }

        $disease = Disease::factory()->create([
            'name_fa' => 'بیماری تست',
            'slug' => $slug,
            'is_active' => true,
            'sort' => 1,
        ]);
        $this->createdDiseaseIds[] = (int) $disease->id;

        foreach ($defs as $def) {
            DiseaseFieldDef::query()->create(array_merge([
                'disease_id' => $disease->id,
                'is_active' => true,
            ], $def));
        }

        return $disease;
    }

    private function sideConnection(): Connection
    {
        config(['database.connections.pgsql_race' => config('database.connections.pgsql')]);
        DB::purge('pgsql_race');

        return DB::connection('pgsql_race');
    }

    /**
     * @param  list<string>  $args
     */
    private function startChild(string $script, array $args): InvokedProcess
    {
        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', $script, base_path(), ...$args]);
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $connection = config('database.connections.pgsql');

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ];
    }

    private function makeDir(string $label): string
    {
        $dir = storage_path('framework/testing/disease-lock-'.$label.'-'.Str::random(12));
        mkdir($dir, 0777, true);

        return $dir;
    }

    private function awaitFile(string $path, string $label): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                $this->fail("Timed out waiting for {$label} ({$path}).");
            }

            usleep(20_000);
        }
    }

    /**
     * Wait until the child has either finished or parked on a PostgreSQL lock.
     */
    private function awaitDoneOrWaitingOn(string $prefix, ?InvokedProcess $process = null): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            if (is_file($prefix.'.done')) {
                return;
            }

            if ($process !== null && ! $process->running()) {
                $this->fail('Child exited before finishing or blocking: out='.$process->output().' err='.$process->errorOutput());
            }

            if ($this->isWaitingOnLock($prefix)) {
                return;
            }

            usleep(20_000);
        }

        $this->fail("Child {$prefix} neither finished nor blocked on a database lock.");
    }

    private function awaitWaitingOn(string $prefix): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            if ($this->isWaitingOnLock($prefix)) {
                return;
            }

            usleep(20_000);
        }

        $this->fail("Child {$prefix} never blocked on a database lock.");
    }

    private function isWaitingOnLock(string $prefix): bool
    {
        $pidFile = $prefix.'.pid';

        if (! is_file($pidFile)) {
            return false;
        }

        $pid = (int) file_get_contents($pidFile);

        if ($pid <= 0) {
            return false;
        }

        $waiting = (int) DB::selectOne(
            'select count(*) as c from pg_locks where pid = ? and granted = false',
            [$pid],
        )->c;

        return $waiting > 0;
    }

    /**
     * @param  array{unit: Unit, otherUnit: Unit, user: User, person: Person, patient: Patient, permissionCreated: bool, emptyLookupTables: list<string>}  $fixture
     * @param  list<InvokedProcess>  $processes
     */
    private function cleanUp(array $fixture, string $dir, array $processes): void
    {
        foreach ($processes as $process) {
            if ($process->running()) {
                $process->stop(1);
            }
        }

        if (DB::transactionLevel() > 0) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $diseaseIds = $this->createdDiseaseIds;
        $patientIds = $this->createdPatientIds;

        $caseIds = DB::table('disease_cases')
            ->where(function ($query) use ($diseaseIds, $patientIds): void {
                if ($diseaseIds !== []) {
                    $query->whereIn('disease_id', $diseaseIds);
                }

                if ($patientIds !== []) {
                    $query->orWhereIn('patient_id', $patientIds);
                }
            })
            ->pluck('id')
            ->all();

        if ($caseIds !== []) {
            DB::table('activity_logs')
                ->where('subject_type', DiseaseCase::class)
                ->whereIn('subject_id', $caseIds)
                ->delete();
            DB::table('disease_cases')->whereIn('id', $caseIds)->delete();
        }

        if ($diseaseIds !== []) {
            DB::table('disease_field_defs')->whereIn('disease_id', $diseaseIds)->delete();
            DB::table('diseases')->whereIn('id', $diseaseIds)->delete();
        }

        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->where('model_id', $fixture['user']->id)
            ->delete();
        DB::table('user_units')->where('user_id', $fixture['user']->id)->delete();
        $fixture['user']->forceDelete();

        Person::query()->whereKey($fixture['person']->id)->delete();

        if ($patientIds !== []) {
            Patient::query()->whereIn('id', $patientIds)->delete();
        }

        Unit::query()->whereIn('id', [$fixture['unit']->id, $fixture['otherUnit']->id])->delete();

        if ($fixture['permissionCreated']) {
            $permissionIds = Permission::query()->where('name', 'manage_diseases')->pluck('id')->all();

            if ($permissionIds !== []) {
                DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
                DB::table('model_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
                Permission::query()->whereIn('id', $permissionIds)->delete();
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        foreach ($fixture['emptyLookupTables'] as $table) {
            DB::table($table)->delete();
        }

        DB::purge('pgsql_race');

        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
