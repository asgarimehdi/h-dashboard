<?php

namespace Tests\Feature;

use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\Patient;
use App\Models\Unit;
use App\Models\User;
use App\Services\Disease\DiseaseFieldValidator;
use App\Services\Disease\DiseaseMapService;
use App\Support\BaseUnitTypes;
use Database\Seeders\BoundarySeeder;
use Database\Seeders\DemoDiseaseDataSeeder;
use Database\Seeders\DiseaseSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PersonsTableSeeder;
use Database\Seeders\RegionSeeder;
use Database\Seeders\UnitSeeder;
use Database\Seeders\UnitTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Morilog\Jalali\Jalalian;
use RuntimeException;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(DemoDiseaseDataSeeder::class);

/**
 * #2422 — synthetic demo patients and disease cases for the disease map.
 */
class DemoDiseaseDataSeederTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLookupTables();

        foreach (['boundaries', 'unit_types', 'regions'] as $table) {
            DB::statement("SELECT setval('{$table}_id_seq', COALESCE((SELECT MAX(id) FROM {$table}), 1), false)");
        }

        // Same prerequisite order as DatabaseSeeder.
        $this->seed(BoundarySeeder::class);
        $this->seed(UnitTypeSeeder::class);
        $this->seed(RegionSeeder::class);
        $this->seed(UnitSeeder::class);
        $this->seed(PersonsTableSeeder::class);
        $this->seed(DiseaseSeeder::class);
        $this->seed(PermissionSeeder::class);
    }

    /**
     * Eligible subject units: active base unit types with coordinates and a
     * region, so both the unit-marker and region-choropleth layers can place
     * their cases.
     *
     * @return list<int>
     */
    private function eligibleUnitIds(): array
    {
        return Unit::query()
            ->whereIn('unit_type_id', BaseUnitTypes::IDS)
            ->where('is_active', true)
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->whereNotNull('region_id')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Same deterministic regional sample selected by DemoDiseaseDataSeeder.
     *
     * @return list<int>
     */
    private function demoUnitIds(): array
    {
        return Unit::query()
            ->whereIn('unit_type_id', [
                ...DemoDiseaseDataSeeder::HEALTH_BASE_TYPE_IDS,
                DemoDiseaseDataSeeder::HEALTH_HOUSE_TYPE_ID,
            ])
            ->where('is_active', true)
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->whereNotNull('region_id')
            ->orderBy('id')
            ->get()
            ->groupBy('region_id')
            ->flatMap(function ($regionUnits) {
                $houses = $regionUnits
                    ->where('unit_type_id', DemoDiseaseDataSeeder::HEALTH_HOUSE_TYPE_ID)
                    ->take(intdiv(DemoDiseaseDataSeeder::UNITS_PER_REGION, 2));
                $healthBases = $regionUnits
                    ->whereIn('unit_type_id', DemoDiseaseDataSeeder::HEALTH_BASE_TYPE_IDS)
                    ->take(intdiv(DemoDiseaseDataSeeder::UNITS_PER_REGION, 2));
                $selected = $houses->concat($healthBases);
                $remaining = DemoDiseaseDataSeeder::UNITS_PER_REGION - $selected->count();

                if ($remaining > 0) {
                    $selectedIds = $selected->modelKeys();
                    $selected = $selected->concat(
                        $regionUnits
                            ->reject(fn (Unit $unit) => in_array($unit->getKey(), $selectedIds, true))
                            ->take($remaining)
                    );
                }

                return $selected;
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    public function test_it_creates_dense_synthetic_cases_for_each_unit_disease_and_jalali_month(): void
    {
        $this->seed(DemoDiseaseDataSeeder::class);

        $expectedPatients = count($this->demoUnitIds())
            * DemoDiseaseDataSeeder::MONTH_WINDOW
            * DemoDiseaseDataSeeder::PATIENTS_PER_UNIT_MONTH;
        $expectedCases = $expectedPatients * Disease::query()->where('is_active', true)->count();

        $this->assertSame($expectedPatients, Patient::query()->count());
        $this->assertSame($expectedCases, DiseaseCase::query()->count());

        $staffByUnit = DB::table('user_units')
            ->join('users', 'users.id', '=', 'user_units.user_id')
            ->whereIn('user_units.unit_id', $this->demoUnitIds())
            ->where('user_units.is_primary', true)
            ->pluck('users.id', 'user_units.unit_id');
        $this->assertCount(count($this->demoUnitIds()), $staffByUnit);
        $this->assertSame(
            $expectedCases,
            DiseaseCase::query()->whereNotNull('recorded_by_user_id')->count(),
            'هر پرونده نمونه باید شناسه کاربر ثبت‌کننده داشته باشد.'
        );

        foreach (DiseaseCase::query()->select('unit_id', 'recorded_by_user_id')->distinct()->get() as $caseOwner) {
            $this->assertSame(
                (int) $caseOwner->unit_id,
                (int) User::query()->findOrFail($caseOwner->recorded_by_user_id)->primaryUnit()->id,
                'کاربر ثبت‌کننده باید واحد اصلی متناظر با واحد ثبت پرونده را داشته باشد.'
            );
        }

        $patients = Patient::query()->get();
        $this->assertSame(
            $expectedPatients,
            $patients->pluck('kod_melli')->unique()->count(),
            'شناسه ملی بیماران نمونه باید یکتا باشد.'
        );

        foreach ($patients as $patient) {
            $this->assertMatchesRegularExpression('/^\d{10}$/', $patient->kod_melli);
            $this->assertStringStartsWith(
                DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX,
                $patient->kod_melli,
                'بیماران نمونه باید در namespace ثابت و ساختگی ساخته شوند.'
            );
        }

        $activeDiseases = Disease::query()->where('is_active', true)->orderBy('sort')->get();
        $this->assertNotEmpty($activeDiseases);

        $eligibleUnits = $this->eligibleUnitIds();
        $this->assertNotEmpty($eligibleUnits, 'UnitSeeder باید واحد پایه فعال دارای مختصات و شهرستان داشته باشد.');

        $today = Carbon::today();
        $earliest = $today->copy()->subDays(365);
        $validator = app(DiseaseFieldValidator::class);
        $casesPerDisease = [];
        $unitMonthDiseaseCells = [];

        foreach (DiseaseCase::query()->with(['patient', 'disease.fieldDefs', 'recordedBy'])->get() as $case) {
            $this->assertNotNull($case->patient);
            $this->assertNotNull($case->recordedBy, 'پرونده نمونه باید کاربر ثبت‌کننده را داشته باشد.');
            $this->assertSame(
                (int) $case->recorded_by_user_id,
                (int) $case->recordedBy->id,
                'رابطه recordedBy باید کاربر ثبت‌کننده پرونده را برگرداند.'
            );
            $this->assertTrue($case->disease->is_active, 'پرونده نمونه باید به بیماری فعال متصل باشد.');
            $this->assertContains($case->unit_id, $eligibleUnits);
            $this->assertContains($case->subject_unit_id, $eligibleUnits);
            $this->assertSame($case->unit_id, $case->subject_unit_id);

            $this->assertTrue(
                $case->diagnosed_at->greaterThanOrEqualTo($earliest)
                && $case->diagnosed_at->lessThanOrEqualTo($today),
                'تاریخ تشخیص باید در بازه ۱۲ ماه اخیر باشد.'
            );
            $this->assertTrue(
                $case->recorded_at->greaterThanOrEqualTo($case->diagnosed_at)
                && $case->recorded_at->lessThanOrEqualTo($today),
                'تاریخ ثبت باید بین تاریخ تشخیص و امروز باشد.'
            );

            $defs = $case->disease->fieldDefs()->where('is_active', true)->orderBy('sort')->get();
            $this->assertNotEmpty($defs);

            $this->assertEqualsCanonicalizing(
                $defs->pluck('field_key')->all(),
                array_keys($case->fields),
                'کلیدهای fields باید دقیقاً همان field_keyهای تعریف‌شده باشند.'
            );

            $validator->validate($defs, $case->fields);

            foreach ($defs as $def) {
                $value = $case->fields[$def->field_key];

                match ($def->type) {
                    'number' => $this->assertTrue(is_int($value) || is_float($value), "فیلد {$def->field_key} باید عددی باشد."),
                    'select' => $this->assertContains($value, $def->options, "فیلد {$def->field_key} باید یکی از گزینه‌های تعریف‌شده باشد."),
                    'text' => $this->assertIsString($value, "فیلد {$def->field_key} باید متن باشد."),
                    'date' => $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $value, "فیلد {$def->field_key} باید تاریخ معتبر باشد."),
                };
            }

            $casesPerDisease[$case->disease_id] = ($casesPerDisease[$case->disease_id] ?? 0) + 1;
            $monthKey = Jalalian::fromCarbon($case->diagnosed_at)->format('Y/m');
            $cellKey = $case->disease_id.':'.$case->subject_unit_id.':'.$monthKey;
            $unitMonthDiseaseCells[$cellKey] = ($unitMonthDiseaseCells[$cellKey] ?? 0) + 1;
        }

        $this->assertNotEmpty($unitMonthDiseaseCells);
        foreach ($unitMonthDiseaseCells as $cell => $count) {
            $this->assertGreaterThanOrEqual(
                DemoDiseaseDataSeeder::PATIENTS_PER_UNIT_MONTH,
                $count,
                "سلول بیماری/واحد/ماه {$cell} باید حداقل پنج پرونده داشته باشد."
            );
        }

        foreach ($activeDiseases as $disease) {
            $this->assertGreaterThanOrEqual(
                1,
                $casesPerDisease[$disease->id] ?? 0,
                "بیماری فعال {$disease->slug} باید حداقل یک پرونده نمونه داشته باشد."
            );
        }
    }

    public function test_it_is_idempotent_and_leaves_manual_records_untouched(): void
    {
        $eligibleUnitId = $this->eligibleUnitIds()[0];
        $disease = Disease::query()->where('is_active', true)->orderBy('sort')->firstOrFail();

        $manualPatient = Patient::factory()->create([
            'kod_melli' => '1111111111',
            'first_name' => 'دستی',
            'last_name' => 'واقعی',
        ]);

        $manualCase = DiseaseCase::factory()->create([
            'patient_id' => $manualPatient->id,
            'disease_id' => $disease->id,
            'unit_id' => $eligibleUnitId,
            'subject_unit_id' => $eligibleUnitId,
            'diagnosed_at' => '2026-01-15',
            'recorded_at' => '2026-01-16',
            'fields' => [],
        ]);

        $manualPatientBefore = (array) DB::table('patients')->where('id', $manualPatient->id)->first();
        $manualCaseBefore = (array) DB::table('disease_cases')->where('id', $manualCase->id)->first();

        $this->seed(DemoDiseaseDataSeeder::class);

        $expectedPatients = count($this->demoUnitIds())
            * DemoDiseaseDataSeeder::MONTH_WINDOW
            * DemoDiseaseDataSeeder::PATIENTS_PER_UNIT_MONTH;
        $expectedCases = $expectedPatients * Disease::query()->where('is_active', true)->count();

        $this->assertSame($expectedPatients + 1, Patient::query()->count());
        $this->assertSame($expectedCases + 1, DiseaseCase::query()->count());

        $caseIdsBefore = DiseaseCase::query()->orderBy('id')->pluck('id')->all();

        Carbon::setTestNow(Carbon::now()->addDays(2));

        try {
            // Re-running must not duplicate rows even on a later calendar day.
            $this->seed(DemoDiseaseDataSeeder::class);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame($expectedPatients + 1, Patient::query()->count());
        $this->assertSame($expectedCases + 1, DiseaseCase::query()->count());
        $this->assertSame($caseIdsBefore, DiseaseCase::query()->orderBy('id')->pluck('id')->all());

        $this->assertEquals($manualPatientBefore, (array) DB::table('patients')->where('id', $manualPatient->id)->first());
        $this->assertEquals($manualCaseBefore, (array) DB::table('disease_cases')->where('id', $manualCase->id)->first());
    }

    public function test_seeded_cases_are_visible_in_unit_and_region_map_views(): void
    {
        $this->seed(DemoDiseaseDataSeeder::class);

        $root = Unit::query()->whereNull('parent_id')->orderBy('id')->firstOrFail();
        $disease = Disease::query()
            ->where('is_active', true)
            ->whereHas('diseaseCases')
            ->orderBy('sort')
            ->firstOrFail();

        $expectedCases = DiseaseCase::query()->where('disease_id', $disease->id)->count();
        $this->assertGreaterThan(0, $expectedCases);

        $user = User::factory()->create();
        $user->units()->attach($root->id, ['role' => 'staff', 'is_primary' => true]);
        $user->givePermissionTo('map');
        Session::put('current_unit_id', $root->id);

        $token = $this->createApiToken($user, ['gis:read']);
        $from = Jalalian::fromCarbon(Carbon::today()->subDays(365))->format('Y/m/d');
        $to = Jalalian::fromCarbon(Carbon::today())->format('Y/m/d');

        $unitResponse = $this->apiGet(
            "/api/gis/disease-map?disease={$disease->id}&zoom=".DiseaseMapService::ZOOM_SWITCH
            ."&from={$from}&to={$to}",
            $token
        );

        $unitResponse->assertOk();
        $this->assertSame('unit', $unitResponse->json('meta.level'));
        $this->assertNotEmpty($unitResponse->json('features'));
        $unitFeatures = $unitResponse->json('features');
        $unsuppressedUnitCases = 0;
        foreach ($unitFeatures as $feature) {
            $properties = $feature['properties'];
            $this->assertArrayHasKey('suppressed', $properties);
            if ($properties['suppressed']) {
                $this->assertNull($properties['cases']);
            } else {
                $this->assertIsInt($properties['cases']);
                $unsuppressedUnitCases += $properties['cases'];
            }
        }
        $this->assertLessThanOrEqual($expectedCases, $unsuppressedUnitCases);
        $this->assertSame(0, $unitResponse->json('meta.unmapped_cases'));
        $this->assertFalse($unitResponse->json('meta.unmapped_suppressed'));

        foreach (['patient_id', 'kod_melli', 'first_name', 'last_name', 'fields'] as $key) {
            $this->assertStringNotContainsString($key, $unitResponse->getContent());
        }

        $regionResponse = $this->apiGet(
            "/api/gis/disease-map?disease={$disease->id}&zoom=".(DiseaseMapService::ZOOM_SWITCH - 1)
            ."&from={$from}&to={$to}",
            $token
        );

        $regionResponse->assertOk();
        $this->assertContains($regionResponse->json('meta.level'), ['county', 'province', 'mixed']);
        $this->assertNotEmpty($regionResponse->json('features'));
        $unsuppressedRegionCases = 0;
        foreach ($regionResponse->json('features') as $feature) {
            $properties = $feature['properties'];
            $this->assertArrayHasKey('suppressed', $properties);
            if ($properties['suppressed']) {
                $this->assertNull($properties['cases']);
            } else {
                $this->assertIsInt($properties['cases']);
                $unsuppressedRegionCases += $properties['cases'];
            }
        }
        $this->assertLessThanOrEqual($expectedCases, $unsuppressedRegionCases);
        $this->assertSame(0, $regionResponse->json('meta.unmapped_cases'));
        $this->assertFalse($regionResponse->json('meta.unmapped_suppressed'));
    }

    public function test_it_is_disabled_in_production_and_creates_no_samples(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->assertFalse(DemoDiseaseDataSeeder::isAllowed());

        try {
            $this->artisan('db:seed', [
                '--class' => DemoDiseaseDataSeeder::class,
                '--force' => true,
            ])->run();

            $this->fail('DemoDiseaseDataSeeder باید در محیط production اجرا را رد کند.');
        } catch (RuntimeException $e) {
            $this->assertSame(RuntimeException::class, $e::class);
            $this->assertStringContainsString(
                'DemoDiseaseDataSeeder is disabled in production',
                $e->getMessage()
            );
        }

        $this->assertDatabaseCount('patients', 0);
        $this->assertDatabaseCount('disease_cases', 0);
    }
}
