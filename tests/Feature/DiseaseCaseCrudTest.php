<?php

use App\Models\ActivityLog;
use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\DiseaseFieldDef;
use App\Models\Patient;
use App\Models\Unit;
use App\Services\AccessService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Session;
use Livewire\Exceptions\PublicPropertyNotFoundException;
use Livewire\Livewire;
use Morilog\Jalali\Jalalian;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    ['user' => $this->actor, 'unit' => $this->actorUnit] = $this->createUserWithUnit(['manage_diseases']);
    $this->actingAs($this->actor);
});

/**
 * A disease with no field defs — the simplest valid case form.
 */
function dc_disease(string $slug = 'htn-crud', array $attrs = []): Disease
{
    return Disease::factory()->create($attrs + [
        'name_fa' => 'فشار خون',
        'slug' => $slug,
        'is_active' => true,
        'sort' => 1,
    ]);
}

/**
 * The §3.4 matrix fixture: two required numbers (mmHg), one select, one text,
 * one optional date.
 */
function dc_required_defs(Disease $disease): void
{
    $defs = [
        ['field_key' => 'sys', 'label_fa' => 'سیستولیک', 'type' => 'number', 'unit' => 'mmHg', 'options' => null, 'required' => true, 'sort' => 1],
        ['field_key' => 'dia', 'label_fa' => 'دیاستولیک', 'type' => 'number', 'unit' => 'mmHg', 'options' => null, 'required' => true, 'sort' => 2],
        ['field_key' => 'stage', 'label_fa' => 'مرحله', 'type' => 'select', 'unit' => null, 'options' => ['I', 'II'], 'required' => false, 'sort' => 3],
        ['field_key' => 'note', 'label_fa' => 'یادداشت', 'type' => 'text', 'unit' => null, 'options' => null, 'required' => false, 'sort' => 4],
        ['field_key' => 'onset', 'label_fa' => 'تاریخ شروع', 'type' => 'date', 'unit' => null, 'options' => null, 'required' => false, 'sort' => 5],
    ];

    foreach ($defs as $def) {
        DiseaseFieldDef::query()->create($def + [
            'disease_id' => $disease->id,
            'is_active' => true,
        ]);
    }
}

function dc_patient(array $attrs = []): Patient
{
    return Patient::factory()->create($attrs + [
        'kod_melli' => '0499370899',
        'first_name' => 'علی',
        'last_name' => 'رضایی',
    ]);
}

/**
 * A stored case. Defaults to the actor's unit on both sides so the row is in
 * scope unless a test says otherwise.
 */
function dc_case(Unit $recorderUnit, array $attrs = []): DiseaseCase
{
    return DiseaseCase::factory()->create($attrs + [
        'unit_id' => $recorderUnit->id,
        'subject_unit_id' => $recorderUnit->id,
        'diagnosed_at' => '2026-10-01',
        'recorded_at' => '2026-10-01',
    ]);
}

/** Gregorian `Y-m-d` → the Jalali `Y/m/d` the UI binds to. */
function dc_jalali(string $gregorian): string
{
    return Jalalian::fromCarbon(Carbon::parse($gregorian))->format('Y/m/d');
}

/**
 * The ids `disease.index` lists while the session is parked on `$unit`.
 *
 * @return array<int>
 */
function dc_listed(?Unit $unit): array
{
    if ($unit instanceof Unit) {
        Session::put('current_unit_id', $unit->id);
    } else {
        Session::forget('current_unit_id');
    }

    // The service memoises per request and the hierarchy version gates the
    // cache key; bump both so the switch is visible immediately.
    app(AccessService::class)->clearCache(auth()->user());

    return Livewire::test('disease.index')
        ->instance()
        ->cases()
        ->pluck('id')
        ->map(static fn (mixed $id): int => (int) $id)
        ->all();
}

/**
 * Open the create form with a patient selected and the disease picked. The
 * demo case is always diagnosed on 1404/07/05 Jalali.
 */
function dc_form(Patient $patient, Disease $disease, array $fields = [])
{
    return Livewire::test('disease.create')
        ->set('kodMelli', $patient->kod_melli)
        // The lookup is registry-scoped (#1919 / ADR 0003) and these fixtures
        // carry no case, so the code lookup now finds them too; the explicit
        // selection is kept for clarity — these tests are about `save()`.
        ->set('patientId', $patient->id)
        ->set('diseaseId', $disease->id)
        ->set('diagnosedAt', '1404/07/05')
        ->set('fields', $fields);
}

// ── create: §8.2 steps 1–6 ────────────────────────────────────────────────

test('the recorder unit comes from the session even when a public unitId is tampered with', function () {
    $disease = dc_disease();
    $patient = dc_patient();
    $otherUnit = Unit::factory()->create();

    dc_form($patient, $disease)
        ->set('unitId', $otherUnit->id)
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', [
        'patient_id' => $patient->id,
        'unit_id' => $this->actorUnit->id,
        'subject_unit_id' => $this->actorUnit->id,
    ]);
});

test('the subject unit defaults to the session unit', function () {
    $disease = dc_disease();
    $patient = dc_patient();

    dc_form($patient, $disease)
        ->assertSet('subjectUnitId', $this->actorUnit->id)
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', [
        'patient_id' => $patient->id,
        'subject_unit_id' => $this->actorUnit->id,
    ]);
});

test('an accessible descendant unit is accepted as the subject unit', function () {
    $disease = dc_disease();
    $patient = dc_patient();
    $descendant = Unit::factory()->create(['parent_id' => $this->actorUnit->id]);

    dc_form($patient, $disease)
        ->set('subjectUnitId', $descendant->id)
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', [
        'patient_id' => $patient->id,
        'subject_unit_id' => $descendant->id,
    ]);
});

test('a subject unit outside the actor scope is rejected without inserting', function () {
    $disease = dc_disease();
    $patient = dc_patient();
    $outside = Unit::factory()->create();

    dc_form($patient, $disease)
        ->set('subjectUnitId', $outside->id)
        ->call('save')
        ->assertHasErrors('subjectUnitId');

    $this->assertDatabaseCount('disease_cases', 0);
});

