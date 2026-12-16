<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Support\ActorLabel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The one flat actor payload for tickets and comments (issue #2144).
 *
 * Every `user` / `assignee` / activity author / comment author / reaction user
 * object is shaped here, so the Flutter client never has to know four different
 * names. `n_code` stays unmasked on purpose: the `@n_code` mention syntax
 * (#863) keys on it, and masking is a separate PII decision.
 *
 * `name` is resolved by `ActorLabel::name()` — session-free, never the
 * session-cached `User::name` accessor — and is `null` when the actor has no
 * person record. A soft-deleted account still yields its real name plus
 * `is_active: false` because the controllers eager-load it through
 * `ActorLabel::eagerLoadActor()` (`deleted_at` is part of that select).
 *
 * The nested `person` relation is deliberately not exposed (#1689): `Person`
 * has no `$hidden`, so serializing it would ship `phone`, `birth_date`,
 * `hire_date` and the `*_folded` search columns to every ticket reader.
 *
 * @property-read int $id
 * @property-read string $n_code
 *
 * @mixin User
 */
class TicketActorResource extends JsonResource
{
    /**
     * @return array{id: int, n_code: string, name: string|null, is_active: bool}
     */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        return [
            'id' => $user->id,
            'n_code' => $user->n_code,
            'name' => ActorLabel::name($user),
            'is_active' => ! $user->trashed(),
        ];
    }
}
