<?php

namespace App\OpenApi\Transformers;

use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\Str;

/**
 * Documents the gate every `/api` route already enforces (#2142).
 *
 * Scramble infers the request/response shapes, but Spatie's `ability`,
 * `abilities`, `role_or_permission` and `permission` middleware are invisible
 * to it. A Flutter client that only reads the generated spec would not know
 * which token abilities a route needs, so this transformer copies the route's
 * own middleware into `x-required-abilities` / `x-required-permissions` and a
 * short access line in the operation description.
 *
 * The values are the raw middleware parameters — `ability:a,b` is ANY of the
 * listed abilities, `abilities:a,b` is ALL of them. `role_or_permission`
 * accepts `role|permission` with `|` meaning ANY; see `docs/agents/api-auth.md`.
 */
final class ApiAccessMetadataTransformer
{
    /**
     * @var list<string>
     */
    private const ABILITY_PREFIXES = ['ability:', 'abilities:'];

    /**
     * @var list<string>
     */
    private const PERMISSION_PREFIXES = ['permission:', 'role_or_permission:'];

    public function __invoke(Operation $operation, RouteInfo $routeInfo): void
    {
        $abilities = [];
        $permissions = [];

        foreach ($routeInfo->route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            foreach ([self::ABILITY_PREFIXES, self::PERMISSION_PREFIXES] as $index => $prefixes) {
                $prefix = $this->matchedPrefix($middleware, $prefixes);

                if ($prefix === null) {
                    continue;
                }

                $values = array_values(array_filter(
                    array_map('trim', preg_split('/[,|]/', Str::after($middleware, $prefix)) ?: []),
                    fn (string $value): bool => $value !== '',
                ));

                if ($index === 0) {
                    $abilities = [...$abilities, ...$values];
                } else {
                    $permissions = [...$permissions, ...$values];
                }
            }
        }

        $abilities = array_values(array_unique($abilities));
        $permissions = array_values(array_unique($permissions));

        if ($abilities !== []) {
            $operation->setExtensionProperty('required-abilities', $abilities);
        }

        if ($permissions !== []) {
            $operation->setExtensionProperty('required-permissions', $permissions);
        }

        $lines = [];
        if ($abilities !== []) {
            $lines[] = 'Token abilit'.(count($abilities) === 1 ? 'y' : 'ies').': `'.implode('`, `', $abilities).'`.';
        }
        if ($permissions !== []) {
            $lines[] = 'Required permission'.(count($permissions) === 1 ? '' : 's').': `'.implode('`, `', $permissions).'`.';
        }

        if ($lines !== []) {
            $operation->description = trim($operation->description."\n\n".implode(' ', $lines));
        }
    }

    /**
     * @param  list<string>  $prefixes
     */
    private function matchedPrefix(string $middleware, array $prefixes): ?string
    {
        foreach ($prefixes as $prefix) {
            if (Str::startsWith($middleware, $prefix)) {
                return $prefix;
            }
        }

        return null;
    }
}