test('a missing current_unit_id fails closed without inserting', function () {
    $disease = dc_disease();
    $patient = dc_patient();
    $this->actor->units()->detach();
    Session::forget('current_unit_id');

    Livewire::test('disease.create')
        ->set('kodMelli', $patient->kod_melli)
        ->set('diseaseId', $disease->id)
        ->set('diagnosedAt', '1404/07/05')
        ->call('save')
        ->assertHasErrors('subjectUnitId');

    $this->assertDatabaseCount('disease_cases', 0);
});

test('a missing diagnosed date fails validation without inserting', function () {
    $disease = dc_disease();
    $patient = dc_patient();

    dc_form($patient, $disease)
        ->set('diagnosedAt', '')
        ->call('save')
        ->assertHasErrors('diagnosedAt');

    $this->assertDatabaseCount('disease_cases', 0);
});

test('recorded date defaults to today and can be edited', function () {
    $disease = dc_disease();
    $patient = dc_patient();

    $component = dc_form($patient, $disease)
        ->assertSet('recordedAt', Jalalian::fromCarbon(now())->format('Y/m/d'));

    $component->set('recordedAt', '1404/07/10')->call('save')->assertHasNoErrors();

    $expected = Jalalian::fromFormat('Y/m/d', '1404/07/10')->toCarbon()->toDateString();

    $this->assertDatabaseHas('disease_cases', [
        'patient_id' => $patient->id,
        'diagnosed_at' => Jalalian::fromFormat('Y/m/d', '1404/07/05')->toCarbon()->toDateString(),
        'recorded_at' => $expected,
    ]);
});

test('only active diseases are offered and switching disease drops the old field keys', function () {
    $active = dc_disease('htn-active', ['name_fa' => 'فشار خون فعال']);
    dc_required_defs($active);

    $inactive = dc_disease('htn-inactive', ['name_fa' => 'بیماری غیرفعال', 'is_active' => false]);

    $other = dc_disease('anemia-active', ['name_fa' => 'کم خونی']);
    DiseaseFieldDef::query()->create([
        'disease_id' => $other->id,
        'field_key' => 'hgb',
        'label_fa' => 'هموگلوبین',
        'type' => 'number',
        'required' => true,
        'sort' => 1,
        'is_active' => true,
    ]);

    $component = Livewire::test('disease.create');

    $values = array_column($component->instance()->diseaseOptions(), 'value');

    expect($values)->toContain($active->id)
        ->and($values)->not->toContain($inactive->id);

    $component
        ->set('diseaseId', $active->id)
        ->assertSet('fields', ['sys' => '', 'dia' => '', 'stage' => '', 'note' => '', 'onset' => ''])
        ->set('diseaseId', $other->id)
        ->assertSet('fields', ['hgb' => '']);
});

test('number fields carry their unit and select options render with labels', function () {
    $disease = dc_disease();
    dc_required_defs($disease);
    $patient = dc_patient();

    dc_form($patient, $disease)
        ->assertSee('سیستولیک (mmHg)')
        ->assertSee('دیاستولیک (mmHg)')
        ->assertSeeHtml('>II</option>');
});

test('the dynamic field matrix rejects bad input without inserting and never 500s', function (array $fields, string $errorKey) {
    $disease = dc_disease();
    dc_required_defs($disease);
    $patient = dc_patient();

    dc_form($patient, $disease, $fields)
        ->call('save')
        ->assertHasErrors($errorKey);

    $this->assertDatabaseCount('disease_cases', 0);
})->with([
    'required field missing' => [['dia' => 90], 'fields.sys'],
    'number is not numeric' => [['sys' => 'abc', 'dia' => 90], 'fields.sys'],
    'select outside options' => [['sys' => 120, 'dia' => 80, 'stage' => 'nope'], 'fields.stage'],
    'unknown key' => [['sys' => 120, 'dia' => 80, 'mystery' => 'x'], 'fields.mystery'],
    'invalid date' => [['sys' => 120, 'dia' => 80, 'onset' => 'not-a-date'], 'fields.onset'],
    'impossible month 13' => [['sys' => 120, 'dia' => 80, 'onset' => '1404/13/01'], 'fields.onset'],
    'impossible day 32' => [['sys' => 120, 'dia' => 80, 'onset' => '1404/02/32'], 'fields.onset'],
    'esfand 30 of a non-leap year' => [['sys' => 120, 'dia' => 80, 'onset' => '1404/12/30'], 'fields.onset'],
]);

test('a valid Jalali date in a dynamic date field is stored as Gregorian', function () {
    $disease = dc_disease('create-date-valid');
    dc_required_defs($disease);
    $patient = dc_patient();

    dc_form($patient, $disease, ['sys' => 120, 'dia' => 80, 'onset' => '1404/02/15'])
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', [
        'patient_id' => $patient->id,
        'fields->onset' => '2025-05-05',
    ]);
});

test('a duplicate patient-disease-day key becomes a friendly error, not a 500', function () {
    $disease = dc_disease();
    $patient = dc_patient();

    dc_form($patient, $disease)->call('save')->assertHasNoErrors();

    dc_form($patient, $disease)
        ->call('save')
        ->assertHasErrors('diagnosedAt');

    $this->assertDatabaseCount('disease_cases', 1);
});

test('creating a case writes an activity log with the recorder and subject unit', function () {
    $disease = dc_disease();
    $patient = dc_patient();

    dc_form($patient, $disease)->call('save')->assertHasNoErrors();

    $case = DiseaseCase::query()->firstOrFail();

    $log = ActivityLog::query()
        ->where('type', 'created')
        ->where('subject_type', DiseaseCase::class)
        ->where('subject_id', $case->id)
        ->firstOrFail();

    expect($log->user_id)->toBe($this->actor->id)
        ->and($log->new_values['unit_id'])->toBe($this->actorUnit->id)
        ->and($log->new_values['subject_unit_id'])->toBe($this->actorUnit->id);
});

