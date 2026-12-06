<?php

namespace App\Models;

use App\Support\AttachmentFiles;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int|null $ticket_id
 * @property int|null $user_id
 * @property string|null $file_path
 * @property string|null $file_name
 * @property int|null $file_size
 * @property int|null $activity_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read Ticket|null $ticket
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> where(string $column, mixed $value)
 */
class Attachment extends Model
{
    /**
     * #2140: the web create form has always capped a single submission at
     * five files; the repeatable API upload now enforces the same number as a
     * per-ticket TOTAL, not per request.
     */
    public const MAX_PER_TICKET = 5;

    protected $fillable = ['user_id', 'file_path', 'file_name', 'file_size', 'ticket_id', 'activity_id'];

    /**
     * Issue #1421 — a directly deleted attachment row takes its file with it.
     *
     * This is the model-level guard only: ticket deletes are handled in
     * `Ticket::booted()` (its FK cascade fires after model events, so this
     * hook can never run there), and a future activity-delete path needs its
     * own collector in `TaskActivity`.
     *
     * The `local` disk sets `throw => false` (#1276), so a row whose file is
     * already gone still deletes cleanly.
     *
     * The disk write is deferred with `DB::afterCommit`: a rolled-back delete
     * keeps the file.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $attachment): void {
            $path = $attachment->file_path;

            // The traversal guard (`..`) and the legacy-prefix normalisation
            // live in the shared helper, so the restore path and this hook
            // cannot drift apart (#1776).
            DB::afterCommit(function () use ($path): void {
                AttachmentFiles::delete([$path]);
            });
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }
}
