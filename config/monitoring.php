<?php

/*
|--------------------------------------------------------------------------
| Operations Monitoring & Alert Thresholds (Issue #2276)
|--------------------------------------------------------------------------
|
| This file holds the thresholds an external monitoring runner (cron,
| systemd timer, or the hospital's monitoring stack) compares against.
| The readiness probe itself lives at /ready and checks database, Redis and
| the queue connection; these values cover alerts that need an external
| observer: failed queue jobs, disk usage and certificate expiry.
|
| Keep the defaults conservative and never put secrets here. All values are
| env-overridable so a deployment can tune them without editing code.
|
*/

$certificateHost = env('MONITORING_CERT_HOST');
$certificateHost = is_string($certificateHost) ? trim($certificateHost) : '';

return [

    'failed_jobs' => [
        'enabled' => (bool) env('MONITORING_FAILED_JOBS_ENABLED', true),
        'threshold' => (int) env('MONITORING_FAILED_JOBS_THRESHOLD', 1),
        'window_minutes' => (int) env('MONITORING_FAILED_JOBS_WINDOW_MINUTES', 15),
    ],

    'disk' => [
        'enabled' => (bool) env('MONITORING_DISK_ENABLED', true),
        'path' => env('MONITORING_DISK_PATH') ?: storage_path(),
        'warn_percent' => (int) env('MONITORING_DISK_WARN_PERCENT', 85),
        'critical_percent' => (int) env('MONITORING_DISK_CRITICAL_PERCENT', 95),
    ],

    'certificate' => [
        'enabled' => (bool) env('MONITORING_CERT_ENABLED', false),
        'host' => $certificateHost,
        'port' => (int) env('MONITORING_CERT_PORT', 443),
        'warn_days' => (int) env('MONITORING_CERT_WARN_DAYS', 21),
        'critical_days' => (int) env('MONITORING_CERT_CRITICAL_DAYS', 7),
    ],

];