test('an unknown national code opens inline create and the new patient is used for the case', function () {
    $disease = dc_disease();
    dc_required_defs($disease);

    $component = Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('inlinePatient', true);

    $component->set('newPatient', [
        'kod_melli' => '0013542419',
        'first_name' => 'زهرا',
        'last_name' => 'آقایی',
        'birth_date_jalali' => '1370/01/01',
        'gender' => 'female',
    ])->call('createPatient')->assertHasNoErrors();

    $patient = Patient::query()->where('kod_melli', '0013542419')->firstOrFail();

    $component
        ->assertSet('patientId', $patient->id)
        ->assertSet('inlinePatient', false)
        ->set('diseaseId', $disease->id)
        ->set('diagnosedAt', '1404/07/05')
        ->set('fields', ['sys' => 120, 'dia' => 80])
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', ['patient_id' => $patient->id]);

    $this->assertDatabaseHas('activity_logs', [
        'type' => 'created',
        'subject_type' => Patient::class,
        'subject_id' => $patient->id,
        'user_id' => $this->actor->id,
    ]);
});

test('an invalid national code is rejected before a patient row exists', function () {
    $component = Livewire::test('disease.create')
        ->set('kodMelli', '1111111111')
        ->assertSet('inlinePatient', true);

    $component->set('newPatient', [
        'kod_melli' => '1111111111',
        'first_name' => 'بدون',
        'last_name' => 'کد',
        'birth_date_jalali' => '',
        'gender' => 'male',
    ])->call('createPatient')->assertHasErrors('newPatient.kod_melli');

    $this->assertDatabaseCount('patients', 0);
});

test('a duplicate national code never names the existing patient and creates no second row', function () {
    $existing = dc_patient(['kod_melli' => '0499370899']);

    $component = Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('inlinePatient', true);

    $component->set('newPatient', [
        'kod_melli' => '0499370899',
        'first_name' => 'دیگر',
        'last_name' => 'نفر',
        'birth_date_jalali' => '',
        'gender' => 'male',
    ])
        ->call('createPatient')
        ->assertHasErrors('newPatient.kod_melli')
        // #1919: the write must still fail on the global unique key, but the
        // message may not leak the holder's identity.
        ->assertDontSee($existing->fullName())
        ->assertSee('این کد ملی قبلاً ثبت شده است.');

    $this->assertDatabaseCount('patients', 1);
});

test('the inline form maps a service duplicate to newPatient.kod_melli', function () {
    $injected = false;
    Patient::creating(function () use (&$injected): void {
        $injected = true;

        // Deterministic race (#1300): the duplicate row appears inside the
        // service insert's own transaction; query builder so no event re-fires.
        DB::table('patients')->insert([
            'kod_melli' => '0499370899',
            'first_name' => 'تزریقی',
            'last_name' => 'پیش‌آمده',
            'gender' => 'male',
        ]);
    });

    try {
        $component = Livewire::test('disease.create')
            ->set('kodMelli', '0499370899')
            ->assertSet('inlinePatient', true);

        $component->set('newPatient', [
            'kod_melli' => '0499370899',
            'first_name' => 'دیگر',
            'last_name' => 'نفر',
            'birth_date_jalali' => '',
            'gender' => 'male',
        ])
            ->call('createPatient')
            ->assertHasErrors('newPatient.kod_melli')
            // The injected row rolled back with the insert: fallback message.
            ->assertSee('این کد ملی قبلاً ثبت شده است.');
    } finally {
        Patient::flushEventListeners();
    }

    $this->assertTrue($injected, 'The injected duplicate never fired.');
    $this->assertDatabaseCount('patients', 0);
});

test('the inline patient block no longer offers a county field', function () {
    Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('inlinePatient', true)
        ->assertDontSee('شهرستان');
});

test('a patient created from the case form without a county is stored with null', function () {
    $component = Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('inlinePatient', true);

    $component->set('newPatient', [
        'kod_melli' => '0013542419',
        'first_name' => 'زهرا',
        'last_name' => 'آقایی',
        'birth_date_jalali' => '1370/01/01',
        'gender' => 'female',
    ])->call('createPatient')->assertHasNoErrors();

    $patient = Patient::query()->where('kod_melli', '0013542419')->firstOrFail();

    expect($patient->city)->toBeNull()
        ->and($component->get('patientId'))->toBe($patient->id);
});

test('persian digits in the national code find the latin patient', function () {
    $patient = dc_patient(['kod_melli' => '0013542419']);
    // #1919: the lookup is scoped, so the patient needs a visible case.
    dc_case($this->actorUnit, ['patient_id' => $patient->id]);

    Livewire::test('disease.create')
        ->set('kodMelli', '۰۰۱۳۵۴۲۴۱۹')
        ->assertSet('patientId', $patient->id);
});

// ── #1919: the national code is not an identity oracle ────────────────────

test('a patient whose only case is outside the actor scope is not previewed', function () {
    $otherUnit = Unit::factory()->create();
    $hidden = dc_patient(['kod_melli' => '0013542419']);
    dc_case($otherUnit, ['patient_id' => $hidden->id]);

    Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('patientId', null)
        ->assertSet('patientPreview', null)
        ->assertSet('inlinePatient', true)
        ->assertDontSee($hidden->fullName());
});

test('a caseless patient is previewed so the first case can be created', function () {
    $patient = dc_patient([
        'kod_melli' => '0013542419',
        'first_name' => 'زهرا',
        'last_name' => 'آقایی',
    ]);

    // No case at all: the registry scope still surfaces them (ADR 0003), which
    // is the only route to attaching a patient's first case.
    Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('patientId', $patient->id)
        ->assertSet('inlinePatient', false)
        ->assertSet('patientPreview', [
            'id' => $patient->id,
            'kod_melli' => '0013542419',
            'first_name' => 'زهرا',
            'last_name' => 'آقایی',
        ])
        ->assertSee($patient->fullName());
});

