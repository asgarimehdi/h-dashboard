# Readiness, Alerting and Sentry Operations

Issue #2276 closes the operational monitoring gap from the #2268 audit:
`/up` remains a boot check, a real `/ready` probe checks the runtime
dependencies, alert thresholds live in `config/monitoring.php`, and Sentry is
documented for production activation without turning it on by default.

## Readiness and liveness

| Endpoint | Purpose | Healthy response | Depends on DB/Redis/queue? |
|---|---|---|---|
| `/up` | Liveness / boot check | `200`, `{"status":"up"}` with `Accept: application/json` | No |
| `/ready` | Readiness probe | `200`, `{"status":"ok","checks":{...}}` | Yes |

`GET /ready` is registered outside the `web` middleware group (no session or
cookie work before the Redis check) and checks:

- `database` — `SELECT 1` on the default database connection;
- `redis` — `PING` on the default Redis connection;
- `queue` — size of the default queue connection (in production this is Redis).

A failing check answers **503** with generic booleans only:

```json
{"status":"unavailable","checks":{"database":true,"redis":false,"queue":true}}
```

The response never includes exception messages, SQLSTATEs, hostnames,
credentials, DSNs, paths or stack traces — even when `APP_DEBUG=true`. Keep the
probe public (or restrict it at the reverse proxy) and use it from the load
balancer or an uptime checker:

```bash
curl -fsS http://127.0.0.1/ready
curl -fsS -H 'Accept: application/json' http://127.0.0.1/up
```

Liveness must stay a shallow boot check: if the database is down, `/ready`
returns 503 while `/up` still returns 200 so the process is not restarted
pointlessly. During `artisan down` the maintenance middleware answers `/ready`
with 503; `/up` remains reachable.

## Alert configuration

`config/monitoring.php` is the single source of truth for the thresholds an
external monitoring runner (cron, systemd timer or the hospital monitoring
stack) compares against. All keys are env-overridable; defaults are conservative
and contain no secrets.

| Alert | Config keys / env | Default | Meaning |
|---|---|---|---|
| Failed queue jobs | `monitoring.failed_jobs.threshold`, `MONITORING_FAILED_JOBS_THRESHOLD` | `1` | Alert when failed jobs in the window reach this count |
| Failed-job window | `monitoring.failed_jobs.window_minutes`, `MONITORING_FAILED_JOBS_WINDOW_MINUTES` | `15` | Look-back window in minutes |
| Disk warning | `monitoring.disk.warn_percent`, `MONITORING_DISK_WARN_PERCENT` | `85` | Warning at this used percentage |
| Disk critical | `monitoring.disk.critical_percent`, `MONITORING_DISK_CRITICAL_PERCENT` | `95` | Critical at this used percentage |
| Disk path | `monitoring.disk.path`, `MONITORING_DISK_PATH` | `storage_path()` | Filesystem/volume to watch |
| Certificate | `monitoring.certificate.enabled`, `MONITORING_CERT_ENABLED` | `false` | Enable after configuring the TLS host/port |
| Certificate host/port | `MONITORING_CERT_HOST`, `MONITORING_CERT_PORT` | empty / `443` | Hostname served by the certificate |
| Certificate warning | `monitoring.certificate.warn_days`, `MONITORING_CERT_WARN_DAYS` | `21` | Warn when fewer days remain |
| Certificate critical | `monitoring.certificate.critical_days`, `MONITORING_CERT_CRITICAL_DAYS` | `7` | Critical when fewer days remain |

Set the matching variables in `.env`, then rebuild the cached config
(`php artisan config:clear && php artisan optimize`). The runner is operator
owned; the repository ships the thresholds, not outbound notification secrets.

### Failed jobs

```sql
SELECT count(*) FROM failed_jobs
WHERE failed_at >= now() - interval '15 minutes';
```

Compare the count with `MONITORING_FAILED_JOBS_THRESHOLD` (1 by default) and
route the alert to the same on-call channel as the readiness probe. Inspect a
sample with `php artisan queue:failed --json` (do not paste payloads or
exception traces into a ticket — they can contain personal data).

### Disk

```bash
df -Pk "$MONITORING_DISK_PATH" | awk 'NR==2 {gsub("%","",$5); print $5}'
```

Alert at `MONITORING_DISK_WARN_PERCENT` (85) and page at
`MONITORING_DISK_CRITICAL_PERCENT` (95). `storage/logs/laravel.log` and the
local backup archives under `storage/app/private/backup/` share this volume.

### Certificate expiry

Enable the check with `MONITORING_CERT_ENABLED=true` and set
`MONITORING_CERT_HOST` (plus `MONITORING_CERT_PORT` if not 443). With
`MONITORING_CERT_WARN_DAYS=21`:

```bash
openssl s_client -connect "$MONITORING_CERT_HOST:$MONITORING_CERT_PORT" \
  -servername "$MONITORING_CERT_HOST" </dev/null 2>/dev/null \
  | openssl x509 -noout -checkend $((MONITORING_CERT_WARN_DAYS * 86400))
```

A non-zero exit means the certificate expires within the warning window; repeat
with `MONITORING_CERT_CRITICAL_DAYS` for the critical alert.

## Sentry activation

Sentry is installed but **disabled by default**: `SENTRY_LARAVEL_DSN` is empty
in the shipped templates and `config/sentry.php` keeps `send_default_pii` false.
With an empty DSN no external request is made (offline deployments stay
offline).

To enable it in production:

1. Create a Sentry project and put its DSN in `.env` (never commit it; keep
   `.env` mode `600`):

   ```ini
   SENTRY_LARAVEL_DSN=https://<key>@<host>/<project>
   SENTRY_TRACES_SAMPLE_RATE=0.2
   SENTRY_PROFILES_SAMPLE_RATE=0.1
   ```

2. Keep `send_default_pii` **false** in `config/sentry.php`; the app sends
   exception context, not patient/person PII.
3. Rebuild cached config and send a test event:

   ```bash
   php artisan config:clear && php artisan optimize
   php artisan sentry:test
   ```

`Integration::handles()` in `bootstrap/app.php` captures unhandled exceptions,
and explicit `report($e)` calls (for example backup bookkeeping failures) reach
Sentry once the DSN is set. Disable by clearing `SENTRY_LARAVEL_DSN` and
rebuilding the config.
