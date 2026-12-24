<?php

namespace Database\Seeders;

use App\Models\Disease;
use App\Models\DiseaseFieldDef;
use App\Models\Patient;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Morilog\Jalali\Jalalian;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * Synthetic demo patients and disease cases for the disease map (#2422, #2444).
 *
 * Each unit/month/disease cell gets a deterministic, hash-driven count with
 * spatial clusters, disease-specific intensity/pattern and a per-disease
 * temporal wave. Positive cells are always at least five cases (so small-cell
 * suppression does not grey out aggregates); sparse and zero cells are
 * intentional. The hash seed is fixed and no global RNG state is used.
 *
 * Locations come from real seeded unit coordinates; no patient coordinates
 * are fabricated. The map endpoints remain aggregate-only.
 *
 * This seeder is disabled in production and idempotent: every run converges
 * only the reserved synthetic namespace (kod_melli prefix 999901) to the
 * deterministic plan, deleting stale synthetic rows inside the transaction
 * while leaving manual/real records and staff identities untouched.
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

    /** Number of Jalali months covered by the disease-map demo data. */
    public const MONTH_WINDOW = 10;

    /** Fixed deterministic seed for the synthetic distribution (#2444). */
    public const DISTRIBUTION_SEED = 2444;

    /** Small-cell threshold: positive demo cells are always at least this (#2444). */
    public const MIN_CELL = 5;

    /** Upper bound for a single unit/month/disease demo cell (#2444). */
    public const MAX_CELL = 60;

    /** Reserved synthetic patient namespace capacity (prefix + four digits). */
    public const PATIENT_NAMESPACE_CAPACITY = 9999;

    /** Raw cell-count scale before spatial/temporal weighting. */
    private const CELL_SCALE = 12.0;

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
        $plan = $this->buildPlan($units, $diseases, $months);

        DB::transaction(function () use ($diseases, $units, $months, $plan): void {
            $staffByUnit = $this->seedUnitUsers($units);

            // Converge only our reserved synthetic namespace: stale uniform
            // demo rows are replaced, while manual/real records and staff
            // identities are never deleted.
            $this->deleteSyntheticPatients();

            $now = now()->toDateTimeString();
            $patientIndex = 0;
            $patientRows = [];
            $casePlans = [];
            $diseaseCount = $diseases->count();

            foreach ($plan as $entry) {
                $unitId = (int) $entry['unit_id'];
                $monthIndex = (int) $entry['month_index'];
                $poolSize = (int) $entry['pool_size'];

                if ($poolSize <= 0) {
                    continue;
                }

                $month = $months[$monthIndex];
                $pool = [];

                for ($slot = 0; $slot < $poolSize; $slot++) {
                    $patientIndex++;

                    if ($patientIndex > self::PATIENT_NAMESPACE_CAPACITY) {
                        throw new RuntimeException(
                            'DemoDiseaseDataSeeder exceeded its reserved patient namespace capacity.'
                        );
                    }

                    $nationalCode = self::RESERVED_N_CODE_PREFIX
                        .str_pad((string) $patientIndex, 4, '0', STR_PAD_LEFT);
                    $dayOffset = min(
                        $month['available_days'] - 1,
                        intdiv($slot * $month['available_days'], max(1, $poolSize))
                    );

                    $pool[$slot] = [
                        'kod_melli' => $nationalCode,
                        'patient_index' => $patientIndex,
                        'diagnosed_at' => $month['start']->copy()->addDays($dayOffset)->toDateString(),
                    ];
                    $patientRows[] = [
                        'kod_melli' => $nationalCode,
                        'first_name' => 'بیمار نمونه',
                        'last_name' => 'نقشه '.str_pad((string) $patientIndex, 4, '0', STR_PAD_LEFT),
                        'birth_date' => Carbon::create(1960, 1, 1)
                            ->addDays((($patientIndex - 1) * 137) % 16000)
                            ->toDateString(),
                        'gender' => $patientIndex % 2 === 0 ? 'female' : 'male',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach ($diseases as $diseaseIndex => $disease) {
                    $diseaseId = (int) $disease->getKey();
                    $count = (int) ($entry['counts'][$diseaseId] ?? 0);

                    if ($count <= 0) {
                        continue;
                    }

                    // Rotate each disease's subset through the shared patient
                    // pool so diseases are not nested copies of one another.
                    $offset = $this->hashInt("assign:{$diseaseId}:{$unitId}:{$monthIndex}", $poolSize);

                    for ($assigned = 0; $assigned < $count; $assigned++) {
                        $slot = ($offset + $assigned) % $poolSize;
                        $patient = $pool[$slot];
                        $seed = ($patient['patient_index'] * $diseaseCount) + $diseaseIndex;

                        $casePlans[] = [
                            'kod_melli' => $patient['kod_melli'],
                            'disease_id' => $diseaseId,
                            'unit_id' => $unitId,
                            'subject_unit_id' => $unitId,
                            'recorded_by_user_id' => $staffByUnit[$unitId],
                            'diagnosed_at' => $patient['diagnosed_at'],
                            'recorded_at' => $patient['diagnosed_at'],
                            'fields' => json_encode($this->fieldsFor($disease, $seed)),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
            }

            // Batch the inserts so a dense demo dataset does not pay one
            // SELECT+INSERT round trip per synthetic patient/case.
            foreach (array_chunk($patientRows, 500) as $chunk) {
                DB::table('patients')->insertOrIgnore($chunk);
            }

            $nationalCodes = array_column($patientRows, 'kod_melli');
            $patientIds = Patient::query()
                ->whereIn('kod_melli', $nationalCodes)
                ->pluck('id', 'kod_melli')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $caseBatch = [];

            foreach ($casePlans as $casePlan) {
                $patientId = $patientIds[$casePlan['kod_melli']] ?? null;

                if ($patientId === null) {
                    continue;
                }

                unset($casePlan['kod_melli']);
                $casePlan['patient_id'] = $patientId;
                $caseBatch[] = $casePlan;

                if (count($caseBatch) >= 500) {
                    DB::table('disease_cases')->insertOrIgnore($caseBatch);
                    $caseBatch = [];
                }
            }

            if ($caseBatch !== []) {
                DB::table('disease_cases')->insertOrIgnore($caseBatch);
            }
        });

        // Bulk inserts bypass the Eloquent `created` hooks that invalidate the
        // disease-map cache; bump the namespace once for the whole seed.
        app(CacheInvalidationServiceInterface::class)->increment('disease_maps');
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

            if (Role::query()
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
     * Build the deterministic unit/month/disease count plan and clamp it to
     * the reserved patient namespace capacity.
     *
     * @param  Collection<int, Unit>  $units
     * @param  Collection<int, Disease>  $diseases
     * @param  list<array{start: Carbon, available_days: int}>  $months
     * @return list<array{unit_id: int, month_index: int, counts: array<int, int>, pool_size: int}>
     */
    private function buildPlan(Collection $units, Collection $diseases, array $months): array
    {
        $plan = [];

        foreach ($units as $unit) {
            $unitId = (int) $unit->getKey();

            foreach (array_keys($months) as $monthIndex) {
                $counts = [];

                foreach ($diseases as $diseaseIndex => $disease) {
                    $counts[(int) $disease->getKey()] = $this->cellCount(
                        $disease,
                        (int) $diseaseIndex,
                        $unit,
                        (int) $monthIndex
                    );
                }

                $plan[] = [
                    'unit_id' => $unitId,
                    'month_index' => (int) $monthIndex,
                    'counts' => $counts,
                    'pool_size' => $counts === [] ? 0 : max($counts),
                ];
            }
        }

        return $this->scalePlanToCapacity($plan);
    }

    /**
     * Deterministic cell count for one unit/month/disease cell (#2444):
     * hash-driven spatial clusters (hotspot/medium/sparse/zero zones), a
     * per-disease base intensity, spatial pattern and temporal wave.
     */
    private function cellCount(Disease $disease, int $diseaseIndex, Unit $unit, int $monthIndex): int
    {
        $diseaseId = (int) $disease->getKey();
        $unitId = (int) $unit->getKey();
        $regionId = (int) $unit->region_id;

        $regionRoll = $this->hashFraction("region-zone:{$diseaseId}:{$regionId}");
        $regionFactor = match (true) {
            $regionRoll < 0.22 => 1.45,
            $regionRoll < 0.57 => 1.0,
            $regionRoll < 0.82 => 0.62,
            default => 0.22,
        };

        $unitFactor = 0.55 + 0.95 * $this->hashFraction("unit-factor:{$diseaseId}:{$unitId}");
        $cellJitter = 0.78 + 0.44 * $this->hashFraction("cell-jitter:{$diseaseId}:{$unitId}:{$monthIndex}");
        $diseaseBase = 0.70 + 0.18 * ($diseaseIndex % 5) + 0.12 * $this->hashFraction("disease-base:{$diseaseId}");

        $peakMonth = ($diseaseIndex * 2 + $this->hashInt("disease-phase:{$diseaseId}", 2)) % self::MONTH_WINDOW;
        $sigma = 1.7 + 1.3 * $this->hashFraction("disease-sigma:{$diseaseId}");
        $trend = ($this->hashFraction("disease-trend:{$diseaseId}") - 0.5) * 0.36;

        $distance = $monthIndex - $peakMonth;
        $wave = 0.55 + 0.85 * exp(-($distance * $distance) / (2 * $sigma * $sigma));
        $midpoint = (self::MONTH_WINDOW - 1) / 2;
        $trendTerm = $trend * (($monthIndex - $midpoint) / $midpoint);
        $wave = max(0.25, $wave + $trendTerm);

        $raw = self::CELL_SCALE
            * $diseaseBase
            * $regionFactor
            * $unitFactor
            * $wave
            * $cellJitter;

        if ($raw < self::MIN_CELL) {
            return 0;
        }

        return max(self::MIN_CELL, min(self::MAX_CELL, (int) round($raw)));
    }

    /**
     * Scale the plan down deterministically when the patient pool would
     * exceed the reserved four-digit namespace instead of overflowing codes.
     *
     * @param  list<array{unit_id: int, month_index: int, counts: array<int, int>, pool_size: int}>  $plan
     * @return list<array{unit_id: int, month_index: int, counts: array<int, int>, pool_size: int}>
     */
    private function scalePlanToCapacity(array $plan): array
    {
        $capacity = self::PATIENT_NAMESPACE_CAPACITY;
        $needed = $this->planPoolSize($plan);

        if ($needed <= $capacity) {
            return $plan;
        }

        $factor = $capacity / $needed;

        for ($attempt = 0; $attempt < 12; $attempt++) {
            foreach ($plan as &$entry) {
                foreach ($entry['counts'] as $diseaseId => $count) {
                    if ($count <= 0) {
                        continue;
                    }

                    $scaled = (int) floor($count * $factor);
                    $entry['counts'][$diseaseId] = max(self::MIN_CELL, min(self::MAX_CELL, $scaled));
                }

                $entry['pool_size'] = $entry['counts'] === [] ? 0 : max($entry['counts']);
            }
            unset($entry);

            $needed = $this->planPoolSize($plan);

            if ($needed <= $capacity) {
                return $plan;
            }

            $factor = $capacity / $needed;
        }

        // Deterministic last resort when every active cell is already at
        // MIN_CELL: keep only as many active unit-months as the namespace holds.
        foreach ($plan as &$entry) {
            foreach ($entry['counts'] as $diseaseId => $count) {
                if ($count > 0) {
                    $entry['counts'][$diseaseId] = self::MIN_CELL;
                }
            }

            $entry['pool_size'] = $entry['counts'] === [] ? 0 : max($entry['counts']);
        }
        unset($entry);

        $maxActiveRows = intdiv($capacity, self::MIN_CELL);
        $activeRows = 0;

        foreach ($plan as &$entry) {
            if ($entry['pool_size'] <= 0) {
                continue;
            }

            $activeRows++;

            if ($activeRows > $maxActiveRows) {
                foreach ($entry['counts'] as $diseaseId => $count) {
                    $entry['counts'][$diseaseId] = 0;
                }

                $entry['pool_size'] = 0;
            }
        }
        unset($entry);

        return $plan;
    }

    /**
     * @param  list<array{unit_id: int, month_index: int, counts: array<int, int>, pool_size: int}>  $plan
     */
    private function planPoolSize(array $plan): int
    {
        $total = 0;

        foreach ($plan as $entry) {
            $total += (int) $entry['pool_size'];
        }

        return $total;
    }

    /**
     * Remove only reserved-namespace synthetic patients (and their cases).
     * Manual/real patients and other records are untouched.
     */
    private function deleteSyntheticPatients(): void
    {
        $prefix = self::RESERVED_N_CODE_PREFIX.'%';
        $patientIds = DB::table('patients')
            ->where('kod_melli', 'like', $prefix)
            ->pluck('id')
            ->all();

        foreach (array_chunk($patientIds, 1000) as $chunk) {
            DB::table('disease_cases')->whereIn('patient_id', $chunk)->delete();
        }

        DB::table('patients')->where('kod_melli', 'like', $prefix)->delete();
    }

    /**
     * Stable hash-based pseudo-random fraction in [0, 1). No global RNG state.
     */
    private function hashFraction(string $key): float
    {
        $hash = hash('sha256', self::DISTRIBUTION_SEED.':'.$key);

        return hexdec(substr($hash, 0, 8)) / 4294967296.0;
    }

    private function hashInt(string $key, int $modulo): int
    {
        if ($modulo <= 1) {
            return 0;
        }

        return (int) floor($this->hashFraction($key) * $modulo);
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
