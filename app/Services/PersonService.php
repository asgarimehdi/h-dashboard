<?php

namespace App\Services;

use App\Models\Hardware;
use App\Models\Person;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * #1896: the single write path for a person update that may transfer units.
 *
 * `persons.u_id` and the linked user's `user_units.is_primary` are one
 * invariant: after a transfer both point at the new unit, and both writes
 * commit or roll back together. The API controller did a bare
 * `$person->update()`, so `primaryUnit()` kept the old unit and
 * `TodoController`'s fallback put new todos there.
 *
 * No-op contract: when the payload does not change `u_id` (absent or equal),
 * nothing is written to `user_units` and no access cache is invalidated.
 */
final class PersonService
{
    /**
     * #2400: the pre-lock scope check is only a snapshot. Re-read the person
     * under `FOR UPDATE`, re-check the current and destination units against
     * the caller's scope, and write the locked row. The `persons` row lock is
     * taken before `setPrimaryUnit()` locks the linked `users` row, preserving
     * the persons -> users order shared with delete().
     *
     * @param  array<string, mixed>  $attributes  validated person attributes
     * @param  list<int>  $accessibleUnitIds
     */
    public function update(Person $person, array $attributes, array $accessibleUnitIds): PersonUpdateOutcome
    {
        $outcome = PersonUpdateOutcome::Deleted;
        $locked = null;

        DB::transaction(function () use ($person, $attributes, $accessibleUnitIds, &$outcome, &$locked): void {
            $locked = Person::query()
                ->whereKey($person->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                $outcome = PersonUpdateOutcome::Deleted;

                return;
            }

            $accessible = array_map('intval', $accessibleUnitIds);

            if (! in_array((int) $locked->u_id, $accessible, true)) {
                $outcome = PersonUpdateOutcome::OutOfScope;

                return;
            }

            // #959: the controller compares n_code with the route-bound model.
            // If a concurrent writer changed it before this lock, the row's
            // n_code must still reach the same 422 refusal — never let the
            // echoed old value overwrite the new one.
            if ((string) $locked->n_code !== (string) $person->n_code) {
                $outcome = PersonUpdateOutcome::NCodeChanged;

                return;
            }

            if (array_key_exists('u_id', $attributes)
                && $attributes['u_id'] !== null
                && ! in_array((int) $attributes['u_id'], $accessible, true)) {
                $outcome = PersonUpdateOutcome::DestinationOutOfScope;

                return;
            }

            $locked->update($attributes);

            if ($locked->wasChanged('u_id')) {
                // setPrimaryUnit() keeps the one-primary invariant (#1803); its
                // own transaction nests as a savepoint here.
                $locked->user?->setPrimaryUnit((int) $locked->u_id);
            }

            $outcome = PersonUpdateOutcome::Updated;
        });

        if ($outcome !== PersonUpdateOutcome::Updated || $locked === null) {
            return $outcome;
        }

        // Issue #1277 (see users/index.blade.php): AFTER commit. Person::saved
        // bumps `unit_hierarchy` inside the transaction, so a concurrent reader
        // can cache the pre-commit pivot under the new version; this second bump
        // makes that entry unreachable.
        if ($locked->wasChanged('u_id') && ($user = $locked->user)) {
            app(AccessService::class)->clearCache($user);
        }

        return $outcome;
    }

    /**
     * #2274 (audit #2266 F-03): the single locked person-delete path.
     *
     * The hardware guard and the delete used to be separate statements with no
     * transaction or lock, so a concurrent hardware create/update could commit
     * on `n_code` between them and leave an orphan hardware row (invisible to
     * every scope because scope derives from `persons.u_id`). Both that writer
     * (`HardwareWriteService`) and this delete serialize on the person row's
     * `FOR UPDATE` lock. Existence of hardware and linked users, plus the
     * organizational scope, are re-checked while the lock is held.
     *
     * @param  list<int>  $accessibleUnitIds
     */
    public function delete(Person $person, array $accessibleUnitIds): PersonDeletionOutcome
    {
        return DB::transaction(function () use ($person, $accessibleUnitIds): PersonDeletionOutcome {
            $locked = Person::query()
                ->whereKey($person->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return PersonDeletionOutcome::Deleted;
            }

            $accessible = array_map('intval', $accessibleUnitIds);

            if (! in_array((int) $locked->u_id, $accessible, true)) {
                return PersonDeletionOutcome::OutOfScope;
            }

            if (Hardware::query()->where('n_code', $locked->n_code)->exists()) {
                return PersonDeletionOutcome::HardwareExists;
            }

            if (User::withTrashed()->where('n_code', $locked->n_code)->exists()) {
                return PersonDeletionOutcome::UserLinked;
            }

            $locked->delete();

            return PersonDeletionOutcome::Deleted;
        });
    }
}
