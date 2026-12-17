<?php

use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\Patient;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Support\ImportPreviewStore;
use App\Support\ImportStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Morilog\Jalali\Jalalian;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();
});

// ==================== #2342 F2: duplicate pre-check oracle ====================

function sec2342_disease(): Disease
{
    return Disease::factory()->create([
        'name_fa' => 'فشار خون',
        'slug' => 'sec2342-htn',
        'is_active' => true,
        'sort' => 1,
    ]);
}

function sec2342_patient(string $kodMelli = '0013542419'): Patient
{
    return Patient::factory()->create([
        'kod_melli' => $kodMelli,
        'first_name' => 'علی',
        'last_name' => 'رضایی',
    ]);
}

function sec2342_case(Unit $unit, Patient $patient, Disease $disease, string $date): DiseaseCase
{
    return DiseaseCase::factory()->create([
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
        'unit_id' => $unit->id,
        'subject_unit_id' => $unit->id,
        'diagnosed_at' => $date,
        'recorded_at' => $date,
        'fields' => [],
    ]);
}

function sec2342_jalali(string $gregorian): string
{
    return Jalalian::fromCarbon(Carbon::parse($gregorian))->format('Y/m/d');
}

/**
 * Submit the create form for a raw patient id and return the component.
 */
function sec2342_submitCreate(int $patientId, Disease $disease, string $diagnosedOn)
{
    return Livewire::test('disease.create')
        ->set('patientId', $patientId)
        ->set('diseaseId', $disease->id)
        ->set('diagnosedAt', sec2342_jalali($diagnosedOn))
        ->call('save');
}

test('disease create hides an out-of-scope duplicate: its response matches an unknown patient', function () {
    ['user' => $actor, 'unit' => $actorUnit] = $this->createUserWithUnit(['manage_diseases']);
    $this->actingAs($actor);

    $disease = sec2342_disease();
    $diagnosedOn = Carbon::now()->subMonth()->toDateString();

    $otherUnit = Unit::factory()->create();
    $hidden = sec2342_patient();
    sec2342_case($otherUnit, $hidden, $disease, $diagnosedOn);

    $hiddenProbe = sec2342_submitCreate($hidden->id, $disease, $diagnosedOn);
    $unknownProbe = sec2342_submitCreate(99999999, $disease, $diagnosedOn);

    expect($hiddenProbe->errors()->toArray())->toBe($unknownProbe->errors()->toArray());
    expect($hiddenProbe->errors()->has('diagnosedAt'))->toBeFalse();
    expect($hiddenProbe->errors()->has('patientId'))->toBeTrue();

    // No second case: the hidden case remains the only row.
    expect(DiseaseCase::query()->count())->toBe(1);
});

test('disease create still warns for a duplicate that is visible in scope', function () {
    ['user' => $actor, 'unit' => $actorUnit] = $this->createUserWithUnit(['manage_diseases']);
    $this->actingAs($actor);

    $disease = sec2342_disease();
    $diagnosedOn = Carbon::now()->subMonth()->toDateString();
    $patient = sec2342_patient();
    sec2342_case($actorUnit, $patient, $disease, $diagnosedOn);

    $probe = sec2342_submitCreate($patient->id, $disease, $diagnosedOn);

    $probe->assertHasErrors('diagnosedAt');
    expect($probe->errors()->first('diagnosedAt'))->toContain('قبلاً کیس ثبت شده است');
    expect(DiseaseCase::query()->count())->toBe(1);
});

// ==================== #2342 F4: recorder unit membership re-check ====================

