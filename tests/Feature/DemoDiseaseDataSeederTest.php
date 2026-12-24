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

    public function test_it_creates_varied_synthetic_distribution_for_each_unit_disease_and_jalali_month(): void
    {
        $this->seed(DemoDiseaseDataSeeder::class);

        $demoUnitIds = $this->demoUnitIds();
        $activeDiseases = Disease::query()->where('is_active', true)->orderBy('sort')->get();
        $activeDiseaseIds = $activeDiseases->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $this->assertNotEmpty($demoUnitIds);
        $this->assertNotEmpty($activeDiseases);

        $staffByUnit = DB::table('user_units')
            ->join('users', 'users.id', '=', 'user_units.user_id')
            ->whereIn('user_units.unit_id', $demoUnitIds)
            ->where('user_units.is_primary', true)
            ->pluck('users.id', 'user_units.unit_id');
        $this->assertCount(count($demoUnitIds), $staffByUnit);
        $this->assertSame(
            DiseaseCase::query()->count(),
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
        $this->assertGreaterThan(0, $patients->count());
        $this->assertLessThanOrEqual(
            DemoDiseaseDataSeeder::PATIENT_NAMESPACE_CAPACITY,
            $patients->count(),
            'تعداد بیماران نمونه نباید از ظرفیت namespace رزروشده بیشتر شود.'
        );
        $this->assertSame(
            $patients->count(),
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

        $eligibleUnits = $this->eligibleUnitIds();
        $this->assertNotEmpty($eligibleUnits, 'UnitSeeder باید واحد پایه فعال دارای مختصات و شهرستان داشته باشد.');

        $today = Carbon::today();
        $earliest = $today->copy()->subDays(365);
        $validator = app(DiseaseFieldValidator::class);

        $jalaliNow = Jalalian::fromCarbon($today);
        $year = (int) $jalaliNow->getYear();
        $month = (int) $jalaliNow->getMonth();
        $monthKeys = [];

        for ($index = 0; $index < DemoDiseaseDataSeeder::MONTH_WINDOW; $index++) {
            $monthKeys[] = sprintf('%04d/%02d', $year, $month);
            $month--;

            if ($month < 1) {
                $month = 12;
                $year--;
            }
        }

        $monthKeys = array_reverse($monthKeys);
        $cells = [];

        foreach ($activeDiseaseIds as $diseaseId) {
            foreach ($demoUnitIds as $unitId) {
                foreach ($monthKeys as $monthKey) {
                    $cells[$diseaseId.':'.$unitId.':'.$monthKey] = 0;
                }
            }
        }

        $casesPerDisease = [];
        $casesPerMonth = [];
        $casesPerUnit = [];
        $casesPerDiseaseMonth = [];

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

            $diseaseId = (int) $case->disease_id;
            $unitId = (int) $case->subject_unit_id;
            $monthKey = Jalalian::fromCarbon($case->diagnosed_at)->format('Y/m');
            $cellKey = $diseaseId.':'.$unitId.':'.$monthKey;

            $this->assertArrayHasKey($cellKey, $cells, 'پرونده نمونه باید در سلول بیماری/واحد/ماه برنامه‌ریزی‌شده باشد.');
            $cells[$cellKey]++;
            $casesPerDisease[$diseaseId] = ($casesPerDisease[$diseaseId] ?? 0) + 1;
            $casesPerMonth[$monthKey] = ($casesPerMonth[$monthKey] ?? 0) + 1;
            $casesPerUnit[$unitId] = ($casesPerUnit[$unitId] ?? 0) + 1;
            $casesPerDiseaseMonth[$diseaseId][$monthKey] = ($casesPerDiseaseMonth[$diseaseId][$monthKey] ?? 0) + 1;
        }

        foreach ($activeDiseases as $disease) {
            $this->assertGreaterThanOrEqual(
                1,
                $casesPerDisease[(int) $disease->id] ?? 0,
                "بیماری فعال {$disease->slug} باید حداقل یک پرونده نمونه داشته باشد."
            );
        }

        $counts = array_values($cells);
        $this->assertCount(
            count($demoUnitIds) * count($activeDiseases) * DemoDiseaseDataSeeder::MONTH_WINDOW,
            $counts
        );

        $min = min($counts);
        $max = max($counts);
        $this->assertTrue(
            $min === 0 || $min >= DemoDiseaseDataSeeder::MIN_CELL,
            'کمینه شمارش سلول‌ها باید صفر یا حداقل پنج باشد.'
        );
        $this->assertSame(
            0,
            count(array_filter($counts, fn (int $count): bool => $count > 0 && $count < DemoDiseaseDataSeeder::MIN_CELL)),
            'هیچ سلول مثبتی نباید بین ۱ تا ۴ مورد داشته باشد.'
        );
        $this->assertGreaterThan(0, count(array_filter($counts, fn (int $count): bool => $count === 0)), 'بخشی از سلول‌ها باید صفر باشند.');
        $this->assertLessThanOrEqual(DemoDiseaseDataSeeder::MAX_CELL, $max);

        $positive = array_values(array_filter($counts, fn (int $count): bool => $count > 0));
        $sortedPositive = $positive;
        sort($sortedPositive);
        $medianPositive = $sortedPositive[intdiv(count($sortedPositive), 2)];

        $this->assertGreaterThanOrEqual(30, $max, 'داده باید سلول‌های داغ (۳۰ مورد یا بیشتر) داشته باشد.');
        $this->assertTrue(
            $max >= 3 * $medianPositive || $max >= 30,
            'بیشینه باید حداقل سه برابر میانه سلول‌های مثبت یا حداقل ۳۰ باشد.'
        );
        $this->assertGreaterThan(0, count(array_filter($positive, fn (int $c): bool => $c >= 5 && $c <= 12)));
        $this->assertGreaterThan(0, count(array_filter($positive, fn (int $c): bool => $c >= 13 && $c <= 25)));
        $this->assertGreaterThan(
            0,
            count(array_filter($positive, fn (int $c): bool => $c >= 30 && $c <= DemoDiseaseDataSeeder::MAX_CELL))
        );

        $mean = array_sum($counts) / count($counts);
        $variance = 0.0;

        foreach ($counts as $count) {
            $variance += ($count - $mean) ** 2;
        }

        $coefficientOfVariation = sqrt($variance / count($counts)) / $mean;

        $this->assertGreaterThan(0.5, $coefficientOfVariation, 'پراکندگی شمارش سلول‌ها باید واضح باشد.');
        $this->assertGreaterThanOrEqual(8.0, $mean, 'میانگین سلول‌ها باید در محدوده هدف باشد.');
        $this->assertLessThanOrEqual(14.0, $mean, 'میانگین سلول‌ها باید در محدوده هدف باشد.');

        $diseaseTotals = array_map(
            fn (int $id): int => (int) ($casesPerDisease[$id] ?? 0),
            $activeDiseaseIds
        );
        // SeederGuardTest pins patientCount × activeDiseases === disease_cases
        // count, so every active disease must appear once for every patient.
        $this->assertSame(
            [$patients->count()],
            array_values(array_unique($diseaseTotals)),
            'هر بیماری فعال باید برای همه بیماران نمونه دقیقاً یک پرونده داشته باشد.'
        );

        $monthTotals = array_map(
            fn (string $key): int => (int) ($casesPerMonth[$key] ?? 0),
            $monthKeys
        );
        $this->assertGreaterThan(1, count(array_unique($monthTotals)), 'ماه‌ها باید مجموع متفاوت داشته باشند.');
        $this->assertGreaterThan(
            min($monthTotals) * 1.1,
            max($monthTotals),
            'موج زمانی باید مجموع ماه‌ها را متفاوت کند.'
        );

        $peakMonths = [];

        foreach ($activeDiseases as $disease) {
            $monthly = $casesPerDiseaseMonth[(int) $disease->id] ?? [];
            $this->assertNotEmpty($monthly);
            arsort($monthly);
            $peakMonths[] = array_key_first($monthly);
        }

        $this->assertSame(
            count($activeDiseases),
            count(array_unique($peakMonths)),
            'اوج زمانی هر بیماری باید روی ماه متفاوتی باشد.'
        );

        $unitTotals = array_map(
            fn (int $id): int => (int) ($casesPerUnit[$id] ?? 0),
            $demoUnitIds
        );
        $this->assertGreaterThan(1, count(array_unique($unitTotals)), 'واحدها باید خوشه‌های فضایی متفاوت داشته باشند.');
        $this->assertGreaterThan(
            max(1, min($unitTotals)) * 1.2,
            max($unitTotals),
            'توزیع فضایی باید کانون‌های پرتراکم و نواحی کم‌تراکم بسازد.'
        );
    }

    public function test_it_is_idempotent_and_leaves_manual_records_untouched(): void
    {
        $eligibleUnitId = $this->eligibleUnitIds()[0];
        $disease = Disease::query()->where('is_active', true)->orderBy('sort')->firstOrFail();

        $fixedNow = Jalalian::fromFormat('Y/m/d', '1405/06/15')->toCarbon()->setTime(12, 0, 0);
        Carbon::setTestNow($fixedNow);

        try {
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

            $patientCountBefore = Patient::query()->count();
            $caseCountBefore = DiseaseCase::query()->count();
            $this->assertGreaterThan(1, $patientCountBefore);
            $this->assertGreaterThan(1, $caseCountBefore);

            $staffIdsBefore = DB::table('users')
                ->where('n_code', 'like', DemoDiseaseDataSeeder::STAFF_N_CODE_PREFIX.'%')
                ->orderBy('id')
                ->pluck('id')
                ->all();
            $this->assertNotEmpty($staffIdsBefore);

            $syntheticPatientsBefore = $this->syntheticPatientSnapshot();
            $syntheticCasesBefore = $this->syntheticCaseSnapshot();

            // Re-running at the same instant converges to identical content
            // (no duplicates, no drift).
            $this->seed(DemoDiseaseDataSeeder::class);

            $this->assertSame($patientCountBefore, Patient::query()->count());
            $this->assertSame($caseCountBefore, DiseaseCase::query()->count());
            $this->assertEquals($syntheticPatientsBefore, $this->syntheticPatientSnapshot());
            $this->assertEquals($syntheticCasesBefore, $this->syntheticCaseSnapshot());

            Carbon::setTestNow(Carbon::now()->addDays(2));

            // Re-running on a later day must not duplicate rows or change the
            // planned distribution counts.
            $this->seed(DemoDiseaseDataSeeder::class);

            $this->assertSame($patientCountBefore, Patient::query()->count());
            $this->assertSame($caseCountBefore, DiseaseCase::query()->count());
            $this->assertSame(
                $patientCountBefore - 1,
                Patient::query()
                    ->where('kod_melli', 'like', DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX.'%')
                    ->distinct()
                    ->count('kod_melli')
            );
            $this->assertSame(
                $caseCountBefore - 1,
                DiseaseCase::query()
                    ->whereIn('patient_id', Patient::query()
                        ->where('kod_melli', 'like', DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX.'%')
                        ->select('id'))
                    ->count()
            );
            $this->assertSame(
                $staffIdsBefore,
                DB::table('users')
                    ->where('n_code', 'like', DemoDiseaseDataSeeder::STAFF_N_CODE_PREFIX.'%')
                    ->orderBy('id')
                    ->pluck('id')
                    ->all()
            );

            $this->assertEquals($manualPatientBefore, (array) DB::table('patients')->where('id', $manualPatient->id)->first());
            $this->assertEquals($manualCaseBefore, (array) DB::table('disease_cases')->where('id', $manualCase->id)->first());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_it_converges_stale_synthetic_rows_without_touching_manual_records_or_staff(): void
    {
        $eligibleUnitId = $this->eligibleUnitIds()[0];
        $disease = Disease::query()->where('is_active', true)->orderBy('sort')->firstOrFail();

        $stalePatient = Patient::factory()->create([
            'kod_melli' => DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX.'0001',
            'first_name' => 'قدیمی',
            'last_name' => 'یکنواخت',
        ]);
        $staleCase = DiseaseCase::factory()->create([
            'patient_id' => $stalePatient->id,
            'disease_id' => $disease->id,
            'unit_id' => $eligibleUnitId,
            'subject_unit_id' => $eligibleUnitId,
            'diagnosed_at' => '2026-01-15',
            'recorded_at' => '2026-01-16',
            'fields' => [],
        ]);
        $strayPatient = Patient::factory()->create([
            'kod_melli' => DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX.'0000',
            'first_name' => 'قدیمی',
            'last_name' => 'اضافه',
        ]);
        $strayCase = DiseaseCase::factory()->create([
            'patient_id' => $strayPatient->id,
            'disease_id' => $disease->id,
            'unit_id' => $eligibleUnitId,
            'subject_unit_id' => $eligibleUnitId,
            'diagnosed_at' => '2026-02-15',
            'recorded_at' => '2026-02-16',
            'fields' => [],
        ]);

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

        $this->assertDatabaseMissing('patients', ['id' => $stalePatient->id]);
        $this->assertDatabaseMissing('disease_cases', ['id' => $staleCase->id]);
        $this->assertDatabaseMissing('patients', ['id' => $strayPatient->id]);
        $this->assertDatabaseMissing('disease_cases', ['id' => $strayCase->id]);
        $this->assertDatabaseHas('patients', ['id' => $manualPatient->id]);
        $this->assertDatabaseHas('disease_cases', ['id' => $manualCase->id]);
        $this->assertEquals($manualPatientBefore, (array) DB::table('patients')->where('id', $manualPatient->id)->first());
        $this->assertEquals($manualCaseBefore, (array) DB::table('disease_cases')->where('id', $manualCase->id)->first());

        $convergedPatient = Patient::query()
            ->where('kod_melli', DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX.'0001')
            ->first();
        $this->assertNotNull($convergedPatient);
        $this->assertNotSame($stalePatient->id, $convergedPatient->id);
        $this->assertSame('بیمار نمونه', $convergedPatient->first_name);

        $staffIdsBefore = DB::table('users')
            ->where('n_code', 'like', DemoDiseaseDataSeeder::STAFF_N_CODE_PREFIX.'%')
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $this->assertNotEmpty($staffIdsBefore);

        // A second stale row introduced after convergence must disappear too,
        // while the reserved synthetic distribution and staff identities stay.
        $lateStalePatient = Patient::factory()->create([
            'kod_melli' => DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX.'0000',
            'first_name' => 'متأخر',
            'last_name' => 'قدیمی',
        ]);
        $lateStaleCase = DiseaseCase::factory()->create([
            'patient_id' => $lateStalePatient->id,
            'disease_id' => $disease->id,
            'unit_id' => $eligibleUnitId,
            'subject_unit_id' => $eligibleUnitId,
            'diagnosed_at' => '2026-03-15',
            'recorded_at' => '2026-03-16',
            'fields' => [],
        ]);

        $this->seed(DemoDiseaseDataSeeder::class);

        $this->assertDatabaseMissing('patients', ['id' => $lateStalePatient->id]);
        $this->assertDatabaseMissing('disease_cases', ['id' => $lateStaleCase->id]);
        $this->assertSame(
            $staffIdsBefore,
            DB::table('users')
                ->where('n_code', 'like', DemoDiseaseDataSeeder::STAFF_N_CODE_PREFIX.'%')
                ->orderBy('id')
                ->pluck('id')
                ->all()
        );
        $this->assertDatabaseHas('patients', ['id' => $manualPatient->id]);
        $this->assertDatabaseHas('disease_cases', ['id' => $manualCase->id]);
    }

    public function test_plan_scaling_keeps_the_reserved_patient_namespace_within_capacity(): void
    {
        $plan = [];

        for ($index = 0; $index < 2500; $index++) {
            $counts = [];

            for ($diseaseId = 1; $diseaseId <= 5; $diseaseId++) {
                $counts[$diseaseId] = 10;
            }

            $plan[] = [
                'unit_id' => $index + 1,
                'month_index' => 0,
                'counts' => $counts,
                'pool_size' => 10,
            ];
        }

        $method = new \ReflectionMethod(DemoDiseaseDataSeeder::class, 'scalePlanToCapacity');
        /** @var list<array{unit_id: int, month_index: int, counts: array<int, int>, pool_size: int}> $scaled */
        $scaled = $method->invoke(new DemoDiseaseDataSeeder, $plan);

        $poolSize = array_sum(array_map(static fn (array $entry): int => (int) $entry['pool_size'], $scaled));
        $this->assertLessThanOrEqual(DemoDiseaseDataSeeder::PATIENT_NAMESPACE_CAPACITY, $poolSize);

        foreach ($scaled as $entry) {
            foreach ($entry['counts'] as $count) {
                $this->assertTrue($count === 0 || $count >= DemoDiseaseDataSeeder::MIN_CELL);
            }

            $this->assertSame($entry['counts'] === [] ? 0 : max($entry['counts']), $entry['pool_size']);
        }
    }

    /**
     * Reserved-namespace patient content without volatile ids/timestamps.
     *
     * @return list<array<string, mixed>>
     */
    private function syntheticPatientSnapshot(): array
    {
        return DB::table('patients')
            ->where('kod_melli', 'like', DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX.'%')
            ->orderBy('kod_melli')
            ->get(['kod_melli', 'first_name', 'last_name', 'birth_date', 'gender'])
            ->map(fn ($row): array => (array) $row)
            ->all();
    }

    /**
     * Reserved-namespace case content without volatile ids/timestamps.
     *
     * @return list<array<string, mixed>>
     */
    private function syntheticCaseSnapshot(): array
    {
        return DB::table('disease_cases as cases')
            ->join('patients', 'patients.id', '=', 'cases.patient_id')
            ->where('patients.kod_melli', 'like', DemoDiseaseDataSeeder::RESERVED_N_CODE_PREFIX.'%')
            ->orderBy('patients.kod_melli')
            ->orderBy('cases.disease_id')
            ->orderBy('cases.diagnosed_at')
            ->get([
                'patients.kod_melli',
                'cases.disease_id',
                'cases.unit_id',
                'cases.subject_unit_id',
                'cases.recorded_by_user_id',
                'cases.diagnosed_at',
                'cases.recorded_at',
                'cases.fields',
            ])
            ->map(static function ($row): array {
                $data = (array) $row;
                $data['fields'] = is_string($data['fields']) ? json_decode($data['fields'], true) : $data['fields'];

                return $data;
            })
            ->all();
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
