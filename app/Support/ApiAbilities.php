<?php

namespace App\Support;

use Spatie\Permission\Contracts\Permission as PermissionContract;

/**
 * Single source of truth for the Spatie permission → Sanctum token ability
 * mapping.
 *
 * `User::getApiTokenAbilities()` is the only production caller: every token
 * minted at login or rotated by `/api/token/refresh` receives exactly this
 * set. Keeping the mapping here means a permission and the API ability it
 * implies can no longer drift apart across `routes/api.php`.
 *
 * Every permission seeded by `PermissionSeeder` must be either a key in
 * {@see self::MAP} or an explicitly justified key in {@see self::EXEMPTIONS}.
 * `ApiAbilitiesTest` pins that invariant, so adding a permission without a
 * mapping decision fails the suite instead of silently granting nothing.
 */
final class ApiAbilities
{
    /**
     * Abilities every authenticated token carries, independent of the
     * holder's permissions (pre-existing #1002 contract).
     *
     * @var list<string>
     */
    public const ALWAYS = ['notifications:read', 'notifications:write'];

    /**
     * Permission name → abilities it grants.
     *
     * `map` and `bw` intentionally grant the same pair: `routes/api.php`
     * gates both the GIS and traffic groups on `role_or_permission:map|bw`,
     * and issue #895 established that a `bw`-only holder must be able to
     * reach them.
     *
     * `manage_org_chart` grants `hr:read` (issue #1632 / API audit): the org
     * chart is an HR read surface. The route group additionally gates the
     * dashboard-only endpoints on `view_hr_dashboard`, so the ability alone
     * never exposes `/hr/stats`.
     *
     * @var array<string, list<string>>
     */
    public const MAP = [
        'organization' => ['units:read', 'units:write'],
        'manage_hardware' => ['hardware:read', 'hardware:write'],
        'view_assigned_tickets' => ['tickets:read'],
        'view_all_tickets' => ['tickets:read'],
        'create_ticket' => ['tickets:write'],
        'manage_unit_tickets' => ['tickets:write'],
        'kargozini' => ['persons:read'],
        'manage_personnel' => ['persons:read', 'persons:write', 'reports:read'],
        'calendar' => ['todos:read', 'todos:write'],
        'view_hr_dashboard' => ['hr:read'],
        'manage_org_chart' => ['hr:read'],
        'map' => ['traffic:read', 'gis:read'],
        'bw' => ['traffic:read', 'gis:read'],
    ];

    /**
     * Permissions that deliberately grant no API ability.
     *
     * Each entry names a web-only capability: there is no `/api/*` route
     * behind it, or the API route that touches the same data is deliberately
     * gated by a different, read-only permission. The justification travels
     * with the exemption so a future reader does not have to re-derive it.
     *
     * @var array<string, string>
     */
    public const EXEMPTIONS = [
        'op-cache' => 'Web-only opcache dashboard; no /api route consumes this permission.',
        'manage_users' => 'User administration is web-only; no /api route exposes it.',
        'manage_roles' => 'Role/permission administration is web-only; no /api route exposes it.',
        'manage_zabbix' => 'Zabbix device administration is web-only; the traffic API is gated on map|bw.',
        'manage_diseases' => 'Disease administration is web-only; the disease map API is read-only gis:read + map|bw.',
    ];

    /**
     * Canonical output order for the ability set.
     *
     * Login and refresh expose the array verbatim, and the existing tests
     * pin this order. Keeping it stable is part of the token contract, so a
     * future permission addition must not reshuffle unrelated abilities.
     *
     * @var list<string>
     */
    private const ORDER = [
        'notifications:read', 'notifications:write',
        'units:read', 'units:write',
        'hardware:read', 'hardware:write',
        'tickets:read', 'tickets:write',
        'persons:read', 'persons:write',
        'todos:read', 'todos:write',
        'hr:read',
        'traffic:read', 'gis:read',
        'reports:read',
    ];

    /**
     * Resolve the complete ability set for the given permission names/models.
     *
     * @param  iterable<string|PermissionContract>  $permissions
     * @return list<string>
     */
    public static function forPermissions(iterable $permissions): array
    {
        $abilities = self::ALWAYS;

        foreach ($permissions as $permission) {
            $name = $permission instanceof PermissionContract
                ? $permission->name
                : (string) $permission;

            foreach (self::MAP[$name] ?? [] as $ability) {
                $abilities[] = $ability;
            }
        }

        $abilities = array_values(array_unique($abilities));

        // Stable canonical order: keep the token contract's existing sequence
        // for known abilities and append anything a future mapping introduces.
        $ordered = [];

        foreach (self::ORDER as $ability) {
            if (in_array($ability, $abilities, true)) {
                $ordered[] = $ability;
            }
        }

        foreach ($abilities as $ability) {
            if (! in_array($ability, $ordered, true)) {
                $ordered[] = $ability;
            }
        }

        return $ordered;
    }

    /**
     * Permissions with an explicit ability mapping.
     *
     * @return list<string>
     */
    public static function mappedPermissions(): array
    {
        return array_keys(self::MAP);
    }

    /**
     * Permissions with a documented exemption.
     *
     * @return list<string>
     */
    public static function exemptPermissions(): array
    {
        return array_keys(self::EXEMPTIONS);
    }

    /**
     * Whether a permission has an explicit mapping decision.
     */
    public static function isClassified(string $permission): bool
    {
        return array_key_exists($permission, self::MAP)
            || array_key_exists($permission, self::EXEMPTIONS);
    }
}
