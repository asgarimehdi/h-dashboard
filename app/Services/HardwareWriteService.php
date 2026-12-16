<?php

namespace App\Services;

use App\Exceptions\HardwareWriteException;
use App\Models\Hardware;
use App\Models\Person;
use Illuminate\Support\Facades\DB;

/**
 * #2274 (audit #2266 F-03): the serialized hardware create/update write path.
 *
 * `hardwares.n_code` has no FK to `persons.n_code` and hardware scope is derived
 * from `persons.u_id`. Without serialization, a person delete could pass its
 * "no hardware" check while a concurrent hardware create/update committed a row
 * (or re-pointed one) at the deleted `n_code`, leaving an orphan row invisible
 * to every scope. Both sides therefore take a `FOR UPDATE` lock on the person
 * row(s): this service on create/update, and `PersonService::delete()` on
 * deletion. Existence and organizational scope are re-read while the lock is
 * held — the caller's earlier check is only a fast-path/validation layer.
 */
final class HardwareWriteService
{
    /**
     * @param  array<string, mixed>  $attributes  validated hardware attributes
     * @param  list<int>  $accessibleUnitIds
     */
    public function create(array $attributes, array $accessibleUnitIds): Hardware
    {
        return DB::transaction(function () use ($attributes, $accessibleUnitIds): Hardware {
            $person = $this->lockAccessiblePerson((string) $attributes['n_code'], $accessibleUnitIds);

            $attributes['n_code'] = $person->n_code;

            return Hardware::create($attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes  validated hardware attributes
     * @param  list<int>  $accessibleUnitIds
     */
    public function update(Hardware $hardware, array $attributes, array $accessibleUnitIds): Hardware
    {
        return DB::transaction(function () use ($hardware, $attributes, $accessibleUnitIds): Hardware {
            $lockedHardware = Hardware::query()
                ->whereKey($hardware->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedHardware === null) {
                throw HardwareWriteException::hardwareMissing();
            }

            $currentNCode = (string) $lockedHardware->n_code;
            $targetNCode = array_key_exists('n_code', $attributes) && $attributes['n_code'] !== null
                ? (string) $attributes['n_code']
                : $currentNCode;

            $nCodes = array_values(array_unique([$currentNCode, $targetNCode]));
            sort($nCodes);

            $accessible = array_map('intval', $accessibleUnitIds);

            foreach ($nCodes as $nCode) {
                $person = Person::query()
                    ->where('n_code', $nCode)
                    ->lockForUpdate()
                    ->first();

                $forCurrent = $nCode === $currentNCode;

                if ($person === null) {
                    throw HardwareWriteException::personMissing($forCurrent);
                }

                if (! in_array((int) $person->u_id, $accessible, true)) {
                    throw HardwareWriteException::personOutOfScope($forCurrent);
                }
            }

            $lockedHardware->update($attributes);

            return $lockedHardware;
        });
    }

    /**
     * @param  list<int>  $accessibleUnitIds
     */
    private function lockAccessiblePerson(string $nCode, array $accessibleUnitIds): Person
    {
        $person = Person::query()
            ->where('n_code', $nCode)
            ->lockForUpdate()
            ->first();

        if ($person === null) {
            throw HardwareWriteException::personMissing();
        }

        $accessible = array_map('intval', $accessibleUnitIds);

        if (! in_array((int) $person->u_id, $accessible, true)) {
            throw HardwareWriteException::personOutOfScope();
        }

        return $person;
    }
}
