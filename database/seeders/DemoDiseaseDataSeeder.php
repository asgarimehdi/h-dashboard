<?php

namespace Database\Seeders;

use App\Models\Disease;
use App\Models\DiseaseCase;
use App\Models\DiseaseFieldDef;
use App\Models\Patient;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Support\BaseUnitTypes;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Morilog\Jalali\Jalalian;
use RuntimeException;

/**
 * Synthetic demo patients and disease cases for the disease map (#2422).
 *
 * Cases cover several geocoded base units in every region and every Jalali
 * month in the rolling map window. Each unit/month/disease cell receives at
 * least five synthetic cases, making the demo map visibly populated.
 *
 * Locations come from real seeded unit coordinates; no patient coordinates
 * are fabricated. The map endpoints remain aggregate-only.
 *
 * This seeder is disabled in production and idempotent. Stable synthetic keys
 * ensure repeated runs do not duplicate rows or update real patient records.
 */
class DemoDiseaseDataSeeder extends Seeder
{
    /** Reserved synthetic patient national-code namespace (10 digits total). */
    public const RESERVED_N_CODE_PREFIX = '999901';

    /** Reserved synthetic staff national-code namespace (10 digits total). */
    public const STAFF_N_CODE_PREFIX = '999902';

    /** Unit type IDs from UnitTypeSeeder: health bases (attached and non-attached). */
    public const HEALTH_BASE_TYPE_IDS = [8, 10];

    /** Unit type ID from UnitTypeSeeder: health house. */
    public const HEALTH_HOUSE_TYPE_ID = 9;

    /** Number of geocoded base units selected from each region. */
    public const UNITS_PER_REGION = 4;

    /** Number of synthetic patients per unit and Jalali month. */
    public const PATIENTS_PER_UNIT_MONTH = 5;

    /** Number of Jalali months covered by the disease-map demo data. */
    public const MONTH_WINDOW = 10;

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

        // Sample a few real, geocoded base units from every region. Container
        // units, inactive units and units without coordinates are excluded.
        $units = Unit::query()
            ->whereIn('unit_type_id', [
                ...self::HEALTH_BASE_TYPE_IDS,
                self::HEALTH_HOUSE_TYPE_ID,
            ])
            ->where('is_active', true)
            ->whereNotNull('lat')
            ->whereNotNull('lng')
            ->whereNotNull('region_id')
            ->orderBy('id')
            ->get()
            ->groupBy('region_id')
            ->flatMap(function (Collection $regionUnits) {
                // Prefer an even mix in each region: two health houses and
                // two health bases (attached/non-attached). If one category
                // is scarce, fill remaining slots from the other category.
                $houses = $regionUnits
                    ->where('unit_type_id', self::HEALTH_HOUSE_TYPE_ID)
                    ->take(intdiv(self::UNITS_PER_REGION, 2));
                $healthBases = $regionUnits
                    ->whereIn('unit_type_id', self::HEALTH_BASE_TYPE_IDS)
                    ->take(intdiv(self::UNITS_PER_REGION, 2));
                $selected = $houses->concat($healthBases);
                $remaining = self::UNITS_PER_REGION - $selected->count();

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
            ->values();

        if ($diseases->isEmpty() || $units->isEmpty()) {
            return;
        }

        $months = $this->mapMonths();

        DB::transaction(function () use ($diseases, $units, $months): void {
            $staffByUnit = $this->seedUnitUsers($units);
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
                                    'recorded_by_user_id' => $staffByUnit[$unit->id],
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
     * Create one synthetic staff identity for each selected health point.
     *
     * The Person row is the HR identity required by the users.n_code FK;
     * UserUnit membership and the primary unit are written through the
     * sanctioned User model API. Passwords are random and intentionally
     * undisclosed because these are seed-only demo identities.
     *
     * @param  Collection<int, Unit>  $units
     * @return array<int, int> unit ID => user ID
     */
    private function seedUnitUsers(Collection $units): array
    {
        $referencePerson = Person::query()->orderBy('id')->first();

        if (! $referencePerson) {
            throw new RuntimeException('DemoDiseaseDataSeeder requires the reference Person rows to be seeded first.');
        }

        $usersByUnit = [];

        foreach ($units as $unit) {
            $nCode = self::STAFF_N_CODE_PREFIX.str_pad((string) $unit->getKey(), 4, '0', STR_PAD_LEFT);

            $person = Person::query()->firstOrCreate(
                ['n_code' => $nCode],
                [
                    'f_name' => 'کاربر نمونه',
                    'l_name' => 'واحد '.$unit->getKey(),
                    't_id' => $referencePerson->t_id,
                    'e_id' => $referencePerson->e_id,
                    's_id' => $referencePerson->s_id,
                    'r_id' => $referencePerson->r_id,
                    'u_id' => $unit->getKey(),
                ]
            );

            // A stable identity is paired with a one-time random password.
            // Re-seeding never resets an existing account's password.
            $user = User::query()->firstOrCreate(
                ['n_code' => $person->n_code],
                ['password' => Str::random(64)]
            );

            $user->setPrimaryUnit((int) $unit->getKey());

            if (\Spatie\Permission\Models\Role::query()
                ->where('name', 'user')
                ->where('guard_name', 'web')
                ->exists()
                && ! $user->hasRole('user')) {
                $user->assignRole('user');
            }

            $usersByUnit[(int) $unit->getKey()] = (int) $user->getKey();
        }

        return $usersByUnit;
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
            $availableDays = min($monthDays, (int) $start->diffInDays($today) + 1);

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
