APP_NAME=h-dashboard
APP_ENV=local
APP_KEY=
APP_DEBUG=false
APP_URL=http://127.0.0.1:8000

# CSP (#1281): Report-Only until this is true. Production flips it at go-live —
# see install-guid.md §13. Run `php artisan config:clear` after changing it.
CSP_ENFORCING=false

# ── Trusted proxies (#855) ──
# Leave EMPTY for a direct nginx+FPM deployment — nothing is trusted, so a
# client-supplied X-Forwarded-Host/Proto/Port/Prefix is ignored.
# If a proxy (Cloudflare, a load balancer) IS in front of the app, pin its
# CIDR ranges here, comma-separated, e.g.:
#   TRUSTED_PROXIES=173.245.48.0/20,103.21.244.0/22
# Then run `php artisan config:clear` (or `optimize`): a cached config freezes
# this value at boot, so editing .env alone has no effect.
TRUSTED_PROXIES=
# Hostnames this app answers for, comma-separated. Used as the trustHosts()
# allowlist that makes a wrong TRUSTED_PROXIES fail closed. Defaults to APP_URL
# when left empty — set it explicitly in production if you serve other names.
TRUSTED_HOSTS=
# ── Map gateway ──
# All map services share one gateway host and scheme. Change these two values
# when the gateway address or transport changes (for example, http -> https).
MAP_SERVER_IP=127.0.0.1
MAP_SERVER_SCHEME=http

# Each service has its own gateway port and path prefix.
MAP_TILES_PORT=8080
MAP_TILES_PATH=/tiles

MAP_ROUTING_PORT=8080
MAP_ROUTING_PATH=/routing

MAP_GEOCODING_PORT=8080
MAP_GEOCODING_PATH=/nominatim

# Optional legacy/custom tile URL override. Leave empty to use MAP_SERVER_*
# together with MAP_TILES_PORT and MAP_TILES_PATH.
TILE_URL_TEMPLATE=
APP_LOCALE=fa
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=en_US

APP_MAINTENANCE_DRIVER=file
# APP_MAINTENANCE_STORE=database

PHP_CLI_SERVER_WORKERS=4

BCRYPT_ROUNDS=12

# ── Logging (#2277) ──
# Production profile: rotate daily under storage/logs/laravel-YYYY-MM-DD.log,
# delete files older than LOG_DAILY_DAYS (0 is clamped to 1), and keep the
# level at info so debug payloads stay out of production logs. A local/demo
# install may lower LOG_LEVEL or switch LOG_STACK to single.
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=info
LOG_DAILY_DAYS=14

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=h_dashboard
DB_USERNAME=h_dashboard
DB_PASSWORD=<same-as-dev>
DB_ROOT_PASSWORD=<same-as-dev>

# Application timezone (display layer). PostgreSQL keeps UTC for storage;
# convert to Tehran/Jalali in code via morilog/jalali & hekmatinasser/verta.
APP_TIMEZONE=Asia/Tehran

SESSION_LIFETIME=120
# Session payload encryption — keep identical across every env template (#1998).
SESSION_ENCRYPT=true
# Session Secure flag DERIVES from the request scheme when unset (startup-safe
# on every server): https requests — direct nginx/fastcgi HTTPS, or
# X-Forwarded-Proto:https from a proxy pinned in TRUSTED_PROXIES — mark the
# cookie Secure automatically; plaintext dev servers (`php artisan serve`,
# e2e on :8001) keep a usable non-Secure cookie so login cannot hit the 419
# "Page Expired" wall (the forced-true regression from #1003). Force `true`
# only when Secure is needed despite an unpinned proxy chain. Pinned behavior:
# config/session.php + tests/Feature/SessionCookieSecureTest.php.
# SESSION_SECURE_COOKIE=true
SESSION_PATH=/
SESSION_DOMAIN=null

