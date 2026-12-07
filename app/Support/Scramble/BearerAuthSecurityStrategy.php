<?php

namespace App\Support\Scramble;

use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Dedoc\Scramble\Support\Generator\SecurityScheme;

/*
 * Bearer auth for the committed OpenAPI document (#2142).
 *
 * This is MiddlewareAuthSecurityStrategy with the project's bearer scheme
 * baked in — the same middleware patterns and the same scheme name
 * (`bearerAuth`) and description as the document at
 * docs/api/openapi.json.
 *
 * It exists as a class, not as a `scheme` entry in config/scramble.php,
 * because `php artisan optimize` runs `config:cache`, and Laravel cannot
 * serialize the SecurityScheme object stored in config: the inline form
 * (merged with #2161 on 2026-12-07) broke every runner boot — and any
 * deploy running `optimize` — with
 * `LogicException: ... scramble.security_strategy.1.scheme is
 * non-serializable`. A class-string in config serializes fine; the
 * scheme object is built here, at runtime, by the container.
 */
class BearerAuthSecurityStrategy extends MiddlewareAuthSecurityStrategy
{
    public function __construct()
    {
        parent::__construct(
            middleware: ['auth', 'auth:*'],
            scheme: SecurityScheme::http('bearer')
                ->as('bearerAuth')
                ->setDescription('Sanctum personal access token: send `Authorization: Bearer <token>`. Mint one with `POST /api/login`.'),
        );
    }
}
