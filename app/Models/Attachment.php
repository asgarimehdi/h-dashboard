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

    /**
     * Issue #2200: `attachments.file_name` is `varchar(255)` on Postgres. A
     * longer name used to fail the INSERT with SQLSTATE 22001 and surface as a
     * 500, so every write path folds the client name through
     * {@see self::normalizeFileName()} first.
     */
    public const FILE_NAME_MAX_LENGTH = 255;

    protected $fillable = ['user_id', 'file_path', 'file_name', 'file_size', 'ticket_id', 'activity_id'];

    /**
     * Issue #2200 — the one place an uploaded file name is made storable.
     *
     * Three write paths used to store `getClientOriginalName()` verbatim: a
     * real 300-character Persian scan name overflowed `varchar(255)` and the
     * upload 500'd. The owner decision was silent sanitisation, not a 422: the
     * user's long name must still upload.
     *
     * Rules:
     *  - both separators are reduced to the basename (Symfony already strips
     *    them from `getClientOriginalName()`, but a future caller or a direct
     *    SQL insert must not be able to poison the download header);
     *  - control characters (CR/LF included) and quotes are removed — they
     *    would break a `Content-Disposition` header. ZWNJ is `Cf`, not `Cc`,
     *    so a healthy Persian name keeps it untouched;
     *  - truncation is by CHARACTER (`mb_substr`), not byte, and preserves the
     *    extension;
     *  - an empty or dot-only stem becomes the fixed `attachment` fallback,
     *    keeping the extension when the original had one.
     */
    public static function normalizeFileName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));

        $name = preg_replace('/[\p{Cc}"\']/u', '', $name) ?? '';
        $name = trim($name);

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension === '' ? '' : '.'.$extension;
        $stem = $suffix === ''
            ? $name
            : mb_substr($name, 0, mb_strlen($name) - mb_strlen($extension) - 1);

        // '', '...' and '.pdf' (a bare extension) have no usable stem.
        if (trim($stem, ". \t\n\r\0\x0B") === '') {
            $stem = 'attachment';
        }

        if (mb_strlen($stem.$suffix) > self::FILE_NAME_MAX_LENGTH) {
            $limit = self::FILE_NAME_MAX_LENGTH - mb_strlen($suffix);

            // A pathological extension longer than the column: hard-cut the
            // whole name so the value always fits.
            if ($limit < 1) {
                return mb_substr($stem.$suffix, 0, self::FILE_NAME_MAX_LENGTH);
            }

            $stem = rtrim(mb_substr($stem, 0, $limit));
        }

        return $stem.$suffix;
    }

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