# Sanctum (web session + bearer API)
# Extra stateful origins only (comma-separated); the request host and APP_URL
# host are always stateful (#1532). Leave empty in production unless an extra
# origin (for example a separate frontend host) needs cookie auth.
SANCTUM_STATEFUL_DOMAINS=
SANCTUM_TOKEN_EXPIRATION=1440
SANCTUM_MAX_TOKENS_PER_USER=10

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local


# CACHE_PREFIX=

MEMCACHED_HOST=127.0.0.1

#REDIS_CLIENT=phpredis


# MAIL_MAILER=log
# MAIL_SCHEME=null
# MAIL_HOST=127.0.0.1
# MAIL_PORT=2525
# MAIL_USERNAME=null
# MAIL_PASSWORD=null
# MAIL_FROM_ADDRESS="hello@example.com"
# MAIL_FROM_NAME="${APP_NAME}"

# AWS_ACCESS_KEY_ID=
# AWS_SECRET_ACCESS_KEY=
# AWS_DEFAULT_REGION=us-east-1
# AWS_BUCKET=
# AWS_USE_PATH_STYLE_ENDPOINT=false

VITE_APP_NAME="${APP_NAME}"
VITE_HOST=localhost
VITE_PORT=5173
#OCTANE_SERVER=frankenphp

CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis

REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=<same-as-dev>

# ── Presentation edition feature switches (#2411) ──
# Tickets and Zabbix are disabled by default on the presentation edition:
# disabled modules answer 404 on web, API and Livewire, hide their menu/help
# /widget entries and register no scheduled jobs. Code, tables and permissions
# are kept — set a flag to true and run `php artisan config:clear` to
# re-enable that module.
FEATURE_TICKETS=false
FEATURE_ZABBIX=false

# Zabbix API (IT Monitoring) — only synced while FEATURE_ZABBIX=true.
ZABBIX_URL=http://127.0.0.1:8443/api_jsonrpc.php
ZABBIX_TOKEN=
# Traffic item IDs — numeric Zabbix "itemid" for outbound / inbound interfaces.
# Unset, the 5-minute sync records a failed run and the dashboard banner flags it.
ZABBIX_OUT_ITEM_ID=<item-id>
ZABBIX_IN_ITEM_ID=<item-id>

# ── Sentry (production only) ──
# Leave the DSN empty to keep Sentry disabled (no external traffic). See
# install-guid.md §14 and docs/operations/monitoring.md before enabling it.
SENTRY_LARAVEL_DSN=
SENTRY_TRACES_SAMPLE_RATE=0.2
SENTRY_PROFILES_SAMPLE_RATE=0.1

# ── Monitoring alert thresholds (#2276/#2333) ──
# Evaluated by the scheduled `php artisan ops:check`; see docs/operations/monitoring.md.
MONITORING_FAILED_JOBS_ENABLED=true
MONITORING_FAILED_JOBS_THRESHOLD=1
MONITORING_FAILED_JOBS_WINDOW_MINUTES=15
MONITORING_DISK_ENABLED=true
MONITORING_DISK_PATH=
MONITORING_DISK_WARN_PERCENT=85
MONITORING_DISK_CRITICAL_PERCENT=95
MONITORING_CERT_ENABLED=false
MONITORING_CERT_HOST=
MONITORING_CERT_PORT=443
MONITORING_CERT_WARN_DAYS=21
MONITORING_CERT_CRITICAL_DAYS=7
MONITORING_BACKUP_ENABLED=true
MONITORING_BACKUP_MAX_AGE_HOURS=26
MONITORING_SCHEDULER_ENABLED=true
MONITORING_SCHEDULER_STALE_MINUTES=15

# Off-host backup copy (issue #2270). Set BACKUP_OFFHOST_DISK to a configured
# filesystem disk name (for example `s3`, or a custom disk in
# config/filesystems.php) to copy every completed archive automatically after
# backup. Leave empty for local-only backups. Disk credentials stay in that
# disk's own env vars (for example AWS_ACCESS_KEY_ID / AWS_SECRET_ACCESS_KEY /
# AWS_BUCKET) and never belong in code.
BACKUP_OFFHOST_DISK=
BACKUP_OFFHOST_PATH=backups
