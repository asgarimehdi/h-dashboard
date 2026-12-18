<?php

namespace App\OpenApi\Transformers;

use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\Str;

/**
 * Documents the gate every `/api` route already enforces (#2142, #2335).
 *
 * Scramble infers the request/response shapes, but Spatie's `ability`,
 * `abilities`, `role_or_permission` and `permission` middleware are invisible
 * to it. A Flutter client that only reads the generated spec would not know
 * which token abilities a route needs, so this transformer copies the route's
 * own middleware into `x-required-abilities` / `x-required-permissions` and a
 * short access line in the operation description.
 *
 * The extension values are **ordered lists of per-middleware groups**:
 *
 *   [{"any": ["map", "bw"]}, {"any": ["manage_hardware"]}]
 *
 * Each middleware keeps its own ANY/ALL semantics — `ability:` is Sanctum ANY,
 * `abilities:` is Sanctum ALL, and Spatie's `permission:` /
 * `role_or_permission:` are ANY (`|` splits the alternatives). Groups are
 * AND-combined: every group must pass, never flattened into one OR list. See
 * `docs/agents/api-auth.md`.
 */
final class ApiAccessMetadataTransformer
{
    /**
     * Middleware prefix => [extension bucket, group mode].
     *
     * @var array<string, array{0: 'abilities'|'permissions', 1: 'any'|'all'}>
     */
    private const MIDDLEWARE_PREFIXES = [
        'ability:' => ['abilities', 'any'],
        'abilities:' => ['abilities', 'all'],
        'permission:' => ['permissions', 'any'],
        'role_or_permission:' => ['permissions', 'any'],
    ];

    public function __invoke(Operation $operation, RouteInfo $routeInfo): void
    {
        /** @var array{abilities: list<array<string, list<string>>>, permissions: list<array<string, list<string>>>} $groups */
        $groups = [
            'abilities' => [],
            'permissions' => [],
        ];

        foreach ($routeInfo->route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            foreach (self::MIDDLEWARE_PREFIXES as $prefix => [$bucket, $mode]) {
                if (! Str::startsWith($middleware, $prefix)) {
                    continue;
                }

                $values = array_values(array_filter(
                    array_map('trim', preg_split('/[,|]/', Str::after($middleware, $prefix)) ?: []),
                    fn (string $value): bool => $value !== '',
                ));

                // Duplicate values inside one middleware are meaningless; keep
                // first-seen order so the spec matches the route declaration.
                $values = array_values(array_unique($values));

                if ($values !== []) {
                    $groups[$bucket][] = [$mode => $values];
                }

                break;
            }
        }

        if ($groups['abilities'] !== []) {
            $operation->setExtensionProperty('required-abilities', $groups['abilities']);
        }

        if ($groups['permissions'] !== []) {
            $operation->setExtensionProperty('required-permissions', $groups['permissions']);
        }

        $lines = [];
        if ($groups['abilities'] !== []) {
            $lines[] = 'Token abilit'.(count($groups['abilities']) === 1 ? 'y' : 'ies').': '
                .$this->describeGroups($groups['abilities']).'.';
        }
        if ($groups['permissions'] !== []) {
            $lines[] = 'Required permission'.(count($groups['permissions']) === 1 ? '' : 's').': '
                .$this->describeGroups($groups['permissions']).'.';
        }

        if ($lines !== []) {
            $operation->description = trim($operation->description."\n\n".implode(' ', $lines));
        }
    }

    /**
     * @param  list<array<string, list<string>>>  $groups
     */
    private function describeGroups(array $groups): string
    {
        return implode(', ', array_map(function (array $group): string {
            $mode = array_key_first($group);
            $values = $group[$mode];

            return strtoupper((string) $mode).'(`'.implode('`, `', $values).'`)';
        }, $groups));
    }
}