test('a patient with a case in the actor scope is previewed by national code', function () {
    $patient = dc_patient([
        'kod_melli' => '0013542419',
        'first_name' => 'زهرا',
        'last_name' => 'آقایی',
    ]);
    dc_case($this->actorUnit, ['patient_id' => $patient->id]);

    Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('patientId', $patient->id)
        ->assertSet('inlinePatient', false)
        ->assertSee($patient->fullName())
        ->assertSee('0013542419');
});

test('an empty scope previews no patient even when a case exists in the former unit', function () {
    $patient = dc_patient(['kod_melli' => '0013542419']);
    dc_case($this->actorUnit, ['patient_id' => $patient->id]);

    $this->actor->units()->detach();
    Session::forget('current_unit_id');
    app(AccessService::class)->clearCache($this->actor);

    Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('patientId', null)
        ->assertSet('patientPreview', null)
        ->assertSet('inlinePatient', true);
});

test('an invisible patient and an unknown code leave exactly the same state', function () {
    $otherUnit = Unit::factory()->create();
    $hidden = dc_patient(['kod_melli' => '0013542419']);
    dc_case($otherUnit, ['patient_id' => $hidden->id]);

    $invisible = Livewire::test('disease.create')->set('kodMelli', '0013542419');
    $unknown = Livewire::test('disease.create')->set('kodMelli', '0056789012');

    foreach (['patientId', 'patientPreview', 'inlinePatient'] as $property) {
        expect($invisible->get($property))->toBe($unknown->get($property));
    }
});

test('inline create with a hidden patient national code never names that patient', function () {
    $otherUnit = Unit::factory()->create();
    $hidden = dc_patient([
        'kod_melli' => '0499370899',
        'first_name' => 'پنهان',
        'last_name' => 'کاربر',
    ]);
    dc_case($otherUnit, ['patient_id' => $hidden->id]);

    Livewire::test('disease.create')
        ->set('kodMelli', '0013542419')
        ->assertSet('inlinePatient', true)
        ->set('newPatient', [
            'kod_melli' => '0499370899',
            'first_name' => 'دیگر',
            'last_name' => 'نفر',
            'birth_date_jalali' => '',
            'gender' => 'male',
        ])
        ->call('createPatient')
        ->assertHasErrors('newPatient.kod_melli')
        ->assertDontSee($hidden->fullName())
        ->assertSee('این کد ملی قبلاً ثبت شده است.');

    $this->assertDatabaseCount('patients', 1);
});

test('phase two smoke: a disease and field created from the manage UI are usable on the case form', function () {
    Livewire::test('disease.manage')
        ->call('startCreateDisease')
        ->set('nameFa', 'بیماری دودی')
        ->set('slug', 'smoke-disease')
        ->call('saveDisease')
        ->assertHasNoErrors();

    $disease = Disease::query()->where('slug', 'smoke-disease')->firstOrFail();

    Livewire::test('disease.manage')
        ->call('selectDisease', $disease->id)
        ->call('startCreateFieldDef')
        ->set('fieldKey', 'sys')
        ->set('labelFa', 'سیستولیک')
        ->set('type', 'number')
        ->set('unit', 'mmHg')
        ->set('isRequired', true)
        ->set('fieldSort', 1)
        ->call('saveFieldDef')
        ->assertHasNoErrors();

    $patient = dc_patient();

    dc_form($patient, $disease, ['sys' => 130])
        ->call('save')
        ->assertHasNoErrors();

    $case = DiseaseCase::query()->where('patient_id', $patient->id)->firstOrFail();

    expect($case->fields['sys'])->toBe(130);
});

// ── index: visibility, filters, pagination ────────────────────────────────

test('a case is visible to its recorder unit and its subject unit, but not to an unrelated sibling', function () {
    $disease = dc_disease('vis-disease');
    $patient = dc_patient();
    $subjectUnit = Unit::factory()->create(['name' => 'خانه بهداشت X']);
    $siblingUnit = Unit::factory()->create(['name' => 'خانه بهداشت Y']);

    $case = dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
        'subject_unit_id' => $subjectUnit->id,
    ]);

    // The switcher can only park the session on a unit the user belongs to,
    // so grant each inspected unit as a membership before switching.
    $this->actor->units()->syncWithoutDetaching([
        $subjectUnit->id => ['role' => 'staff', 'is_primary' => false],
        $siblingUnit->id => ['role' => 'staff', 'is_primary' => false],
    ]);

    expect(dc_listed($this->actorUnit))->toBe([$case->id])
        ->and(dc_listed($subjectUnit))->toBe([$case->id])
        ->and(dc_listed($siblingUnit))->toBe([]);
});

test('the index filters by disease and by an accessible subject unit', function () {
    $htn = dc_disease('filter-htn', ['name_fa' => 'پرفشاری خون']);
    $dm = dc_disease('filter-dm', ['name_fa' => 'دیابت']);

    $otherUnit = Unit::factory()->create(['parent_id' => $this->actorUnit->id]);
    $htnCase = dc_case($this->actorUnit, [
        'disease_id' => $htn->id,
        'subject_unit_id' => $this->actorUnit->id,
        'diagnosed_at' => '2026-09-10',
    ]);
    $dmCase = dc_case($this->actorUnit, [
        'disease_id' => $dm->id,
        'subject_unit_id' => $otherUnit->id,
        'diagnosed_at' => '2026-09-11',
    ]);

    expect(Livewire::test('disease.index')->instance()->cases()->pluck('id')->all())
        ->toBe([$dmCase->id, $htnCase->id]);

    expect(Livewire::test('disease.index')
        ->set('diseaseFilter', $htn->id)
        ->instance()->cases()->pluck('id')->all())
        ->toBe([$htnCase->id]);

    expect(Livewire::test('disease.index')
        ->set('subjectUnitFilter', $otherUnit->id)
        ->instance()->cases()->pluck('id')->all())
        ->toBe([$dmCase->id]);

    // A client-supplied unit id outside the scope is ignored, not trusted.
    $outside = Unit::factory()->create();
    expect(Livewire::test('disease.index')
        ->set('subjectUnitFilter', $outside->id)
        ->instance()->cases()->pluck('id')->all())
        ->toBe([$dmCase->id, $htnCase->id]);
});

