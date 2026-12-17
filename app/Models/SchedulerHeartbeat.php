<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Issue #2333 — one row per scheduled task heartbeat.
 *
 * @property int $id
 * @property string $task
 * @property Carbon|null $last_run_at
 * @property string|null $last_status
 * @property int $alerts_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SchedulerHeartbeat extends Model
{
    protected $fillable = [
        'task',
        'last_run_at',
        'last_status',
        'alerts_count',
    ];

    protected function casts(): array
    {
        return [
            'last_run_at' => 'datetime',
            'alerts_count' => 'integer',
        ];
    }
}
