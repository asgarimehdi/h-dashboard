<?php

use App\Support\Scramble\BearerAuthSecurityStrategy;
use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;
use Dedoc\Scramble\OpenApiVersion;

return [
    /*
     * Every endpoint under `/api` is part of the machine-readable contract
     * (issue #2142). `routes/api.php` is the single source of the route list;
     * the exported document is committed at `docs/api/openapi.json` and a CI
     * drift check keeps the two in sync.
     */
    'api_path' => 'api',

    'api_domain' => null,

    'export_path' => 'docs/api/openapi.json',

    /*
     * Scramble 0.13.x only emits OpenAPI 3.1 (the owner decision on #2142
     * pinned 3.1 rather than falling back to Scribe/3.0.3). The Dart-model
     * acceptance criterion is validated structurally against this file
     * (JSON validity + full route/group coverage); a live generator run stays
     * a manual check so CI needs no network download.
     */
    /*
     * Scramble is dev-only (#2426): `composer install --no-dev` must boot
     * without the package. Referencing the enum case here would autoload a
     * class that is absent in production and fatal every boot (Laravel loads
     * every config file). Keep the exact enum when Scramble is installed; the
     * string is an inert placeholder with no consumer when it is not.
     */
    'openapi_version' => class_exists(OpenApiVersion::class) ? OpenApiVersion::V3_1 : '3.1',

    'info' => [
        'version' => env('API_VERSION', '1.0.0'),
        'description' => 'Health Dashboard API. Authenticate with `POST /api/login` and send the returned token as `Authorization: Bearer <token>`. '
            .'Read and write access are separate token abilities; see `docs/agents/api-auth.md`. '
            .'The error envelope is documented by the `ErrorResponse` component: validation failures (422) carry `errors`, '
            .'while 401/403 responses carry only `message`.',
    ],

    'ui' => [
        // Explicit (not `config('app.name')`): the title is baked into the
        // committed spec, so it must not vary with each deployment's env.
        'title' => 'Health Dashboard API',
    ],

    'dev_tools' => [
        'enabled' => false,
    ],

    'renderer' => 'elements',

    'renderers' => [
        'elements' => [
            'view' => 'scramble::docs',
            'theme' => 'light',
        ],
    ],

    'servers' => null,

    'enum_cases_description_strategy' => 'description',

    'enum_cases_names_strategy' => false,

    'enum_cases_auto_description_strategy' => false,

    'flatten_deep_query_parameters' => true,

    'middleware' => [
        'web',
        RestrictedDocsAccess::class,
    ],

    'extensions' => [],

    /*
     * Document bearer auth from the route middleware itself. `auth:sanctum`
     * matches the `auth:*` pattern, so every authenticated group gets the
     * scheme and `POST /api/login` is marked public.
     *
     * The strategy is a class-string, not `[class, options]`: the bearer
     * scheme object must live in App\Support\Scramble\BearerAuthSecurityStrategy
     * itself. `php artisan optimize` runs `config:cache`, and Laravel cannot
     * serialize the SecurityScheme object — the inline form (merged with
     * #2161) broke every runner boot with
     * `LogicException: scramble.security_strategy.1.scheme is
     * non-serializable`. The strategy builds the same scheme at runtime,
     * so the exported document is unchanged.
     */
    'security_strategy' => BearerAuthSecurityStrategy::class,
];