test('the index filters diagnosed_at by an inclusive jalali date range', function () {
    $disease = dc_disease('range-disease');

    $before = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'diagnosed_at' => '2026-09-01',
    ]);
    $inside = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'diagnosed_at' => '2026-10-01',
    ]);
    $after = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'diagnosed_at' => '2026-10-05',
    ]);

    $component = Livewire::test('disease.index')
        ->set('dateFrom', dc_jalali('2026-09-15'))
        ->set('dateTo', dc_jalali('2026-10-01'));

    expect($component->instance()->cases()->pluck('id')->all())->toBe([$inside->id]);

    // An empty range means "everything" (decision ح), never "today".
    expect(Livewire::test('disease.index')->instance()->cases()->total())->toBe(3);
    expect($before->id)->not->toBe($after->id);
});

test('the index searches patients by name and by national code, folding zwnj, alef variants and persian digits', function () {
    $disease = dc_disease('search-disease');

    $zahra = dc_patient([
        'kod_melli' => '0499370899',
        'first_name' => 'زهرا',
        'last_name' => 'آقایی',
    ]);
    $maryam = dc_patient([
        'kod_melli' => '0013542419',
        'first_name' => 'مریم',
        'last_name' => 'رضایی',
    ]);

    $zahraCase = dc_case($this->actorUnit, ['disease_id' => $disease->id, 'patient_id' => $zahra->id]);
    $maryamCase = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'patient_id' => $maryam->id,
        'diagnosed_at' => '2026-10-02',
    ]);

    // ZWNJ between the terms + Arabic yeh + an alef variant in the column.
    expect(Livewire::test('disease.index')
        ->set('search', "زهرا\u{200C}آقايي")
        ->instance()->cases()->pluck('id')->all())
        ->toBe([$zahraCase->id]);

    // Persian digits typed on a Persian keyboard still find the Latin code.
    expect(Livewire::test('disease.index')
        ->set('search', '۰۰۱۳۵۴۲۴۱۹')
        ->instance()->cases()->pluck('id')->all())
        ->toBe([$maryamCase->id]);

    // #1971: the predicate compares the stored folded columns, not a per-row fold.
    $component = Livewire::test('disease.index')->set('search', 'زهرا آقایی')->instance();
    $query = DiseaseCase::query();
    (new ReflectionMethod($component, 'applyPatientSearch'))->invoke($component, $query);
    $sql = $query->toSql();

    expect($sql)->toContain('first_name_folded')
        ->toContain('last_name_folded')
        ->toContain('full_name_folded')
        ->toContain('full_name_rev_folded')
        ->not->toContain('regexp_replace');
});

test('the index paginates by perPage, clamps it, and a filter change resets the page', function () {
    $disease = dc_disease('page-disease');

    foreach (['2026-10-01', '2026-10-02', '2026-10-03'] as $day) {
        dc_case($this->actorUnit, ['disease_id' => $disease->id, 'diagnosed_at' => $day]);
    }

    $component = Livewire::test('disease.index')->set('perPage', 2);

    expect($component->instance()->cases()->perPage())->toBe(2)
        ->and($component->instance()->cases()->count())->toBe(2)
        ->and($component->instance()->cases()->total())->toBe(3);

    $component->call('setPage', 2);
    expect($component->instance()->cases()->count())->toBe(1);

    $component->set('diseaseFilter', $disease->id)
        ->assertSet('paginators.page', 1);

    // The defensive clamp (App\Traits\ClampsPageSize): 0 is normalised to 1,
    // never handed to paginate() — paginate(0) silently falls back to 15.
    $component->set('perPage', 0);
    expect($component->instance()->cases()->count())->toBe(1);
});

test('the index projects exactly the columns it renders and never hydrates the jsonb fields payload', function () {
    $disease = dc_disease('projection-disease', ['name_fa' => 'پرفشاری خون']);
    $patient = dc_patient();
    $subjectUnit = Unit::factory()->create([
        'parent_id' => $this->actorUnit->id,
        'name' => 'خانه بهداشت پروجکشن',
    ]);

    dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
        'subject_unit_id' => $subjectUnit->id,
        'diagnosed_at' => '2026-10-01',
        'recorded_at' => '2026-10-03',
        'fields' => ['sys' => 120, 'note' => 'payload-sentinel'],
    ]);

    $component = Livewire::test('disease.index');

    $rows = $component->instance()->cases()->items();

    expect($rows)->toHaveCount(1);

    $keys = array_keys(array_values($rows)[0]->getAttributes());
    sort($keys);

    expect($keys)->toBe([
        'diagnosed_at',
        'disease_id',
        'id',
        'patient_id',
        'recorded_at',
        'subject_unit_id',
        'unit_id',
    ]);

    $component
        ->assertSee($patient->fullName())
        ->assertSee($patient->kod_melli)
        ->assertSee('پرفشاری خون')
        ->assertSee(dc_jalali('2026-10-01'))
        ->assertSee(dc_jalali('2026-10-03'))
        ->assertSee($subjectUnit->name)
        ->assertSee('ثبت: '.$this->actorUnit->name)
        ->assertDontSee('payload-sentinel');
});

test('edit still loads the stored fields for a case the projected list did not hydrate', function () {
    $disease = dc_disease('edit-projection-disease');
    dc_required_defs($disease);
    $patient = dc_patient();

    // Newest first: with `perPage = 1` only this row is hydrated by the list.
    $listed = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'diagnosed_at' => '2026-10-05',
        'recorded_at' => '2026-10-05',
        'fields' => ['sys' => 999, 'dia' => 999],
    ]);

    $target = dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
        'diagnosed_at' => '2026-10-01',
        'recorded_at' => '2026-10-01',
        'fields' => ['sys' => 120, 'dia' => 80],
    ]);

    $component = Livewire::test('disease.index')->set('perPage', 1);

    expect($component->instance()->cases()->pluck('id')->all())->toBe([$listed->id]);

    $component
        ->call('edit', $target->id)
        ->assertSet('editingId', $target->id)
        ->assertSet('fields.sys', 120)
        ->assertSet('fields.dia', 80);
});

