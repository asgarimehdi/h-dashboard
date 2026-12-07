<?php

namespace App\Http\Resources;

use App\Models\TaskActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Explicit allowlist for a ticket activity row (issue #1925), plus the flat
 * actor payload for its author (issue #2144).
 *
 * Before #2144 `activities` was serialized raw, so the author was either absent
 * or a bare `{id, n_code}`. The key set here is exactly the one
 * `TicketApiTest::test_show_activities_expose_only_task_activity_fields()`
 * pins; a new column must be added here on purpose.
 *
 * @property-read int $id
 * @property-read int $ticket_id
 * @property-read int|null $user_id
 */
class TaskActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TaskActivity $activity */
        $activity = $this->resource;

        return [
            'id' => $activity->id,
            'ticket_id' => $activity->ticket_id,
            'user_id' => $activity->user_id,
            'action' => $activity->action,
            'description' => $activity->description,
            'to_unit_id' => $activity->to_unit_id,
            'to_user_id' => $activity->to_user_id,
            'is_internal' => $activity->is_internal,
            'created_at' => $activity->created_at?->toISOString(),
            'updated_at' => $activity->updated_at?->toISOString(),
            'user' => $this->whenLoaded('user', fn () => TicketActorResource::make($activity->user)),
        ];
    }
}
