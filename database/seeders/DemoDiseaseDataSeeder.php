<?php

namespace Database\Seeders;

use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\DiseaseFieldDef;
use App\Models\Patient;
use App\Models\Unit;
use App\Support\BaseUnitTypes;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Synthetic demo patients and disease cases for the disease map (#2422).
 *
 * Everything created here is fabricated sample data, not real people:
 * patients use the reserved `999900` national-code namespace and no patient
 * location is invented — cases inherit the coordinates/region of a seeded,
 * active base unit. The map endpoints stay aggregate-only.
 *
 * Runs only outside production (`isAllowed()` is fail-closed to local,
 * testing and development) and is idempotent: patients are looked up by the
 * fixed national-code key and cases by `(patient_id, disease_id)`, so a
 * repeated `db:seed` adds no duplicates and never edits manual/real rows.
 */
class DemoDiseaseDataSeeder extends Seeder
{
    /** Reserved synthetic national-code namespace (10 digits total). */
    public const RESERVED_N_CODE_PREFIX = '999900';

    public const PATIENT_COUNT = 120;

    public const CASE_COUNT = 180;

    /**
     * Demo health data has no business in production (#2422, following the
     * #2322 guarded-seeder pattern). The decision intentionally lives here and
     * not at the call site; DatabaseSeeder asks before calling and run() still
     * refuses independently.
     */
    public static function isAllowed(): bool
    {
        return app()->environment(['local', 'testing', 'development']);
    }

    public function run(): void
    {
        if (! self::isAllowed()) {
            throw new RuntimeException(
                'DemoDiseaseDataSeeder is disabled in production: it seeds synthetic demo patients and disease cases. '
                .'اجرای DemoDiseaseDataSeeder در محیط production مسدود است (#2422).'
            );
        }

        $diseases = Disease::query()
            ->with('fieldDefs')
            ->where('is_active', true)
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        // Base units only, active, with real coordinates AND a county, so the
        // synthetic cases are visible in both unit-marker and region layers.
        $units = Unit::query()
            ->whereIn('unit_type_id', BaseUnitTypes::IDS)
            ->where('is_active', true)
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->whereNotNull('region_id')
            ->orderBy('id')
            ->get();

        if ($diseases->isEmpty() || $units->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($diseases, $units): void {
            $patients = $this->seedPatients();
            $this->seedCases($patients, $diseases, $units);
        });
    }

    /** @return list<Patient> */
    private function seedPatients(): array
    {
        $patients = [];

        for ($i = 1; $i <= self::PATIENT_COUNT; $i++) {
            $nCode = self::RESERVED_N_CODE_PREFIX.str_pad((string) $i, 4, '0', STR_PAD_LEFT);

            $patients[] = Patient::query()->firstOrCreate(
                ['kod_melli' => $nCode],
                [
                    'first_name' => 'بیمار نمونه',
                    'last_name' => 'ساختگی '.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                    'birth_date' => Carbon::create(1960, 1, 1)
                        ->addDays((($i - 1) * 137) % 16000)
                        ->toDateString(),
                    'gender' => $i % 2 === 0 ? 'female' : 'male',
                ]
            );
        }

        return $patients;
    }

    /**
     * @param  list<Patient>  $patients
     * @param  Collection<int, Disease>  $diseases
     * @param  Collection<int, Unit>  $units
     */
    private function seedCases(array $patients, Collection $diseases, Collection $units): void
    {
        $diseaseCount = $diseases->count();
        $unitCount = $units->count();
        $patientsWithTwoCases = self::CASE_COUNT - self::PATIENT_COUNT;
        $caseIndex = 0;
        $today = Carbon::today();

        foreach ($patients as $patientIndex => $patient) {
            if ($caseIndex >= self::CASE_COUNT) {
                break;
            }

            $casesForPatient = $patientIndex < $patientsWithTwoCases ? 2 : 1;

            for ($slot = 0; $slot < $casesForPatient && $caseIndex < self::CASE_COUNT; $slot++) {
                $disease = $diseases[$caseIndex % $diseaseCount];
                $unit = $units[$caseIndex % $unitCount];

                $diagnosedAt = $today->copy()->subDays(5 + (($caseIndex * 2) % 350));
                $recordedAt = $diagnosedAt->copy()->addDays(1 + ($caseIndex % 4));

                DiseaseCase::query()->firstOrCreate(
                    [
                        'patient_id' => $patient->id,
                        'disease_id' => $disease->id,
                    ],
                    [
                        'unit_id' => $unit->id,
                        'subject_unit_id' => $unit->id,
                        'diagnosed_at' => $diagnosedAt->toDateString(),
                        'recorded_at' => $recordedAt->toDateString(),
                        'fields' => $this->fieldsFor($disease, $caseIndex),
                    ]
                );

                $caseIndex++;
            }
        }
    }

    /**
     * Dynamic field payload matching the disease's active definitions.
     *
     * @return array<string, mixed>
     */
    private function fieldsFor(Disease $disease, int $seed): array
    {
        $fields = [];
        $defs = $disease->fieldDefs
            ->where('is_active', true)
            ->sortBy('sort')
            ->values();

        foreach ($defs as $index => $def) {
            $value = $this->valueFor($def, $seed + $index);

            if ($value !== null) {
                $fields[$def->field_key] = $value;
            }
        }

        return $fields;
    }

    private function valueFor(DiseaseFieldDef $def, int $seed): mixed
    {
        return match ($def->type) {
            'number' => $this->numberFor($def->field_key, $seed),
            'select' => $this->selectOption($def, $seed),
            'date' => Carbon::create(2025, 1, 1)->addDays($seed % 365)->toDateString(),
            'text' => 'متن ساختگی نمونه شماره '.($seed + 1),
            default => null,
        };
    }

    private function numberFor(string $fieldKey, int $seed): int
    {
        return match ($fieldKey) {
            'sys' => 110 + ($seed % 50),
            'dia' => 70 + ($seed % 30),
            'hb' => 9 + ($seed % 7),
            'fbs' => 90 + ($seed % 120),
            'cd4' => 200 + ($seed % 800),
            default => 10 + ($seed % 90),
        };
    }

    private function selectOption(DiseaseFieldDef $def, int $seed): ?string
    {
        $options = $def->options ?? [];

        if ($options === []) {
            return null;
        }

        return $options[$seed % count($options)];
    }
}
