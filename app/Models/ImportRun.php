<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One committed queued import run (issue #2108).
 *
 * The row is written inside the sheet transaction, so a row means the rows
 * committed. `failed()` reads it to republish the stored result when the
 * worker died between the commit and the volatile publish.
 *
 * @property int $id
 * @property string $token
 * @property int|null $user_id
 * @property string $entity
 * @property string $path
 * @property int $created
 * @property int $updated
 * @property int $skipped
 * @property int $errors
 * @property array<int, string>|null $error_messages
 * @property Carbon $committed_at
 * @property Carbon|null $published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ImportRun extends Model
{
    protected $fillable = [
        'token',
        'user_id',
        'entity',
        'path',
        'created',
        'updated',
        'skipped',
        'errors',
        'error_messages',
        'committed_at',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'error_messages' => 'array',
            'committed_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /**
     * The committed run for one dispatch token, or null when the sheet rolled
     * back (or never reached the commit).
     */
    public static function committedFor(string $token): ?self
    {
        $run = static::query()
            ->where('token', $token)
            ->whereNotNull('committed_at')
            ->first();

        return $run instanceof self ? $run : null;
    }

    /**
     * The shape `ImportStatus::publish()` expects.
     *
     * @return array<string, mixed>
     */
    public function results(): array
    {
        return [
            'created' => (int) $this->created,
            'updated' => (int) $this->updated,
            'skipped' => (int) $this->skipped,
            'errors' => $this->error_messages ?? [],
        ];
    }

    /**
     * Stamp the run as reported. A second call is a no-op, so the original
     * publish time is kept.
     */
    public static function markPublished(?string $token): void
    {
        if ($token === null) {
            return;
        }

        static::query()
            ->where('token', $token)
            ->whereNull('published_at')
            ->update(['published_at' => now()]);
    }
}