test('disease create refuses a stale session unit instead of recording it', function () {
    ['user' => $actor, 'unit' => $actorUnit] = $this->createUserWithUnit(['manage_diseases']);
    $this->actingAs($actor);

    // The actor holds the unit when the page mounts, then membership is
    // revoked without a session-epoch bump — the session still names it.
    $staleUnit = Unit::factory()->create();
    $actor->units()->attach($staleUnit->id, ['role' => 'staff', 'is_primary' => false]);
    Session::put('current_unit_id', $staleUnit->id);
    app(AccessService::class)->clearCache($actor);

    $disease = sec2342_disease();
    $patient = sec2342_patient();
    $diagnosedOn = Carbon::now()->subMonth()->toDateString();

    $component = Livewire::test('disease.create')
        ->set('patientId', $patient->id)
        ->set('diseaseId', $disease->id)
        ->set('diagnosedAt', sec2342_jalali($diagnosedOn))
        ->set('subjectUnitId', $actorUnit->id);

    $actor->units()->detach($staleUnit->id);
    app(AccessService::class)->clearCache($actor);

    $component->call('save')->assertHasErrors('subjectUnitId');

    expect(DiseaseCase::query()->count())->toBe(0);
    $this->assertDatabaseMissing('disease_cases', ['unit_id' => $staleUnit->id]);
});

test('disease create still records the held session unit on the normal path', function () {
    ['user' => $actor, 'unit' => $actorUnit] = $this->createUserWithUnit(['manage_diseases']);
    $this->actingAs($actor);

    $disease = sec2342_disease();
    $patient = sec2342_patient();
    $diagnosedOn = Carbon::now()->subMonth()->toDateString();

    Livewire::test('disease.create')
        ->set('patientId', $patient->id)
        ->set('diseaseId', $disease->id)
        ->set('diagnosedAt', sec2342_jalali($diagnosedOn))
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', [
        'patient_id' => $patient->id,
        'unit_id' => $actorUnit->id,
        'subject_unit_id' => $actorUnit->id,
    ]);
});

// ==================== #2342 F3: import wizard read-after-revoke ====================

/**
 * @return array{0: string, 1: string}
 */
function sec2342_wizard(string $wizard): array
{
    return match ($wizard) {
        'hardware' => ['hardware.import-hardware.import-hardware', 'manage_hardware'],
        'persons' => ['kargozini.import-persons.import-persons', 'manage_personnel'],
        'units' => ['units.import-units.import-units', 'organization'],
    };
}

function sec2342_wizardUser(string $wizard): User
{
    return match ($wizard) {
        'hardware' => test()->createUserWithUnit(['manage_hardware'])['user'],
        'persons' => test()->createUserWithUnit(['manage_personnel'])['user'],
        'units' => test()->createUserWithUnit(['organization'], 'admin')['user'],
    };
}

function sec2342_revokeWizardPermission(string $wizard, User $user): void
{
    [, $permission] = sec2342_wizard($wizard);
    $user->revokePermissionTo($permission);
}

function sec2342_storeWizardPreview(string $wizard, User $owner, int $rows = 60): string
{
    $token = (string) Str::uuid();
    $preview = [];

    for ($i = 0; $i < $rows; $i++) {
        $marker = 'SECRET-ROW-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT);

        $preview[] = match ($wizard) {
            'hardware' => [
                'pc_name' => $marker,
                'status' => 'create',
                'data' => [
                    'n_code' => '1234567890',
                    'type' => 'pc',
                    'cpu' => 'CPU',
                    'ram' => '8192',
                    'hdd' => 'HDD',
                    'mac' => 'AA:BB:CC:DD:EE:00',
                ],
            ],
            'persons' => [
                'n_code' => $marker,
                'status' => 'create',
                'data' => [
                    'n_code' => $marker,
                    'f_name' => 'نام',
                    'l_name' => 'خانواده',
                    't_id' => 1,
                    'e_id' => 1,
                    's_id' => 1,
                    'r_id' => 1,
                    'u_id' => 1,
                ],
            ],
            'units' => [
                'full_path' => $marker,
                'status' => 'create',
                'data' => [
                    'full_path' => $marker,
                    'unit_type' => 'شبکه بهداشت',
                    'province' => 'استان',
                    'county' => 'شهرستان',
                    'is_active' => 'فعال',
                ],
            ],
        };
    }

    ImportPreviewStore::put($token, [
        'created' => 0,
        'updated' => 0,
        'skipped' => 0,
        'errors' => [],
        'changes' => [],
        'preview' => $preview,
    ], hash('sha256', $token), $owner->id);

    return $token;
}

