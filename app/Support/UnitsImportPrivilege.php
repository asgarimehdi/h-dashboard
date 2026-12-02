<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Issue #2055 — who may import the organizational unit tree.
 *
 * The export is gated by `organization`, but that permission is also held by
 * `unit_manager` (RoleSeeder), and a unit tree import writes rows the caller
 * does not own: it can create hospitals, move subtrees and attach regions.
 * The owner decision therefore restricts the import to the two levels that
 * legitimately define the whole tree:
 *
 * - the `admin` ROLE (via {@see RootUnitPrivilege} — the same top-level rule
 *   that guards root-unit creation, #1864), and
 * - a ministry-level account: the one whose own unit is the ministry HQ
 *   (`units.id === 1`). This is the exact definition `units.index` uses for
 *   `userUnitLevel === 'ministry'` — kept here once so the page and the
 *   importer can never disagree about what "ministry" means.
 *
 * Deliberately NOT a new Spatie permission: an unknown permission name answers
 * `false` until every deployment seeds it, which would silently 403 every
 * non-admin. The route, the Livewire component and the queued job all ask the
 * same `import-units` Gate (defined in AppServiceProvider), so there is one
 * authorization definition instead of three.
 */
final class UnitsImportPrivilege
{
    public static function allows(?Authenticatable $user): bool
    {
        if (RootUnitPrivilege::allows($user)) {
            return true;
        }

        if (! $user instanceof User) {
            return false;
        }

        return $user->person?->unit?->id === 1;
    }
}
