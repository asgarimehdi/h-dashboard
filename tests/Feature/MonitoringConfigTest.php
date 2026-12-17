<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Issue #2276 — alert thresholds live in config/monitoring.php, and the
 * production env template + operations docs must expose readiness, alerting
 * and Sentry activation without changing the safe defaults (Sentry stays off
 * until a DSN is configured; PII stays off).
 */
class MonitoringConfigTest extends TestCase
{
    public function test_monitoring_config_exposes_safe_alert_defaults(): void
    {
        $this->assertTrue((bool) config('monitoring.failed_jobs.enabled'));
        $this->assertSame(1, config('monitoring.failed_jobs.threshold'));
        $this->assertSame(15, config('monitoring.failed_jobs.window_minutes'));

        $this->assertTrue((bool) config('monitoring.disk.enabled'));
        $this->assertSame(storage_path(), config('monitoring.disk.path'));
        $this->assertSame(85, config('monitoring.disk.warn_percent'));
        $this->assertSame(95, config('monitoring.disk.critical_percent'));

        $this->assertFalse((bool) config('monitoring.certificate.enabled'));
        $this->assertSame('', config('monitoring.certificate.host'));
        $this->assertSame(443, config('monitoring.certificate.port'));
        $this->assertSame(21, config('monitoring.certificate.warn_days'));
        $this->assertSame(7, config('monitoring.certificate.critical_days'));

        $this->assertTrue((bool) config('monitoring.backup.enabled'));
        $this->assertSame(26, config('monitoring.backup.max_age_hours'));

        $this->assertTrue((bool) config('monitoring.scheduler.enabled'));
        $this->assertSame(15, config('monitoring.scheduler.stale_minutes'));
    }

    public function test_production_env_template_documents_sentry_and_monitoring_knobs(): void
    {
        $template = file_get_contents(base_path('.env.example.pgsql'));

        $this->assertIsString($template, '.env.example.pgsql must be readable');

        foreach ([
            'SENTRY_LARAVEL_DSN=',
            'SENTRY_TRACES_SAMPLE_RATE=',
            'SENTRY_PROFILES_SAMPLE_RATE=',
            'MONITORING_FAILED_JOBS_THRESHOLD=',
            'MONITORING_FAILED_JOBS_WINDOW_MINUTES=',
            'MONITORING_DISK_PATH=',
            'MONITORING_DISK_WARN_PERCENT=',
            'MONITORING_DISK_CRITICAL_PERCENT=',
            'MONITORING_CERT_ENABLED=',
            'MONITORING_CERT_HOST=',
            'MONITORING_CERT_PORT=',
            'MONITORING_CERT_WARN_DAYS=',
            'MONITORING_CERT_CRITICAL_DAYS=',
            'MONITORING_BACKUP_ENABLED=',
            'MONITORING_BACKUP_MAX_AGE_HOURS=',
            'MONITORING_SCHEDULER_ENABLED=',
            'MONITORING_SCHEDULER_STALE_MINUTES=',
        ] as $key) {
            $this->assertStringContainsString($key, $template, ".env.example.pgsql must expose {$key}");
        }

        $this->assertDoesNotMatchRegularExpression(
            '/^SENTRY_LARAVEL_DSN=\S+/m',
            $template,
            'Sentry must stay disabled by default (empty DSN) in the shipped template'
        );
    }

    public function test_config_keeps_sentry_disabled_and_pii_off_by_default(): void
    {
        $sentry = require base_path('config/sentry.php');

        $this->assertIsArray($sentry);
        $this->assertNull($sentry['dsn']);
        $this->assertFalse($sentry['send_default_pii']);
    }

    public function test_install_guide_and_operations_doc_cover_readiness_alerts_and_sentry(): void
    {
        $guide = file_get_contents(base_path('install-guid.md'));
        $doc = file_get_contents(base_path('docs/operations/monitoring.md'));

        $this->assertIsString($guide, 'install-guid.md must be readable');
        $this->assertIsString($doc, 'docs/operations/monitoring.md must be readable');

        foreach (['/up', '/ready', 'ops:check', 'sentry:test', 'SENTRY_LARAVEL_DSN', 'MONITORING_FAILED_JOBS_THRESHOLD', 'MONITORING_CERT_WARN_DAYS', 'docs/operations/monitoring.md'] as $needle) {
            $this->assertStringContainsString($needle, $guide, "install-guid.md must document {$needle}");
        }

        foreach (['/ready', '/up', 'failed_jobs', 'disk', 'certificate', 'ops:check', 'scheduler_heartbeats', 'sentry:test', 'send_default_pii', 'MONITORING_CERT_WARN_DAYS'] as $needle) {
            $this->assertStringContainsString($needle, $doc, "operations monitoring doc must document {$needle}");
        }
    }
}