/**
 * @return array<string, array{0: string, 1: string}>
 */
function sec2342_wizardDataset(): array
{
    return [
        'hardware' => ['hardware.import-hardware.import-hardware', 'hardware'],
        'persons' => ['kargozini.import-persons.import-persons', 'persons'],
        'units' => ['units.import-units.import-units', 'units'],
    ];
}

test('import wizard denies pagination and status after permission revoke', function (string $component, string $wizard) {
    $user = sec2342_wizardUser($wizard);
    $this->actingAs($user);

    $token = sec2342_storeWizardPreview($wizard, $user);
    $statusToken = ImportStatus::token($user->id);
    ImportStatus::publish($user->id, $statusToken, ['created' => 2, 'updated' => 0, 'skipped' => 0, 'errors' => []]);

    $mount = fn () => Livewire::test($component)
        ->set('previewToken', $token)
        ->set('showPreview', true)
        ->set('statusToken', $statusToken);

    $live = $mount()->assertStatus(200);
    $live->assertSee('SECRET-ROW-000')->assertDontSee('SECRET-ROW-050');
    expect($live->instance()->previewStats['total'])->toBe(60);

    // Each forbidden update terminates the client snapshot, so prepare one
    // mounted tab per read surface before the permission is revoked.
    $pager = $mount();
    $poller = $mount();
    $rowSetter = $mount();
    $bulk = $mount();
    $previewer = $mount();
    $confirmer = $mount();

    sec2342_revokeWizardPermission($wizard, $user);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $pager->call('setPage', 2)->assertForbidden()->assertDontSee('SECRET-ROW-050');
    $poller->call('checkImportStatus')->assertForbidden()->assertDontSee('SECRET-ROW-000');
    $rowSetter->call('setRowAction', 2, 'skip')->assertForbidden();
    $bulk->call('applyBulkAction', 'skip')->assertForbidden();
    $previewer->call('importPreview')->assertForbidden();
    $confirmer->call('confirmImport')->assertForbidden();

    // Even a fresh mount is refused and renders no preview rows.
    Livewire::test($component)->assertForbidden()->assertDontSee('SECRET-ROW-000');
})->with(sec2342_wizardDataset());

test('import wizard preview and status stay available to a permission holder', function (string $component, string $wizard) {
    $user = sec2342_wizardUser($wizard);
    $this->actingAs($user);

    $token = sec2342_storeWizardPreview($wizard, $user);
    $statusToken = ImportStatus::token($user->id);
    ImportStatus::publish($user->id, $statusToken, ['created' => 2, 'updated' => 0, 'skipped' => 0, 'errors' => []]);

    $live = Livewire::test($component)
        ->set('previewToken', $token)
        ->set('showPreview', true)
        ->set('statusToken', $statusToken)
        ->assertStatus(200);

    $live->assertSee('SECRET-ROW-000')->assertDontSee('SECRET-ROW-050');
    expect($live->instance()->previewStats['total'])->toBe(60);

    $live->call('setPage', 2)
        ->assertSee('SECRET-ROW-050')
        ->assertDontSee('SECRET-ROW-000');

    $live->call('checkImportStatus')->assertStatus(200);
    expect($live->instance()->importStats['new'])->toBe(2);
})->with(sec2342_wizardDataset());

test('import wizard foreign preview token stays indistinguishable', function (string $component, string $wizard) {
    $owner = sec2342_wizardUser($wizard);
    $this->actingAs($owner);
    $token = sec2342_storeWizardPreview($wizard, $owner);

    $intruder = sec2342_wizardUser($wizard);
    $this->actingAs($intruder);

    $live = Livewire::test($component)
        ->set('previewToken', $token)
        ->set('showPreview', true)
        ->assertStatus(200);

    expect($live->instance()->previewStats['total'])->toBe(0);
    $live->assertDontSee('SECRET-ROW-000');
})->with(sec2342_wizardDataset());