test('an empty unit scope renders the banner and lists nothing', function () {
    $disease = dc_disease('empty-scope-disease');
    dc_case($this->actorUnit, ['disease_id' => $disease->id]);

    $this->actor->units()->detach();
    $this->actor->person?->update(['u_id' => null]);
    Session::forget('current_unit_id');
    app(AccessService::class)->clearCache($this->actor);

    Livewire::test('disease.index')
        ->assertSee('واحدی برای نمایش انتخاب نشده')
        ->assertSet('emptyScope', true)
        ->assertDontSee('رضایی');
});

// ── index: edit and delete ────────────────────────────────────────────────

test('editing changes the dynamic fields and subject unit but never the recorder unit', function () {
    $disease = dc_disease('edit-disease');
    dc_required_defs($disease);
    $patient = dc_patient();

    $case = dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80],
    ]);

    $descendant = Unit::factory()->create(['parent_id' => $this->actorUnit->id]);
    $outside = Unit::factory()->create();

    $component = Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->assertSet('editingId', $case->id)
        ->assertSet('diagnosedAt', dc_jalali('2026-10-01'))
        // Byte-level oracle: the stored date must render exactly as the old
        // inline `Jalalian::fromCarbon(...)->format('Y/m/d')` spelled it (#1840).
        ->assertSet('diagnosedAt', Jalalian::fromCarbon($case->diagnosed_at)->format('Y/m/d'))
        ->assertSet('fields.sys', 120)
        ->set('subjectUnitId', $outside->id)
        ->call('saveEdit')
        ->assertHasErrors('subjectUnitId');

    $this->assertDatabaseHas('disease_cases', [
        'id' => $case->id,
        'unit_id' => $this->actorUnit->id,
        'subject_unit_id' => $this->actorUnit->id,
        'fields->sys' => 120,
    ]);

    $component
        ->set('subjectUnitId', $descendant->id)
        ->set('fields.sys', 130)
        ->set('diagnosedAt', dc_jalali('2026-09-30'))
        ->call('saveEdit')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', [
        'id' => $case->id,
        'unit_id' => $this->actorUnit->id,
        'subject_unit_id' => $descendant->id,
        'fields->sys' => 130,
        'diagnosed_at' => '2026-09-30',
    ]);
});

test('editing a case rejects an impossible Jalali date in a dynamic date field', function () {
    $disease = dc_disease('edit-date-strict');
    dc_required_defs($disease);
    $patient = dc_patient();

    $case = dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80],
    ]);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('fields.onset', '1404/13/01')
        ->call('saveEdit')
        ->assertHasErrors('fields.onset');

    expect($case->refresh()->fields)->not->toHaveKey('onset');
});

test('editing preserves stored field keys whose definition no longer exists', function () {
    $disease = dc_disease('orphan-disease');
    dc_required_defs($disease);

    $case = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80, 'legacy' => 'kept'],
    ]);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('fields.sys', 125)
        ->call('saveEdit')
        ->assertHasNoErrors();

    $case->refresh();

    expect($case->fields['sys'])->toBe(125)
        ->and($case->fields['legacy'])->toBe('kept');
});

test('a client cannot write the orphan bookkeeping state', function () {
    $disease = dc_disease('orphan-not-client-writable');
    dc_required_defs($disease);

    $case = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80, 'legacy' => 'kept'],
    ]);

    // #1870: this used to be public Livewire state, so a crafted
    // POST /livewire/update could shadow `sys` and inject `evil`.
    expect(fn () => Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('orphanFields', ['sys' => 999, 'evil' => 'injected'])
    )->toThrow(PublicPropertyNotFoundException::class);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('fields.sys', 130)
        ->call('saveEdit')
        ->assertHasNoErrors();

    $case->refresh();

    expect($case->fields['sys'])->toBe(130)
        ->and($case->fields['legacy'])->toBe('kept')
        ->and($case->fields)->not->toHaveKey('evil');
});

test('orphans survive a saveEdit that was never preceded by edit()', function () {
    $disease = dc_disease('orphan-direct-save');
    dc_required_defs($disease);

    $case = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80, 'legacy' => 'kept'],
    ]);

    // #1870: `editingId` is client-settable, so `saveEdit()` must not depend on
    // `edit()` having populated a property first — that path destroyed every
    // orphan silently.
    Livewire::test('disease.index')
        ->set('editingId', $case->id)
        ->set('fields', ['sys' => 130, 'dia' => 80])
        ->set('diagnosedAt', dc_jalali('2026-10-01'))
        ->set('recordedAt', dc_jalali('2026-10-01'))
        ->set('subjectUnitId', $this->actorUnit->id)
        ->call('saveEdit')
        ->assertHasNoErrors();

    expect($case->refresh()->fields)
        ->toMatchArray(['sys' => 130, 'dia' => 80, 'legacy' => 'kept']);
});

test('orphans loaded for one case never land on another', function () {
    $disease = dc_disease('orphan-cross-case');
    dc_required_defs($disease);
    $patient = dc_patient();

    $caseA = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'patient_id' => $patient->id,
        'diagnosed_at' => '2026-10-01',
        'fields' => ['sys' => 120, 'dia' => 80, 'legacyA' => 'from-a'],
    ]);

    $caseB = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'patient_id' => $patient->id,
        'diagnosed_at' => '2026-10-05',
        'fields' => ['sys' => 110, 'dia' => 70],
    ]);

    Livewire::test('disease.index')
        ->call('edit', $caseA->id)
        ->set('editingId', $caseB->id)
        ->set('diagnosedAt', dc_jalali('2026-10-05'))
        // #1879 rejects a recorded date before the diagnosed date. Switching
        // editingId with set() (rather than edit()) leaves caseA's recorded
        // date behind, so move it with the case under test.
        ->set('recordedAt', dc_jalali('2026-10-05'))
        ->call('saveEdit')
        ->assertHasNoErrors();

    expect($caseB->refresh()->fields)->not->toHaveKey('legacyA');
});

