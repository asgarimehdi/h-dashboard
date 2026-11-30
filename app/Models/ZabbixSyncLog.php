<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One row per Zabbix sync run (#740).
 *
 * @property int $id
 * @property bool $success
 * @property string|null $error
 * @property Carbon $ran_at
 */
class ZabbixSyncLog extends Model
{
    public $timestamps = false;

    protected $fillable = ['success', 'error', 'ran_at'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'success' => 'boolean',
        'ran_at' => 'datetime',
    ];

    /**
     * The job and the manual `zabbix:sync` command both record through these
     * two methods, so one run is described identically no matter which path
     * produced it (#1935).
     */
    public static function recordSuccess(): void
    {
        static::create([
            'success' => true,
            'ran_at' => now(),
        ]);
    }

    public static function recordFailure(string $error): void
    {
        // Append-only: one row per run; nothing derives a value from
        // prior rows, so a duplicate row for one outage is harmless.
        static::create([
            'success' => false,
            'error' => $error,
            'ran_at' => now(),
        ]);
    }
}
