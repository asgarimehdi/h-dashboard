<?php

namespace App\Support;

use App\Models\User;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Resolve the caller's API abilities (#2137).
 *
 * Sanctum's `currentAccessToken()` is documented as a `PersonalAccessToken`,
 * but a stateful (session-cookie) request reaches the guard with a
 * `TransientToken`, which has no `abilities` property. The explicit
 * `HasAbilities` parameter keeps that runtime reality visible, so the
 * `instanceof` guard is both required and meaningful.
 */
final class TokenAbilities
{
    /**
     * @return array<int, string>
     */
    public static function resolve(?HasAbilities $token, User $user): array
    {
        return $token instanceof PersonalAccessToken
            ? $token->abilities
            : $user->getApiTokenAbilities();
    }
}
