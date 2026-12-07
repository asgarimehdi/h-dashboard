<?php

namespace App\Http\Resources;

use App\Models\TicketComment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public comment payload (issues #1177, #1189, #2144).
 *
 * The key list matches `TicketCommentController::COMMENT_LIST_COLUMNS` on
 * purpose: root comments, replies, `store` and `update` all go through this
 * one mapping, so the root author and a reply author cannot drift into
 * different shapes again (#2144). `body_html` is never part of the API
 * contract, and `user` is the flat `TicketActorResource` (#2144) rather than
 * a raw model or a nested Person (#1689).
 *
 * @property-read int $id
 * @property-read int $ticket_id
 * @property-read int|null $parent_id
 * @property-read int|null $user_id
 */
class TicketCommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TicketComment $comment */
        $comment = $this->resource;

        return [
            'id' => $comment->id,
            'ticket_id' => $comment->ticket_id,
            'parent_id' => $comment->parent_id,
            'user_id' => $comment->user_id,
            'body' => $comment->body,
            'is_system' => $comment->is_system,
            'system_event' => $comment->system_event,
            'created_at' => $comment->created_at?->toISOString(),
            'updated_at' => $comment->updated_at?->toISOString(),
            'user' => $this->whenLoaded('user', fn () => TicketActorResource::make($comment->user)),
            'reactions' => $this->whenLoaded('reactions'),
            'children' => TicketCommentResource::collection($this->whenLoaded('children')),
        ];
    }
}
