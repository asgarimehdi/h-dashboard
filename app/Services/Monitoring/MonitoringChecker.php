<?php

namespace App\Services\Monitoring;

use App\Models\BackupRun;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use OpenSSLCertificate;
use Throwable;

/**
 * Issue #2333 — evaluates `config/monitoring.php` thresholds in-repo.
 *
 * The checker only decides which alerts are active; delivery (log +
 * notification + heartbeat) belongs to the `ops:check` command. Every check
 * is guarded so one broken dependency cannot hide the others.
 */
class MonitoringChecker
{
    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_CRITICAL = 'critical';

    /**
     * @return list<array{key: string, severity: string, message: string}>
     */
    public function evaluate(?CarbonInterface $now = null): array
    {
        $now ??= now();

        $checks = [
            'failed_jobs' => fn (): ?array => $this->failedJobsAlert($now),
            'disk' => fn (): ?array => $this->diskAlert(),
            'certificate' => fn (): ?array => $this->certificateAlert(),
            'backup' => fn (): ?array => $this->backupAlert($now),
        ];

        $alerts = [];

        foreach ($checks as $key => $check) {
            try {
                $alert = $check();
            } catch (Throwable $exception) {
                $alert = $this->alert(
                    $key,
                    self::SEVERITY_CRITICAL,
                    sprintf('%s check failed: %s', $key, $exception->getMessage()),
                );
            }

            if ($alert !== null) {
                $alerts[] = $alert;
            }
        }

        return $alerts;
    }

    /**
     * @return array{key: string, severity: string, message: string}|null
     */
    protected function failedJobsAlert(CarbonInterface $now): ?array
    {
        if (! (bool) config('monitoring.failed_jobs.enabled', true)) {
            return null;
        }

        $threshold = max(1, (int) config('monitoring.failed_jobs.threshold', 1));
        $windowMinutes = max(1, (int) config('monitoring.failed_jobs.window_minutes', 15));
        $cutoff = $now->copy()->subMinutes($windowMinutes);

        $count = DB::table('failed_jobs')
            ->where('failed_at', '>=', $cutoff)
            ->count();

        if ($count < $threshold) {
            return null;
        }

        return $this->alert(
            'failed_jobs',
            self::SEVERITY_CRITICAL,
            sprintf(
                '%d failed job(s) in the last %d minutes (threshold %d).',
                $count,
                $windowMinutes,
                $threshold,
            ),
        );
    }

    /**
     * @return array{key: string, severity: string, message: string}|null
     */
    protected function diskAlert(): ?array
    {
        if (! (bool) config('monitoring.disk.enabled', true)) {
            return null;
        }

        $path = (string) config('monitoring.disk.path', storage_path());
        $usedPercent = $this->diskUsagePercent($path);

        if ($usedPercent === null) {
            return $this->alert(
                'disk',
                self::SEVERITY_CRITICAL,
                'Disk usage could not be determined for the configured path.',
            );
        }

        $warnPercent = (int) config('monitoring.disk.warn_percent', 85);
        $criticalPercent = (int) config('monitoring.disk.critical_percent', 95);

        if ($usedPercent >= $criticalPercent) {
            return $this->alert(
                'disk',
                self::SEVERITY_CRITICAL,
                sprintf('Disk usage is %d%% (critical threshold %d%%).', $usedPercent, $criticalPercent),
            );
        }

        if ($usedPercent >= $warnPercent) {
            return $this->alert(
                'disk',
                self::SEVERITY_WARNING,
                sprintf('Disk usage is %d%% (warning threshold %d%%).', $usedPercent, $warnPercent),
            );
        }

        return null;
    }

    protected function diskUsagePercent(string $path): ?int
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            return null;
        }

        return (int) round((($total - $free) / $total) * 100);
    }

    /**
     * @return array{key: string, severity: string, message: string}|null
     */
    protected function certificateAlert(): ?array
    {
        if (! (bool) config('monitoring.certificate.enabled', false)) {
            return null;
        }

        $host = trim((string) config('monitoring.certificate.host', ''));

        if ($host === '') {
            return $this->alert(
                'certificate',
                self::SEVERITY_WARNING,
                'Certificate check is enabled but MONITORING_CERT_HOST is not configured.',
            );
        }

        $port = (int) config('monitoring.certificate.port', 443);
        $days = $this->certificateDaysRemaining($host, $port);

        if ($days === null) {
            return $this->alert(
                'certificate',
                self::SEVERITY_WARNING,
                sprintf('Could not read the certificate expiry for %s:%d.', $host, $port),
            );
        }

        $warnDays = (int) config('monitoring.certificate.warn_days', 21);
        $criticalDays = (int) config('monitoring.certificate.critical_days', 7);

        if ($days <= $criticalDays) {
            return $this->alert(
                'certificate',
                self::SEVERITY_CRITICAL,
                sprintf('Certificate for %s expires in %d day(s) (critical threshold %d).', $host, $days, $criticalDays),
            );
        }

        if ($days <= $warnDays) {
            return $this->alert(
                'certificate',
                self::SEVERITY_WARNING,
                sprintf('Certificate for %s expires in %d day(s) (warning threshold %d).', $host, $days, $warnDays),
            );
        }

        return null;
    }

    protected function certificateDaysRemaining(string $host, int $port): ?int
    {
        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ]);

        $stream = @stream_socket_client(
            sprintf('ssl://%s:%d', $host, $port),
            $errorCode,
            $errorMessage,
            5,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($stream === false) {
            return null;
        }

        try {
            $params = stream_context_get_params($stream);
            $certificate = $params['options']['ssl']['peer_certificate'] ?? null;

            if (! $certificate instanceof OpenSSLCertificate) {
                return null;
            }

            $parsed = openssl_x509_parse($certificate);
            $validTo = $parsed['validTo_time_t'] ?? null;

            if (! is_int($validTo)) {
                return null;
            }

            return (int) floor(($validTo - time()) / 86400);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return array{key: string, severity: string, message: string}|null
     */
    protected function backupAlert(CarbonInterface $now): ?array
    {
        if (! (bool) config('monitoring.backup.enabled', true)) {
            return null;
        }

        $maxAgeHours = max(1, (int) config('monitoring.backup.max_age_hours', 26));

        $lastSuccess = BackupRun::query()
            ->where('status', BackupRun::STATUS_SUCCESS)
            ->orderByDesc('created_at')
            ->first();

        if ($lastSuccess === null || $lastSuccess->created_at === null) {
            return $this->alert(
                'backup',
                self::SEVERITY_CRITICAL,
                'No successful backup has been recorded.',
            );
        }

        $ageHours = ($now->getTimestamp() - $lastSuccess->created_at->getTimestamp()) / 3600;

        if ($ageHours <= $maxAgeHours) {
            return null;
        }

        return $this->alert(
            'backup',
            self::SEVERITY_CRITICAL,
            sprintf(
                'Last successful backup is %.1f hours old (limit %d hours).',
                $ageHours,
                $maxAgeHours,
            ),
        );
    }

    /**
     * @return array{key: string, severity: string, message: string}
     */
    protected function alert(string $key, string $severity, string $message): array
    {
        return [
            'key' => $key,
            'severity' => $severity,
            'message' => $message,
        ];
    }
}
