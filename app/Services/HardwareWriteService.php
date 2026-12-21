<?php

namespace App\Services;

use App\Exceptions\HardwareWriteException;
use App\Models\Hardware;
use App\Models\Person;
use Illuminate\Support\Facades\DB;

/**
 * #2274 (audit #2266 F-03): the serialized hardware create/update write path.
 * #2419: single delete joins the same lock-and-recheck path.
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
     * #2419: the serialized hardware delete path.
     *
     * `destroy()` used to check scope from a snapshot and then delete with no
     * transaction at all. A person transfer or hardware re-point committed
     * between that check and the DELETE could therefore remove a record that
     * had just left the caller's scope. Locking the hardware row and then the
     * current owner re-checks scope under the same locks `update()` uses, and
     * runs the observer's `deleted` audit row in the same transaction.
     *
     * @param  list<int>  $accessibleUnitIds
     */
    public function delete(Hardware $hardware, array $accessibleUnitIds): void
    {
        DB::transaction(function () use ($hardware, $accessibleUnitIds): void {
            $lockedHardware = Hardware::query()
                ->whereKey($hardware->getKey())
                ->lockForUpdate()
                ->first();

            if ($lockedHardware === null) {
                throw HardwareWriteException::hardwareMissing();
            }

            $currentNCode = (string) $lockedHardware->n_code;

            $this->lockAccessiblePersons([$currentNCode], $accessibleUnitIds, $currentNCode);

            $lockedHardware->delete();
        });
    }

    /**
     * Lock the person row for `$nCode` FOR UPDATE and re-check existence and
     * organizational scope. Must be called inside a transaction. Shared by
     * every direct writer of `hardwares.n_code` (audit rollback/restore and
     * bulk import as well as create/update) so all of them serialize with
     * `PersonService::delete()`.
     *
     * @param  list<int>  $accessibleUnitIds
     */
    public function lockAccessiblePerson(string $nCode, array $accessibleUnitIds): Person
    {
        $person = Person::query()
            ->where('n_code', $nCode)
            ->lockForUpdate()
            ->first();

        if ($person === null) {
            throw HardwareWriteException::personMissing();
        }

        if (! in_array((int) $person->u_id, array_map('intval', $accessibleUnitIds), true)) {
            throw HardwareWriteException::personOutOfScope();
        }

        return $person;
    }

    /**
     * #2331: pre-lock the existing person rows referenced by a bulk write
     * WITHOUT re-checking existence/scope.
     *
     * Used before the importer's matching-table lock so the global lock order
     * matches `create()`/`update()` (row lock first, then DML/table lock).
     * `lockAccessiblePersons()` still runs before the flush and re-validates
     * existence and scope under these same locks, so its error path is
     * unchanged.
     *
     * @param  list<string>  $nCodes
     */
    public function lockPersonRows(array $nCodes): void
    {
        $nCodes = $this->normalizeNCodes($nCodes);

        if ($nCodes === []) {
            return;
        }

        Person::query()
            ->whereIn('n_code', $nCodes)
            ->orderBy('n_code')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * Lock a batch of person rows in deterministic (sorted n_code) order and
     * re-check every one exists and is in scope. Must be called inside a
     * transaction. Used by the bulk importer, which writes many hardware rows
     * in one sheet-wide transaction.
     *
     * #2419: when `$currentNCode` is given, failures for that row carry
     * `forCurrentPerson: true` so the caller can answer "the hardware record
     * left my scope" instead of "the destination person is invalid". A blank
     * current n_code (no owner row to verify) fails closed instead of being
     * silently skipped by the empty-term filter.
     *
     * @param  list<string>  $nCodes
     * @param  list<int>  $accessibleUnitIds
     */
    public function lockAccessiblePersons(array $nCodes, array $accessibleUnitIds, ?string $currentNCode = null): void
    {
        $nCodes = $this->normalizeNCodes($nCodes);

        if ($currentNCode !== null && ! in_array($currentNCode, $nCodes, true)) {
            throw HardwareWriteException::personMissing(true);
        }

        if ($nCodes === []) {
            return;
        }

        $persons = Person::query()
            ->whereIn('n_code', $nCodes)
            ->orderBy('n_code')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (Person $person): string => (string) $person->n_code);

        $accessible = array_map('intval', $accessibleUnitIds);

        foreach ($nCodes as $nCode) {
            $person = $persons->get($nCode);
            $forCurrent = $currentNCode !== null && $nCode === $currentNCode;

            if ($person === null) {
                throw HardwareWriteException::personMissing($forCurrent);
            }

            if (! in_array((int) $person->u_id, $accessible, true)) {
                throw HardwareWriteException::personOutOfScope($forCurrent);
            }
        }
    }

    /**
     * @param  list<string>  $nCodes
     * @return list<string>
     */
    private function normalizeNCodes(array $nCodes): array
    {
        $nCodes = array_values(array_unique(array_filter(
            array_map('strval', $nCodes),
            static fn (string $nCode): bool => $nCode !== '',
        )));
        sort($nCodes);

        return $nCodes;
    }

    /**
     * Lock existing hardware rows FOR UPDATE in ascending id order.
     *
     * `update()` locks the hardware row before any person row; the bulk
     * importer does the same before taking person locks so the global lock
     * order stays uniform (hardware -> person sorted by n_code).
     *
     * @param  list<int>  $ids
     */
    public function lockHardwareRows(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        if ($ids === []) {
            return;
        }

        Hardware::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }
}