test('the orphan merge fires updated so the disease map cache is invalidated', function () {
    $disease = dc_disease('orphan-cache');
    dc_required_defs($disease);

    $case = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80, 'legacy' => 'kept'],
    ]);

    // #1245 invalidates `disease_maps` from `DiseaseCase::updated`, so the LAST
    // event must already carry the merged fields. `saveQuietly()` fired none:
    // the only event saw the orphan-less row, and a concurrent reader could
    // cache that state under the fresh version for the full 60-minute TTL.
    $payloads = [];
    DiseaseCase::updated(function (DiseaseCase $model) use (&$payloads): void {
        $payloads[] = $model->fields;
    });

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->call('saveEdit')
        ->assertHasNoErrors();

    expect($payloads)->not->toBeEmpty()
        ->and(end($payloads))->toHaveKey('legacy');
});

test('a failing orphan merge rolls back the whole edit with orphans intact', function () {
    $disease = dc_disease('orphan-rollback');
    dc_required_defs($disease);

    $case = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80, 'legacy' => 'kept'],
    ]);
    $beforeLogs = ActivityLog::query()
        ->where('type', 'updated')
        ->where('subject_type', DiseaseCase::class)
        ->where('subject_id', $case->id)
        ->count();

    $failMergeWrite = true;

    DiseaseCase::updating(function (DiseaseCase $model) use (&$failMergeWrite, $case): void {
        if ($failMergeWrite
            && $model->id === $case->id
            && array_key_exists('legacy', $model->fields ?? [])) {
            throw new RuntimeException('merge-write failure');
        }
    });

    $thrown = null;

    try {
        Livewire::test('disease.index')
            ->call('edit', $case->id)
            ->set('fields.sys', 125)
            ->call('saveEdit');
    } catch (RuntimeException $e) {
        $thrown = $e;
    } finally {
        $failMergeWrite = false;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($thrown?->getMessage())->toBe('merge-write failure');

    $case->refresh();

    expect($case->fields)->toMatchArray(['sys' => 120, 'dia' => 80, 'legacy' => 'kept'])
        ->and(ActivityLog::query()
            ->where('type', 'updated')
            ->where('subject_type', DiseaseCase::class)
            ->where('subject_id', $case->id)
            ->count())->toBe($beforeLogs);
});

test('a deactivated definition keeps its stored value against a client write', function () {
    $disease = dc_disease('orphan-inactive-def');
    dc_required_defs($disease);

    DiseaseFieldDef::query()->create([
        'disease_id' => $disease->id,
        'field_key' => 'fever',
        'label_fa' => 'تب',
        'type' => 'number',
        'required' => false,
        'sort' => 9,
        'is_active' => false,
    ]);

    $case = dc_case($this->actorUnit, [
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80, 'fever' => 39],
    ]);

    // No `assertHasNoErrors` on purpose: before #1852 the validator still
    // accepts an inactive key and the orphan merge reverts it; after #1852 the
    // key is rejected as unknown. Either way the stored value must not change.
    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('fields.fever', 41)
        ->call('saveEdit');

    expect($case->refresh()->fields['fever'])->toBe(39);
});

test('a case outside the unit scope cannot be opened for editing', function () {
    $disease = dc_disease('foreign-edit-disease');
    $foreignUnit = Unit::factory()->create();

    $case = dc_case($foreignUnit, [
        'disease_id' => $disease->id,
        'subject_unit_id' => $foreignUnit->id,
    ]);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->assertStatus(403);
});

test('editing writes an updated activity log with the old and new values', function () {
    $disease = dc_disease('log-edit-disease');
    $case = dc_case($this->actorUnit, ['disease_id' => $disease->id]);
    $descendant = Unit::factory()->create(['parent_id' => $this->actorUnit->id]);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('subjectUnitId', $descendant->id)
        ->set('diagnosedAt', dc_jalali('2026-10-03'))
        ->set('recordedAt', dc_jalali('2026-10-03'))
        ->call('saveEdit')
        ->assertHasNoErrors();

    $log = ActivityLog::query()
        ->where('type', 'updated')
        ->where('subject_type', DiseaseCase::class)
        ->where('subject_id', $case->id)
        ->firstOrFail();

    expect($log->old_values['subject_unit_id'])->toBe($this->actorUnit->id)
        ->and($log->new_values['subject_unit_id'])->toBe($descendant->id)
        ->and($log->old_values['diagnosed_at'])->toBe('2026-10-01')
        ->and($log->new_values['diagnosed_at'])->toBe('2026-10-03');
});

test('deleting removes the row and writes a deleted activity log', function () {
    $disease = dc_disease('delete-disease');
    $case = dc_case($this->actorUnit, ['disease_id' => $disease->id]);

    Livewire::test('disease.index')
        ->call('delete', $case->id)
        ->assertHasNoErrors();

    $this->assertDatabaseMissing('disease_cases', ['id' => $case->id]);

    $log = ActivityLog::query()
        ->where('type', 'deleted')
        ->where('subject_type', DiseaseCase::class)
        ->where('subject_id', $case->id)
        ->firstOrFail();

    expect($log->old_values['unit_id'])->toBe($this->actorUnit->id)
        ->and($log->old_values['subject_unit_id'])->toBe($this->actorUnit->id);
});

test('cases index renders the theme selector', function () {
    Livewire::test('disease.index')->assertSeeHtml('theme-controller');
});

test('disease create renders the theme selector', function () {
    Livewire::test('disease.create')->assertSeeHtml('theme-controller');
});

test('disease patients renders the theme selector', function () {
    Livewire::test('disease.patients')->assertSeeHtml('theme-controller');
});

test('a case outside the unit scope cannot be deleted', function () {
    $disease = dc_disease('foreign-delete-disease');
    $foreignUnit = Unit::factory()->create();

    $case = dc_case($foreignUnit, [
        'disease_id' => $disease->id,
        'subject_unit_id' => $foreignUnit->id,
    ]);

    Livewire::test('disease.index')
        ->call('delete', $case->id)
        ->assertStatus(403);

    $this->assertDatabaseHas('disease_cases', ['id' => $case->id]);
});

