<?php

namespace App\Support;

use App\Rules\StrictInteger;
use Illuminate\Support\Arr;

/**
 * Single source of truth for the person write rules (#1745).
 *
 * The API and the Livewire form write the same nine fields, but the rules were
 * duplicated and had drifted: the API validated eight and never validated
 * `phone`, so `Person::create($validated)` / `$person->update($validated)`
 * silently dropped a submitted phone behind a 201/200 that claimed success.
 *
 * Three deliberate asymmetries live here, not in the callers — do not "fix" them:
 *  - `n_code`: the web form validates `unique:persons,n_code,<editingId>` and
 *    then refuses a changed n_code separately (#959); the API `store()` uses a
 *    plain `unique` and checks the unit scope AFTER validation (#532). The API
 *    `update()` carries NO `n_code` rule at all — immutability is the #959
 *    check in the controller, and a `unique` rule there would 422 the normal
 *    full-payload PUT that echoes the unchanged value.
 *  - `required`: the web form always requires every field; the API `update()`
 *    uses `sometimes|required` so a partial PUT stays valid (`$required`).
 *  - `phone`: free text, `nullable|string|max:20` on both paths (#738), never
 *    `sometimes|required` — `null` must still clear it on update.
 *
 * Not covered on purpose: `birth_date`, `hire_date` and `status` are fillable
 * but neither write path validates or writes them (`status` comes from the
 * column default).
 *
 * `PersonImport` now uses `importRules()` (#1866): the same name/phone caps
 * plus `n_code` length, without `unique` and without the `exists` lookup
 * rules (the importer owns those, scope-filtered).
 */
class PersonRules
{
    /**
     * Rules for `Api\PersonController::store()` / `update()`.
     *
     * @param  bool  $required  true = store, false = update (sometimes|required, no n_code)
     * @return array<string, string|array<int, mixed>>
     */
    public static function apiRules(bool $required = true): array
    {
        if (! $required) {
            return self::commonRules(false);
        }

        return [
            'n_code' => 'required|string|size:10|unique:persons,n_code',
        ] + self::commonRules(true);
    }

    /**
     * Rules for the Livewire `savePerson()` method.
     *
     * Takes no accessible-unit ids: the person web path's `n_code` rule is a
     * global `unique` (not the scope-aware `exists` `HardwareRules::webRules()`
     * uses) and the unit scope is enforced by explicit checks after validation
     * (#805). Passing ids here would invite that behaviour to be swapped
     * silently — and `savePerson()` does not hold them at validation time.
     *
     * @param  int|null  $editingId  the record under edit, null on create
     * @return array<string, string|array<int, mixed>>
     */
    public static function webRules(?int $editingId = null): array
    {
        return [
            'n_code' => 'required|string|size:10|unique:persons,n_code,'.($editingId ?: 'NULL'),
        ] + self::commonRules(true);
    }

    /**
     * Per-row rules for `PersonImport` (#1866).
     *
     * Deliberately not `apiRules()`:
     *  - no `unique:persons,n_code` — the importer matches an existing person by
     *    n_code and updates it, so uniqueness would reject every legitimate update;
     *  - no `exists:` lookup rules — PersonImport validates each lookup id against
     *    its pre-loaded, scope-filtered tables and `parseLookupId()` already
     *    rejects non-integers (#1697), so an extra query per row would be N+1.
     *
     * The remaining caps are derived from `commonRules()`, so a future cap added
     * there reaches the import automatically. `n_code` is length-only on purpose:
     * the API and the web form enforce `size:10`, not `digits:10` and not a
     * checksum — see the ruling in #1866.
     *
     * @return array<string, string|array<int, mixed>>
     */
    public static function importRules(): array
    {
        return [
            'n_code' => 'required|string|size:10',
        ] + Arr::except(self::commonRules(true), ['t_id', 'e_id', 's_id', 'r_id', 'u_id']);
    }

    /**
     * @return array<string, string|array<int, mixed>>
     */
    private static function commonRules(bool $required): array
    {
        $prefix = $required ? 'required' : 'sometimes|required';
        $prefixRules = $required ? ['required'] : ['sometimes', 'required'];

        // #2192 + #2218: `integer` alone is not enough on a numeric FK — it
        // accepts `true` (`filter_var(true) === 1`), so the raw value reached
        // the verifier *and* the loose scope check. `StrictInteger` keeps the
        // 500-free 422 from #2192 while rejecting booleans before `exists`.
        $foreignId = static fn (string $table): array => ['bail', new StrictInteger, "exists:{$table},id"];

        return [
            'f_name' => $prefix.'|string|max:255',
            'l_name' => $prefix.'|string|max:255',
            't_id' => [...$prefixRules, ...$foreignId('tahsils')],
            'e_id' => [...$prefixRules, ...$foreignId('estekhdams')],
            's_id' => [...$prefixRules, ...$foreignId('semats')],
            'r_id' => [...$prefixRules, ...$foreignId('radifs')],
            'u_id' => [...$prefixRules, ...$foreignId('units')],
            // #738: free-text phone, optional, simple max length — no format
            // constraint (see the migration's docblock).
            'phone' => 'nullable|string|max:20',
        ];
    }
}
