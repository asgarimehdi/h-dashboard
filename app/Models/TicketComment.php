<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $ticket_id
 * @property int $user_id
 * @property int|null $parent_id
 * @property string $body
 * @property string $body_html
 * @property bool $is_system
 * @property string|null $system_event
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Ticket $ticket
 * @property-read User $user
 * @property-read TicketComment|null $parent
 * @property-read Collection<int, TicketComment> $children
 * @property-read Collection<int, TicketCommentReaction> $reactions
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> where(string $column, mixed $value)
 */
class TicketComment extends Model
{
    use SoftDeletes;

    /**
     * #1521: `body_html` is deliberately NOT mass-assignable. The thread
     * renders `body` (escaped) and never the column, so the column is being
     * retired: no writer, present or future, can repopulate it through mass
     * assignment. It stays in the database (nullable, inert) until a separate
     * migration drops it.
     */
    protected $fillable = [
        'ticket_id',
        'user_id',
        'parent_id',
        'body',
        'is_system',
        'system_event',
    ];

    protected $casts = [
        'is_system' => 'boolean',
    ];

    /**
     * Get the ticket that owns the comment.
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /**
     * Get the user that authored the comment.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the parent comment (for threaded replies).
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(TicketComment::class, 'parent_id');
    }

    /**
     * Get child comments (replies).
     *
     * #1177: eager loads are deliberately NOT declared here. A `with()` inside
     * the relation definition forces every consumer — API lists, the Livewire
     * thread, queries, tests — to pay for it. Callers that render author names
     * opt in explicitly (`children.user.person`).
     */
    public function children(): HasMany
    {
        return $this->hasMany(TicketComment::class, 'parent_id');
    }

    /**
     * Get reactions on this comment.
     *
     * @return HasMany<TicketCommentReaction, $this>
     */
    public function reactions(): HasMany
    {
        return $this->hasMany(TicketCommentReaction::class, 'comment_id');
    }

    /**
     * Scope: only root comments (no parent).
     */
    public function scopeRoot($query)
    {
        return $query->whereNull('parent_id');
    }

    /**
     * Scope: only system comments.
     */
    public function scopeSystem($query)
    {
        return $query->where('is_system', true);
    }

    /**
     * Scope: only user comments (not system).
     */
    public function scopeUser($query)
    {
        return $query->where('is_system', false);
    }

    /**
     * Scope: with reaction counts.
     */
    public function scopeWithReactionCounts($query)
    {
        return $query->withCount(['reactions as reaction_counts' => function ($q) {
            $q->selectRaw('reaction, count(*)')
                ->groupBy('reaction');
        }]);
    }

    /**
     * Check if comment can be edited (author only, within 15 minutes).
     */
    public function canBeEditedBy(User $user): bool
    {
        if ($this->user_id !== $user->id) {
            return false;
        }

        return $this->created_at->diffInMinutes(now()) <= 15;
    }

    /**
     * Check if comment can be deleted (author or admin).
     */
    public function canBeDeletedBy(User $user): bool
    {
        if ($this->user_id === $user->id) {
            return true;
        }

        return $user->can('manage_unit_tickets') || $user->hasRole('admin');
    }

    /**
     * Lock a live comment row for the rest of the current transaction.
     *
     * #2305: checks and writes on a comment must read the row under
     * `FOR UPDATE`, not from a model loaded before the transaction. Under
     * PostgreSQL READ COMMITTED a waiting `SELECT ... FOR UPDATE` re-checks
     * the row after the competing transaction commits, so a concurrent
     * soft-delete turns this into `null` instead of letting the caller write
     * against a stale snapshot. Must be called inside a transaction.
     */
    public static function lockActive(int $id): ?self
    {
        return static::query()->whereKey($id)->lockForUpdate()->first();
    }

    /**
     * #1895: soft-delete this comment and every reply beneath it, atomically.
     *
     * `SoftDeletes` stamps only this row and `parent_id`'s `cascadeOnDelete`
     * fires on HARD deletes only, so a bare `delete()` left the whole subtree
     * as live rows no list view can reach (roots are queried with
     * `whereNull('parent_id')` and the soft-delete scope hides the parent).
     * Both delete paths go through here so they cannot drift again.
     *
     * #2305: each level is locked (`FOR UPDATE`) before its children are
     * discovered. Reply creation locks the parent row and update/react lock
     * the target row, so this serializes the subtree sweep with all comment
     * writers: a reply either commits before the sweep (and is included in
     * the next child query) or blocks on its parent's lock and then sees the
     * parent soft-deleted. Without the locks, a reply could be inserted after
     * the walk and become a live orphan under a trashed parent.
     *
     * The walk uses `withTrashed()` on purpose: a live reply left under an
     * already trashed parent (legacy rows, a lost race) is still swept. The
     * `$seen` set makes a `parent_id` cycle terminate instead of looping —
     * the same reason `descendantIds` uses UNION rather than UNION ALL.
     */
    public function deleteWithReplies(): void
    {
        DB::transaction(function (): void {
            $seen = [];
            $frontier = [(int) $this->id];

            while ($frontier !== []) {
                foreach ($frontier as $id) {
                    $seen[$id] = true;
                }

                // Lock the current level in a deterministic order before
                // querying its children. `FOR UPDATE` on the children query
                // also serializes with a writer holding a child row.
                static::withTrashed()
                    ->where('ticket_id', $this->ticket_id)
                    ->whereIn('id', $frontier)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id');

                $frontier = static::withTrashed()
                    ->where('ticket_id', $this->ticket_id)
                    ->whereIn('parent_id', $frontier)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->reject(static fn (int $id): bool => isset($seen[$id]))
                    ->values()
                    ->all();
            }

            foreach (static::query()->whereIn('id', array_keys($seen))->orderBy('id')->get() as $comment) {
                $comment->delete();
            }
        });
    }
}