// ── #1650: diagnosedAt / recordedAt must reject impossible Jalali dates ───

test('create rejects an impossible Jalali diagnosed date without inserting', function (string $value) {
    $disease = dc_disease();
    $patient = dc_patient();

    dc_form($patient, $disease)
        ->set('diagnosedAt', $value)
        ->call('save')
        ->assertHasErrors('diagnosedAt');

    $this->assertDatabaseCount('disease_cases', 0);
})->with([
    'month 13' => ['1404/13/01'],
    'day 32' => ['1404/02/32'],
    'esfand 30 of a non-leap year' => ['1404/12/30'],
]);

test('create rejects an impossible Jalali recorded date without inserting', function (string $value) {
    $disease = dc_disease();
    $patient = dc_patient();

    dc_form($patient, $disease)
        ->set('recordedAt', $value)
        ->call('save')
        ->assertHasErrors('recordedAt');

    $this->assertDatabaseCount('disease_cases', 0);
})->with([
    'month 13' => ['1404/13/01'],
    'day 32' => ['1404/02/32'],
    'esfand 30 of a non-leap year' => ['1404/12/30'],
]);

test('edit rejects an impossible Jalali diagnosed date without changing the row', function (string $value) {
    $disease = dc_disease('edit-strict-diagnosed');
    $patient = dc_patient();
    $case = dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
    ]);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('diagnosedAt', $value)
        ->call('saveEdit')
        ->assertHasErrors('diagnosedAt');

    $this->assertDatabaseHas('disease_cases', [
        'id' => $case->id,
        'diagnosed_at' => '2026-10-01',
        'recorded_at' => '2026-10-01',
    ]);
})->with([
    'month 13' => ['1404/13/01'],
    'day 32' => ['1404/02/32'],
    'esfand 30 of a non-leap year' => ['1404/12/30'],
]);

test('edit rejects an impossible Jalali recorded date without changing the row', function (string $value) {
    $disease = dc_disease('edit-strict-recorded');
    $patient = dc_patient();
    $case = dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
    ]);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('recordedAt', $value)
        ->call('saveEdit')
        ->assertHasErrors('recordedAt');

    $this->assertDatabaseHas('disease_cases', [
        'id' => $case->id,
        'diagnosed_at' => '2026-10-01',
        'recorded_at' => '2026-10-01',
    ]);
})->with([
    'month 13' => ['1404/13/01'],
    'day 32' => ['1404/02/32'],
    'esfand 30 of a non-leap year' => ['1404/12/30'],
]);

test('create stores valid Jalali diagnosed and recorded dates as Gregorian', function () {
    $disease = dc_disease('create-date-both-valid');
    $patient = dc_patient();

    dc_form($patient, $disease)
        ->set('diagnosedAt', '1404/02/15')
        ->set('recordedAt', '1404/02/15')
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', [
        'patient_id' => $patient->id,
        'diagnosed_at' => '2025-05-05',
        'recorded_at' => '2025-05-05',
    ]);
});

test('edit stores valid Jalali diagnosed and recorded dates as Gregorian', function () {
    $disease = dc_disease('edit-date-both-valid');
    $patient = dc_patient();
    $case = dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
    ]);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('diagnosedAt', '1404/02/15')
        ->set('recordedAt', '1404/02/15')
        ->call('saveEdit')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('disease_cases', [
        'id' => $case->id,
        'diagnosed_at' => '2025-05-05',
        'recorded_at' => '2025-05-05',
    ]);
});

test('creating a case ignores a deactivated required definition', function () {
    $disease = dc_disease('inactive-def-create');
    dc_required_defs($disease);

    DiseaseFieldDef::query()->create([
        'disease_id' => $disease->id,
        'field_key' => 'legacy',
        'label_fa' => 'فیلد قدیمی',
        'type' => 'number',
        'required' => true,
        'is_active' => false,
        'sort' => 6,
    ]);

    $patient = dc_patient();

    dc_form($patient, $disease, ['sys' => '120', 'dia' => '80'])
        ->call('save')
        ->assertHasNoErrors();

    $case = DiseaseCase::query()->where('patient_id', $patient->id)->firstOrFail();

    expect($case->fields)->toMatchArray(['sys' => 120, 'dia' => 80])
        ->and($case->fields)->not->toHaveKey('legacy');
});

test('editing succeeds and preserves a stored value whose definition was deactivated', function () {
    $disease = dc_disease('inactive-def-edit');
    dc_required_defs($disease);
    $patient = dc_patient();

    $case = dc_case($this->actorUnit, [
        'patient_id' => $patient->id,
        'disease_id' => $disease->id,
        'fields' => ['sys' => 120, 'dia' => 80],
    ]);

    DiseaseFieldDef::query()
        ->where('disease_id', $disease->id)
        ->where('field_key', 'dia')
        ->update(['is_active' => false]);

    Livewire::test('disease.index')
        ->call('edit', $case->id)
        ->set('fields.sys', 125)
        ->call('saveEdit')
        ->assertHasNoErrors();

    $case->refresh();

    expect($case->fields['sys'])->toBe(125)
        ->and($case->fields['dia'])->toBe(80);
});

test('the service rejects a recorded date before the diagnosed date and the error lands on recordedAt', function () {
    $disease = dc_disease('order-create-disease');
    $patient = dc_patient();

    dc_form($patient, $disease)
        ->set('diagnosedAt', dc_jalali('2026-10-01'))
        ->set('recordedAt', dc_jalali('2026-09-30'))
        ->call('save')
        ->assertHasErrors('recordedAt');

    $this->assertDatabaseCount('disease_cases', 0);
});

test('the create form rejects a future diagnosed date through the service', function () {
    $disease = dc_disease('future-create-disease');
    $patient = dc_patient();

    dc_form($patient, $disease)
        ->set('diagnosedAt', dc_jalali(now()->addDay()->toDateString()))
        ->call('save')
        ->assertHasErrors('diagnosedAt');

    $this->assertDatabaseCount('disease_cases', 0);
});
