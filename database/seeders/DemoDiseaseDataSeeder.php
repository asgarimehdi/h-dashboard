<?php

namespace Database\\Seeders;

use App\\Models\\Disease;
use App\\Models\\DiseaseCase;
use App\\Models\\DiseaseFieldDef;
use App\\Models\\Patient;
use App\\Models\\Unit;
use App\\Support\\BaseUnitTypes;
use Carbon\\Carbon;
use Illuminate\\Database\\Eloquent\\Collection;
use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\DB;
use Morilog\\Jalali\\Jalalian;
use RuntimeException;

/**
 * Synthetic demo patients and disease cases for the disease map (#2422).
 *
 * Demo cases are attached only to active, geocoded base units. The sample
 * deliberately covers several units in every region and every Jalali month
 * in the rolling ten-month map window, so each unit/month/disease cell has
 * enough observations to make the map useful during a presentation.
 *
 * Patients use a dedicated synthetic national-code namespace. No patient
 * coordinates are fabricated: map locations come from the real seeded unit
 * coordinates, and map endpoints remain aggregate-only.
 *
 * This seeder is disabled in production and idempotent. It creates rows with
 * stable synthetic keys and never updates existing patient or case records.
 */
class DemoDiseaseDataSeeder extends Seeder
{
    /** Reserved synthetic national-code namespace (10 digits total). */
    public const RESERVED_N_CODE_PREFIX = '999901';

    /** Number of geocoded base units selected from each region. */
    public const UNITS_PER_REGION = 4;

    /** Number of synthetic patients per unit and Jalali month. */
    public const PATIENTS_PER_UNIT_MONTH = 5;

    /** Number of Jalali months covered by the disease-map demo data. */
    public const MONTH_WINDOW = 10;

    /**
     * Demo health data has no business in production (#2422).
     * The guard is repeated here even though DatabaseSeeder also checks it.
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

        // Select a small, geographically distributed sample. Container units,
        // inactive units, and units without real coordinates are excluded.
        $units = Unit::query()
            ->whereIn('unit_type_id', BaseUnitTypes::IDS)
            ->where('is_active', true)
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->whereNotNull('region_id')
            ->orderBy('id')
            ->get()
            ->groupBy('region_id')
            ->flatMap(fn (Collection $regionUnits) => $regionUnits->take(self::UNITS_PER_REGION))
            ->values();

        if ($diseases->isEmpty() || $units->isEmpty()) {
            return;
        }

        $months = $this->mapMonths();

        DB::transaction(function () use ($diseases, $units, $months): void {
            $patientIndex = 0;

            foreach ($units as $unit) {
                foreach ($months as $month) {
                    for ($slot = 0; $slot < self::PATIENTS_PER_UNIT_MONTH; $slot++) {
                        $patientIndex++;
                        $nationalCode = self::RESERVED_N_CODE_PREFIX
                            .str_pad((string) $patientIndex, 4, '0', STR_PAD_LEFT);

                        $patient = Patient::query()->firstOrCreate(
                            ['kod_melli' => $nationalCode],
                            [
                                'first_name' => 'بیمار نمونه',
                                'last_name' => 'نقشه '.str_pad((string) $patientIndex, 4, '0', STR_PAD_LEFT),
                                'birth_date' => Carbon::create(1960, 1, 1)
                                    ->addDays((($patientIndex - 1) * 137) % 16000)
                                    ->toDateString(),
                                'gender' => $patientIndex % 2 === 0 ? 'female' : 'male',
                            ]
                        );

                        $dayOffset = min(
                            $month['available_days'] - 1,
                            intdiv($slot * $month['available_days'], self::PATIENTS_PER_UNIT_MONTH)
                        );
                        $diagnosedAt = $month['start']->copy()->addDays($dayOffset)->toDateString();

                        foreach ($diseases as $diseaseIndex => $disease) {
                            $seed = ($patientIndex * $diseases->count()) + $diseaseIndex;

                            DiseaseCase::query()->firstOrCreate(
                                [
                                    'patient_id' => $patient->id,
                                    'disease_id' => $disease->id,
                                ],
                                [
                                    'unit_id' => $unit->id,
                                    'subject_unit_id' => $unit->id,
                                    'diagnosed_at' => $diagnosedAt,
                                    'recorded_at' => $diagnosedAt,
                                    'fields' => $this->fieldsFor($disease, $seed),
                                ]
                            );
                        }
                    }
                }
            }
        });
    }

    /**
     * Rolling Jalali month window ending in the current month.
     *
     * @return list<array{start: Carbon, available_days: int}>
     */
    private function mapMonths(): array
    {
        $today = Carbon::today();
        $current = Jalalian::fromCarbon($today);
        $year = (int) $current->getYear();
        $month = (int) $current->getMonth();
        $months = [];

        for ($index = 0; $index < self::MONTH_WINDOW; $index++) {
            $jalaliMonth = new Jalalian($year, $month, 1);
            $start = Carbon::instance($jalaliMonth->toCarbon())->startOfDay();
            $monthDays = (int) $jalaliMonth->getMonthDays();
            $availableDays = min($monthDays, $start->diffInDays($today) + 1);

            $months[] = [
                'start' => $start,
                'available_days' => max(1, $availableDays),
            ];

            $month--;

            if ($month < 1) {
                $month = 12;
                $year--;
            }
        }

        return array_reverse($months);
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
