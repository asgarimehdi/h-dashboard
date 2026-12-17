<?php

namespace App\Console\Commands;

use App\Models\SchedulerHeartbeat;
use App\Models\User;
use App\Services\Monitoring\MonitoringChecker;
use App\Services\NotificationService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Issue #2333 — in-repo monitoring runner.
 *
 * Evaluates the thresholds in `config/monitoring.php`, emits every alert to
 * the existing log + bell-notification channels, and updates the scheduler
 * heartbeat row. No external service or new secret is required.
 */
class OpsCheck extends Command
{
    public const HEARTBEAT_TASK = 'ops:check';

    public const NOTIFICATION_TYPE = 'monitoring_alert';

    protected $signature = 'ops:check';

    protected $description = 'Evaluate monitoring thresholds, emit alerts and update the scheduler heartbeat';

    public function handle(MonitoringChecker $checker): int
    {
        $now = now();
        $alerts = $this->heartbeatAlerts($now);
        $alerts = array_merge($alerts, $checker->evaluate($now));

        $hasCritical = false;

        foreach ($alerts as $alert) {
            $isCritical = $alert['severity'] === MonitoringChecker::SEVERITY_CRITICAL;
            $hasCritical = $hasCritical || $isCritical;

            $context = [
                'check' => $alert['key'],
                'severity' => $alert['severity'],
            ];

            if ($isCritical) {
                Log::error('ops:check alert: '.$alert['message'], $context);
                $this->error(sprintf('[%s] %s', $alert['key'], $alert['message']));
            } else {
                Log::warning('ops:check alert: '.$alert['message'], $context);
                $this->warn(sprintf('[%s] %s', $alert['key'], $alert['message']));
            }
        }

        if ($alerts === []) {
            $this->info('ops:check: all checks passed.');
        } else {
            $this->line(sprintf('ops:check: %d alert(s).', count($alerts)));
        }

        $this->notifyAdmins($alerts, $now);
        $this->recordHeartbeat($alerts, $hasCritical, $now);

        return $hasCritical ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Detect a stale previous heartbeat before the row is refreshed.
     *
     * @return list<array{key: string, severity: string, message: string}>
     */
    private function heartbeatAlerts(CarbonInterface $now): array
    {
        if (! (bool) config('monitoring.scheduler.enabled', true)) {
            return [];
        }

        $staleMinutes = max(1, (int) config('monitoring.scheduler.stale_minutes', 15));

        $previous = SchedulerHeartbeat::query()
            ->where('task', self::HEARTBEAT_TASK)
            ->first();

        if ($previous === null || $previous->last_run_at === null) {
            return [];
        }

        $ageMinutes = ($now->getTimestamp() - $previous->last_run_at->getTimestamp()) / 60;

        if ($ageMinutes <= $staleMinutes) {
            return [];
        }

        return [[
            'key' => 'scheduler_heartbeat',
            'severity' => MonitoringChecker::SEVERITY_CRITICAL,
            'message' => sprintf(
                'Scheduler heartbeat is stale: last run was %.1f minutes ago (limit %d minutes).',
                $ageMinutes,
                $staleMinutes,
            ),
        ]];
    }

    /**
     * @param  list<array{key: string, severity: string, message: string}>  $alerts
     */
    private function notifyAdmins(array $alerts, CarbonInterface $now): void
    {
        if ($alerts === []) {
            return;
        }

        try {
            $adminIds = User::query()
                ->whereHas('roles', static fn ($query) => $query->where('name', 'admin'))
                ->pluck('id');

            foreach ($alerts as $alert) {
                $isCritical = $alert['severity'] === MonitoringChecker::SEVERITY_CRITICAL;
                $title = $isCritical ? 'هشدار بحرانی پایش سیستم' : 'هشدار پایش سیستم';
                $dedupeKey = sprintf(
                    'ops:check:%s:%s:%s',
                    $alert['key'],
                    $alert['severity'],
                    $now->toDateString(),
                );

                foreach ($adminIds as $userId) {
                    NotificationService::send(
                        (int) $userId,
                        self::NOTIFICATION_TYPE,
                        $title,
                        mb_substr($alert['message'], 0, 2000),
                        'o-exclamation-triangle',
                        $isCritical ? 'text-error' : 'text-warning',
                        null,
                        [
                            'check' => $alert['key'],
                            'severity' => $alert['severity'],
                        ],
                        $dedupeKey,
                    );
                }
            }
        } catch (Throwable $exception) {
            Log::error('ops:check: could not notify admins: '.$exception->getMessage());
        }
    }

    /**
     * @param  list<array{key: string, severity: string, message: string}>  $alerts
     */
    private function recordHeartbeat(array $alerts, bool $hasCritical, CarbonInterface $now): void
    {
        try {
            SchedulerHeartbeat::updateOrCreate(
                ['task' => self::HEARTBEAT_TASK],
                [
                    'last_run_at' => $now,
                    'last_status' => $hasCritical ? 'alert' : ($alerts === [] ? 'ok' : 'warning'),
                    'alerts_count' => count($alerts),
                ],
            );
        } catch (Throwable $exception) {
            Log::error('ops:check: could not record the scheduler heartbeat: '.$exception->getMessage());
        }
    }
}
