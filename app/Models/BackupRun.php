<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One `backup:create` attempt (issue #2056).
 *
 * The newest row is what the backup page shows; `consecutiveFailureCount()`
 * counts the leading `failure` rows (newest first) and is reset by a `success`
 * row, which is what gates the "two consecutive failures" notification.
 *
 * @property int $id
 * @property string $status
 * @property string|null $message
 * @property string|null $archive
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class BackupRun extends Model
{
    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILURE = 'failure';

    /**
     * The number of recent rows `consecutiveFailureCount()` inspects. A longer
     * streak than this is still a streak; the count only feeds the message.
     */
    private const STREAK_SCAN_LIMIT = 100;

    protected $fillable = [
        'status',
        'message',
        'archive',
    ];

    /**
     * The newest attempt, or null before the first scheduled run.
     */
    public static function latestRun(): ?self
    {
        $run = static::query()->latest('id')->first();

        return $run instanceof self ? $run : null;
    }

    /**
     * The number of failures since the last success, newest first.
     */
    public static function consecutiveFailureCount(): int
    {
        $count = 0;

        $statuses = static::query()
            ->orderByDesc('id')
            ->limit(self::STREAK_SCAN_LIMIT)
            ->pluck('status');

        foreach ($statuses as $status) {
            if ($status !== self::STATUS_FAILURE) {
                break;
            }

            $count++;
        }

        return $count;
    }

    /**
     * The id of the oldest failure in the current streak — the stable part of
     * the notification's dedupe key. A new streak (after a success) has a new
     * id, so it is allowed to notify again; retries within one streak reuse it.
     */
    public static function failureStreakStartId(int $failures): ?int
    {
        $id = static::query()
            ->orderByDesc('id')
            ->limit($failures)
            ->pluck('id')
            ->min();

        return is_numeric($id) ? (int) $id : null;
    }
}
