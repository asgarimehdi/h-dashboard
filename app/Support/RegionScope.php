<?php

namespace App\Support;

use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Services\AccessService;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Issue #2111 — the ONE definition of "the regions a caller may attribute a
 * unit to".
 *
 * `units.region_id` is an authorization boundary, not just a foreign key:
 * disease aggregates (`DiseaseAggregationService`, `DiseaseMapService`) and the
 * exported county column group by it, so a unit written into a region the
 * caller cannot see silently pollutes org-wide numbers. Before this class the
 * predicate had three separate spellings — the province dropdown
 * (`units.index::counties()`), the read-side map (`maps.unit`), and *nowhere*
 * on write.
 *
 * The rule (owner decision on #2111) is DATA-DERIVED: the allowed set is the
 * set of regions the caller's accessible units already sit in. The alternative
 * — "anchor province ∪ its counties" — needs a level concept the API does not
 * have (a new anchor: `persons.u_id` vs `user_units.is_primary`), so the
 * data-derived rule is what both surfaces can share.
 *
 * `regionIds() === []` means "no region at all", never "no filter". The final
 * check is a plain `in_array(..., true)` so an empty set really rejects every
 * non-null region — never guard this with `when()` / `! empty()`.
 *
 * Ministry/org-wide scope is exempt: when the root unit is inside
 * `accessibleUnitIds()`, the caller sees the whole organization, so there is no
 * "outside" to enforce. `UnitType::ROOT_ID` is the ministry HQ's unit id — the
 * same fact `units.index::determineUserLevel()` encodes with `$unit->id === 1`.
 *
 * A NULL region is always allowed: it is "no region", not a foreign
 * attribution, and blocking it would make every region-less legacy row
 * uneditable.
 *
 * Callers: `Api\UnitController::store()/update()` and
 * `units.index::saveUnit()`. The Livewire component calls this by FQCN on
 * purpose — a `use` import there shifts the anonymous class line and
 * invalidates its line-keyed PHPStan baseline entries.
 */
final class RegionScope
{
    /**
     * @param  list<int>  $regionIds
     */
    private function __construct(
        private readonly bool $global,
        private readonly array $regionIds,
    ) {}

    public static function for(?Authenticatable $user): self
    {
        // Fail closed: no actor (or a non-User actor) is in scope of nothing.
        if (! $user instanceof User) {
            return new self(false, []);
        }

        return self::fromAccessibleUnitIds(app(AccessService::class)->accessibleUnitIds($user));
    }

    /**
     * #2133: build the scope from an already-resolved, effective unit scope.
     *
     * The import pipeline has a re-validated `accessibleUnitIds` snapshot but no
     * actor or session; calling {@see for()} in a queue worker would resolve a
     * different (session-less) set than the preview and make preview/confirm
     * disagree. This factory therefore never touches `auth()`, `session()` or
     * `AccessService` — the caller supplies the exact ids it will write under.
     *
     * @param  array<int, int|string>  $accessibleUnitIds
     */
    public static function fromAccessibleUnitIds(array $accessibleUnitIds): self
    {
        $accessibleIds = array_values(array_unique(array_map('intval', $accessibleUnitIds)));

        if ($accessibleIds === []) {
            return new self(false, []);
        }

        $global = in_array(UnitType::ROOT_ID, $accessibleIds, true);

        $regionIds = Unit::query()
            ->whereIn('id', $accessibleIds)
            ->whereNotNull('region_id')
            ->distinct()
            ->pluck('region_id')
            ->map(fn ($regionId): int => (int) $regionId)
            ->values()
            ->all();

        return new self($global, $regionIds);
    }

    public function isGlobal(): bool
    {
        return $this->global;
    }

    /**
     * @return list<int>
     */
    public function regionIds(): array
    {
        return $this->regionIds;
    }

    /**
     * May a unit be attributed to this region?
     *
     * `null` is "no region" and always passes. A non-null region must be in the
     * data-derived set unless the caller is org-wide.
     */
    public function allows(?int $regionId): bool
    {
        if ($regionId === null) {
            return true;
        }

        if ($this->global) {
            return true;
        }

        return in_array($regionId, $this->regionIds, true);
    }
}
