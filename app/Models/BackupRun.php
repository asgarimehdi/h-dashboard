<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One `backup:create` attempt (issue #2056).
 *
 * The newest row is what the backup page shows; `consecutiveFailureCount()`
 * counts the leading `failure` rows (newest first) and is reset by any
 * non-failure row — `success`, or `warning` for an archive that skipped
 * attachment payloads (#2332) — which is what gates the "two consecutive
 * failures" notification anyway.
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
     * The archive was written but is incomplete (issue #2332): at least one
     * `attachments` row references a missing or unsafe payload the archive
     * could not carry.
     */
    public const STATUS_WARNING = 'warning';

    /**
     * The number of recent rows `consecutiveFailureCount()` inspects. A longer
     * streak than this is still a streak; the count only feeds the message.
     * It must never be used to locate the start of the streak — see
     * `failureStreakStartId()`.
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
     * the notification's dedupe key.
     *
     * Found from the last `success` row, NOT from `consecutiveFailureCount()`:
     * that count is capped at `STREAK_SCAN_LIMIT`, so a streak longer than the
     * cap would make a count-based lookup slide its window on every new failure
     * and mint a fresh dedupe key (re-notifying daily for one continuous
     * streak). The last success is the true streak boundary, and it is stable
     * for as long as the streak lasts. A new streak (after a success) has a new
     * first-failure id, so it is allowed to notify again; retries within one
     * streak reuse it.
     *
     * Two bounded queries on a small scheduler table; the streak length is
     * never materialized in PHP.
     */
    public static function failureStreakStartId(): ?int
    {
        // A warning run produced an archive and resets the failure streak too.
        $lastSuccessId = static::query()
            ->where('status', '!=', self::STATUS_FAILURE)
            ->max('id');

        $query = static::query()->where('status', self::STATUS_FAILURE);

        if ($lastSuccessId !== null) {
            $query->where('id', '>', (int) $lastSuccessId);
        }

        $id = $query->min('id');

        return is_numeric($id) ? (int) $id : null;
    }
}
