# Installation Guide — Health Dashboard (Nginx + PHP-FPM)

Full setup guide for deploying **h-dashboard** (Laravel 13 + Livewire 4) on a bare
Ubuntu server with native **nginx** and **PHP-FPM**. PostgreSQL (PostGIS) and Redis
run in Docker via the bundled compose file — only web/PHP run on the host.

Tested on: Ubuntu with PHP 8.5.x, nginx 1.2x, Docker Compose v2.

---

## 1. Requirements

| Component | Version |
|---|---|
| OS | Ubuntu 22.04 / 24.04 / newer |
| PHP | ^8.4.1 (tested on 8.5.x) |
| Composer | 2.x |
| Node + npm | Node 24+ (builds Vite assets only) |
| PostgreSQL | 16 **with PostGIS 3.4** (via Docker) |
| Redis | recent, password-protected (via Docker) |

> **Node 20 is not the reference version.** CI never runs it — every pinned `node-version` in this repo is `'24'` — and no `engines` field, `.nvmrc`, or other pin in the repo supports Node 20. The reference version is Node 24, the one CI pins (`node-version: '24'`).

---

## 2. Install system packages

On Ubuntu releases where PHP 8.5 is not in the default repos, add the Ondrej PPA:

```bash
sudo add-apt-repository -y ppa:ondrej/php
sudo apt-get update
```

> On very new Ubuntu releases `php8.5` may already be in `universe` — skip the PPA.

Install nginx + FPM + all extensions the app needs:

```bash
sudo apt-get install -y \
    nginx \
    php8.5-fpm php8.5-cli \
    php8.5-common php8.5-mbstring php8.5-xml php8.5-curl php8.5-zip \
    php8.5-gd php8.5-intl php8.5-bcmath php8.5-opcache \
    php8.5-pgsql php8.5-redis \
    unzip git curl
```

> **Do not forget `php8.5-gd` and `php8.5-redis`.**
> - `gd` — hard requirement of `phpoffice/phpspreadsheet` (Excel import/export);
>   composer will refuse to resolve dependencies without it.
> - `redis` — the app uses the `phpredis` client by default
>   (`config/database.php` → `REDIS_CLIENT=phpredis`). Without it Laravel
>   cannot reach Redis at all (cache/session/queue all fail).

Verify:

```bash
php -v                                # expect 8.5.x
php -m | grep -E '^(gd|redis|pdo_pgsql|mbstring|zip)$'
```

---

## 3. Get the code

Use a dedicated service account (substitute your own username throughout):

```bash
sudo adduser --disabled-password --gecos "" dashboard
sudo usermod -aG docker dashboard     # only if it should manage compose
sudo su - dashboard
git clone https://github.com/asgarimehdi/h-dashboard.git h-dashboard
cd h-dashboard
git checkout beta
```

---

## 4. Install dependencies

### PHP (Composer)

```bash
# if composer is missing:
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer

composer install --no-dev --optimize-autoloader
```

### Frontend assets

```bash
npm ci          # or: npm install
npm run build   # produces public/build/manifest.json — REQUIRED
```

> If `public/build/manifest.json` is missing, every page returns
> **500 — Vite manifest not found**. Always build after deploys.

---

## 5. Database + Redis (Docker)

The repo ships `docker-compose-pgsql-.yml` (PostGIS 16-3.4 and Redis). The
compose file interpolates `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` and
`REDIS_PASSWORD` from `.env`, so complete §6 first — create `.env` and replace
the template passwords **before** the first `up`. The optional pgAdmin /
phpRedisAdmin UIs are **not** started by default — they live in
`docker-compose-pgsql-tools.yml` behind the explicit `tools` profile.

> **Postgres password gotcha:** `POSTGRES_PASSWORD` only applies on FIRST init
> of the `postgis_data` volume. To change it on an existing volume:
>
> ```bash
> docker exec -it h-dashboard-postgis psql -U <user> -d <db> \
>   -c "ALTER USER <user> WITH PASSWORD '<new>';"
> ```

Once §6 has created and edited `.env`, start the stack there (before
`php artisan migrate`).

**Redis durability and memory (#2334).** Redis holds cache, sessions and the
queue, so `docker-compose-pgsql-.yml` runs it with `--appendonly yes
--appendfsync everysec` and a bounded `--maxmemory` (default `256mb`, tune via
`REDIS_MAXMEMORY`) using `--maxmemory-policy volatile-lru`. AOF trades disk
space and fsync I/O for durability: a crash loses at most about one second of
writes instead of everything since the last RDB snapshot. `volatile-lru`
evicts only keys carrying a TTL — cache entries and sessions — under memory
pressure, while non-expiring queue keys are protected; if queue backlog alone
fills `maxmemory`, writes fail rather than silently dropping queued jobs, so
size the cap for your job volume and monitor used memory. Existing deployments
that need a different cap can set `REDIS_MAXMEMORY` in the shell environment
when running compose.

**Optional admin UIs.** To use pgAdmin or phpRedisAdmin, opt in with the tools
override and set `PGADMIN_DEFAULT_PASSWORD` (required; there is no default):

```bash
PGADMIN_DEFAULT_PASSWORD='<choose-a-strong-password>' \
  docker compose -f docker-compose-pgsql-.yml \
    -f docker-compose-pgsql-tools.yml --profile tools up -d
```

Both UIs bind to `127.0.0.1` only. Leave the tools profile disabled on
production hosts unless you need it.

---

## 6. Configure the environment

```bash
cp .env.example.pgsql .env
nano .env
```

> **Change the template passwords before the first `up`.** `.env.example.pgsql`
> is a template: `DB_PASSWORD`, `DB_ROOT_PASSWORD` and `REDIS_PASSWORD` ship
> with the **same** placeholder value, and that value is committed to this
> public repository — treat it as public, not as a secret. Replace all three
> with values of your own; they may stay equal to each other, but none may
> remain the template value. `POSTGRES_PASSWORD` only applies on the first init
> of the `postgis_data` volume (see §5), so change it now or not at all.
>
> The compose files publish every port on **127.0.0.1 only**: Postgres and Redis
> — plus pgAdmin and phpRedisAdmin when the optional tools override is enabled —
> are reachable from this host and not from the LAN.
> To expose one on purpose, change its mapping in your local copy to
> `0.0.0.0:<host>:<container>` — do not commit that change.

Key values:

```ini
APP_NAME=h-dashboard
APP_ENV=production
APP_DEBUG=false
APP_URL=http://your-host.example.com        # canonical public URL
CSP_ENFORCING=false                          # flip to true at go-live — see §13

# Logging (#2277): daily rotation, bounded retention, info level.
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=info
LOG_DAILY_DAYS=14

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=h_dashboard
DB_USERNAME=...
DB_PASSWORD=...

CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=<password from compose env>

FEATURE_TICKETS=false      # presentation edition default; true re-enables Tickets
FEATURE_ZABBIX=false       # presentation edition default; true re-enables Zabbix

ZABBIX_URL=http://127.0.0.1:8443/api_jsonrpc.php
ZABBIX_TOKEN=...
ZABBIX_OUT_ITEM_ID=...    # Zabbix itemid — outbound interface
ZABBIX_IN_ITEM_ID=...     # Zabbix itemid — inbound interface

SENTRY_LARAVEL_DSN=       # empty = disabled; activation in §14
MONITORING_FAILED_JOBS_THRESHOLD=1
MONITORING_CERT_WARN_DAYS=21

# ── Map gateway (#2194) ──
# One host and scheme for tiles, routing and geocoding; each service adds its
# own gateway port and path prefix. Change MAP_SERVER_SCHEME to https once.
MAP_SERVER_IP=127.0.0.1
MAP_SERVER_SCHEME=http
MAP_TILES_PORT=8080
MAP_TILES_PATH=/tiles
MAP_ROUTING_PORT=8080
MAP_ROUTING_PATH=/routing
MAP_GEOCODING_PORT=8080
MAP_GEOCODING_PATH=/nominatim
# Optional tile override (public OSM or a same-origin proxy). Leave EMPTY to
# use the shared Gateway; only a non-empty value overrides it.
TILE_URL_TEMPLATE=

# Off-host backup copy (#2270) — a disk name from config/filesystems.php;
# empty = local-only. Credentials stay in the disk's own env vars.
BACKUP_OFFHOST_DISK=
BACKUP_OFFHOST_PATH=backups
```

`ZABBIX_OUT_ITEM_ID` / `ZABBIX_IN_ITEM_ID` feed the 5-minute traffic sync; with
either unset the sync records a failed run and the dashboard sync banner flags
it. The `/it/networks` and `/it/wireless` widgets read the item IDs registered
in `zabbix_devices` instead (#1621).

**Presentation edition switches (#2411).** `FEATURE_TICKETS` and
`FEATURE_ZABBIX` default to `false` on the `preview` branch. A disabled module
answers 404 on every web, API and Livewire path (not merely hidden links), hides
its menu/help/widget entries, and registers no scheduled jobs (`zabbix:sync`
is a no-op, `maintenance:generate-due` skips ticket generation, daily reports
carry no ticket counts). `ZABBIX_*` settings stay dormant while Zabbix is off.
Code, tables and permissions are kept: set `FEATURE_TICKETS=true` /
`FEATURE_ZABBIX=true` and run `php artisan config:clear` (or `optimize`) to
re-enable a module.

**Logging and retention (#2277).** `.env.example.pgsql` ships the production
profile shown above: the `daily` channel writes `storage/logs/laravel-YYYY-MM-DD.log`
and deletes files older than `LOG_DAILY_DAYS` (a `0` is clamped to `1` so
retention is always bounded), and `LOG_LEVEL=info` keeps debug payloads out of
production logs. The application rotates and prunes its own log, so no external
`logrotate` entry is needed for `storage/logs/`. The `config/logging.php`
fallback enforces the same `daily` + `info` defaults for `APP_ENV=production`
when the `LOG_*` keys are absent; any `LOG_STACK`/`LOG_LEVEL` set explicitly in
`.env` still wins, so an existing deployment that still sets `LOG_STACK=single`
or `LOG_LEVEL=debug` must update `.env` and run `php artisan config:clear`.

`APP_URL` is the canonical public URL — it no longer has to equal the host the
browser uses. The GIS map and the Zabbix charts call `/api/*` with the session
cookie, and Sanctum always trusts the incoming request host plus the `APP_URL`
host (`config/sanctum.php`, #1532); `SANCTUM_STATEFUL_DOMAINS` only adds extra
origins. A deployment served from `http://sad1:8000` with a different `APP_URL`
needs no cookie-domain change — after deploying, run `php artisan config:clear`.

`SESSION_SECURE_COOKIE` is deliberately absent from this block — leave it
**unset**: `Secure` is then derived from the request scheme, which is correct on
the plain-`http` nginx block in §8 and on HTTPS alike. Force
`SESSION_SECURE_COOKIE=true` **only** when TLS terminates at a proxy that is not
pinned in `TRUSTED_PROXIES` (#855); forced on a plain-`http` deployment it
reproduces the #1003 419 "Page Expired" login wall. The full rationale sits
beside the key in `.env.example.pgsql` — read it there instead of duplicating it
here. It is checked again at go-live in §13.4.

Start the stack now that `.env` exists with your passwords:

```bash
docker compose -f docker-compose-pgsql-.yml up -d
docker ps     # wait until h-dashboard-postgis shows (healthy)
```

> Re-running `up` after editing `.env` does not re-apply `POSTGRES_PASSWORD` to
> an existing `postgis_data` volume (see §5) — change passwords here, before
> the first start.

Initialize the app:

```bash
php artisan key:generate --force
php artisan migrate --force
php artisan db:seed --force
```

---

## 7. Storage permissions

`storage/` and `bootstrap/cache/` must be writable by whoever runs BOTH artisan
(CLI) and PHP-FPM.

**Recommended (single-app server): run PHP-FPM as the code owner** (see §9).
Then plain ownership is enough:

```bash
chown -R dashboard:dashboard storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod g+s {} +   # setgid: future files inherit group
```

**Alternative (keep `www-data`):** give both users permanent access with POSIX
ACLs — default ACLs apply to every future file regardless of umask:

```bash
sudo apt-get install -y acl
sudo setfacl -R   -m u:dashboard:rwx,u:www-data:rwX storage bootstrap/cache
sudo setfacl -R -d -m u:dashboard:rwx,u:www-data:rwX storage bootstrap/cache
```

> **Warning:** mixing chown/chmod rounds WITHOUT ACLs keeps breaking — whoever
> writes last owns the compiled-view cache and locks the other side out.
> Classic symptom: `tempnam(): file created in the system's temporary directory`
> → HTTP 500 on the first authenticated page (Livewire compiles views on demand).

---

## 8. Nginx site

Create `/etc/nginx/sites-available/h-dashboard.conf`:

```nginx
server {
    listen 80;
    server_name your-host.example.com 192.168.x.x;

    # Excel/CSV imports can be large — otherwise uploads fail with 413
    client_max_body_size 64M;

    root /home/dashboard/h-dashboard/public;   # adjust to your path
    index index.php;

    charset utf-8;

    # Compression (#1181). font/woff2 is deliberately absent from gzip_types:
    # woff2 is already compressed, so gzipping it only burns CPU.
    gzip on;
    gzip_vary on;
    gzip_comp_level 5;
    gzip_min_length 1024;
    gzip_types
        text/plain text/css text/xml text/javascript
        application/javascript application/json application/xml
        image/svg+xml;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_page 404 /index.php;

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    # never serve dotfiles
    location ~ /\.(?!well-known).* {
        deny all;
    }

    # Static assets (#1181).
    #
    # `add_header` does NOT inherit: a location that declares its own
    # `add_header` discards every `add_header` of the enclosing server block.
    # Each location below therefore repeats `X-Content-Type-Options: nosniff` —
    # without that repetition the static assets would ship without it, and the
    # PHP SecurityHeaders middleware cannot cover them because they never pass
    # through PHP.
    #
    # `X-Frame-Options` is deliberately NOT added here or at server level
    # (#1571). It is owned by the SecurityHeaders middleware on web responses,
    # and nginx `add_header` APPENDS rather than replaces: adding it here would
    # ship a duplicate (`DENY` from the app, `SAMEORIGIN` from nginx) on every
    # page the middleware covers.
    #
    # Vite emits CONTENT-HASHED filenames under /build/assets, so the content
    # never changes under the same URL: cache it for a year and never
    # revalidate. `expires` is deliberately absent here — combined with an
    # `add_header Cache-Control` it would emit TWO Cache-Control headers.
    location ^~ /build/assets/ {
        add_header Cache-Control "public, max-age=31536000, immutable" always;
        add_header X-Content-Type-Options nosniff;
    }

    # These paths are NOT hashed: a deploy can replace their content under the
    # same URL, so they get a short TTL and NO `immutable` — a stale copy must
    # not outlive the next deploy. Kept after the two regex locations above
    # because nginx tries regex locations in the order they appear.
    location ~* ^/(?:js|css|icons|fonts)/ {
        expires 1d;
        add_header X-Content-Type-Options nosniff;
    }

    add_header X-Content-Type-Options nosniff;
}
```

> **The compression and cache headers above only take effect once the operator
> reloads nginx** (`nginx -s reload`, or `sudo systemctl reload nginx` as in
> the next step). Editing the file changes nothing on a running server — until
> the reload, nginx keeps serving the previous configuration.

Enable and reload:

```bash
sudo ln -sfn /etc/nginx/sites-available/h-dashboard.conf /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default      # drop the welcome page
sudo nginx -t && sudo systemctl reload nginx
```

If the docroot lives under `/home/<user>`, nginx must be able to traverse it:

```bash
chmod o+x /home/dashboard
```

---

## 9. PHP-FPM pool

Edit `/etc/php/8.5/fpm/pool.d/www.conf`.

**Option A — single-purpose server (recommended): workers run as the app user**

```ini
user = dashboard
group = dashboard
listen = /run/php/php8.5-fpm.sock
listen.owner = www-data          ; socket must stay readable by nginx
listen.group = www-data
```

With A there is exactly one owner of `storage/` — CLI and web can never lock
each other out.

**Option B — shared server: keep `www-data`**

Leave `user/group = www-data`, but then you MUST use the ACL setup from §7 and
run artisan cache commands consistently (ideally `sudo -u www-data php artisan ...`).

Apply and verify:

```bash
sudo systemctl restart php8.5-fpm nginx
ps -o user= -C php-fpm8.5 | sort | uniq -c   # worker user should be "dashboard"
```

---

## 10. Production caches

```bash
php artisan optimize     # config + routes + views + events
```

Re-run after every deploy. After changing `.env`:
`php artisan config:clear && php artisan optimize`.

---

## 11. Queue workers + scheduler

The app pins its long-running jobs to their own queue connections
(`#[Connection('redis-maintenance')]` and `#[Connection('redis-reports')]` in
`app/Jobs/`), and each of those connections pushes onto its own Redis list
(`queues:maintenance`, `queues:reports`) — the default worker never reads them.
**All three connections need a worker**: without the second and third, retention
and the daily reports are pushed and then never executed.

`--timeout` is only the fallback for a job that does not declare its own
`$timeout` (Laravel always prefers the job's property). Keep it **below** the
connection's `retry_after`, because Redis reserves a job for `retry_after`
seconds: if that window closes while the first attempt is still running, a
second worker picks the same job up and the work runs twice.

| Service | Connection | Serves | `retry_after` | `--timeout` |
|---|---|---|---|---|
| `h-dashboard-queue` | `redis` | Zabbix sync (when enabled), notifications | 90s | 60s |
| `h-dashboard-queue-maintenance` | `redis-maintenance` | activity-log + notification retention | 360s | 300s |
| `h-dashboard-queue-reports` | `redis-reports` | daily reports | 660s | 600s |

Create `/etc/systemd/system/h-dashboard-queue.service`:

```ini
[Unit]
Description=h-dashboard queue worker
After=network.target docker.service

[Service]
User=dashboard
Restart=always
RestartSec=3
WorkingDirectory=/home/dashboard/h-dashboard
ExecStart=/usr/bin/php artisan queue:work redis --sleep=3 --tries=3 --max-time=3600 --timeout=60

[Install]
WantedBy=multi-user.target
```

Create `/etc/systemd/system/h-dashboard-queue-maintenance.service`:

```ini
[Unit]
Description=h-dashboard retention queue worker
After=network.target docker.service

[Service]
User=dashboard
Restart=always
RestartSec=3
WorkingDirectory=/home/dashboard/h-dashboard
ExecStart=/usr/bin/php artisan queue:work redis-maintenance --sleep=3 --tries=3 --max-time=3600 --timeout=300

[Install]
WantedBy=multi-user.target
```

Create `/etc/systemd/system/h-dashboard-queue-reports.service`:

```ini
[Unit]
Description=h-dashboard reports queue worker
After=network.target docker.service

[Service]
User=dashboard
Restart=always
RestartSec=3
WorkingDirectory=/home/dashboard/h-dashboard
ExecStart=/usr/bin/php artisan queue:work redis-reports --sleep=3 --tries=3 --max-time=3600 --timeout=600

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now h-dashboard-queue h-dashboard-queue-maintenance h-dashboard-queue-reports
```

Scheduler cron (`crontab -e` as the app user) — runs recurring todos, due
maintenance, archives, daily reports, Zabbix sync (the sync is registered only
while `FEATURE_ZABBIX=true`):

```cron
* * * * * cd /home/dashboard/h-dashboard && php artisan schedule:run >> storage/logs/scheduler.log 2>&1
```

The scheduler now also runs `php artisan ops:check` every five minutes
(issue #2333): it evaluates the `MONITORING_*` thresholds, writes alerts to the
Laravel log and admin bell notifications, and updates the `scheduler_heartbeats`
row (`task = ops:check`). Check that heartbeat after §12/§14 to confirm the
scheduler is alive.

---

## 12. Verify

```bash
curl -I http://localhost/            # expect 302 -> /login (auth guard)
curl -I http://localhost/login       # expect 200
curl -I http://localhost/build/manifest.json   # expect 200
curl -fsS -H 'Accept: application/json' http://localhost/up      # liveness (boot check)
curl -fsS http://localhost/ready     # readiness (DB, Redis, queue) — see §14
tail -f storage/logs/laravel-*.log  # daily-rotated log; watch for errors while you log in via browser
df -h /home/dashboard/h-dashboard/storage  # log retention must keep this from filling up
systemctl status nginx php8.5-fpm h-dashboard-queue h-dashboard-queue-maintenance h-dashboard-queue-reports
docker ps                            # postgis healthy, redis up
```

Then log in through a browser at `/login`. The form asks for the **national
code** (`n_code`), not an email address: `users` has no `email` column
(`database/migrations/2025_03_20_000006_create_users_table.php:11-23`) and both
login paths key on `n_code` (web: `resources/views/livewire/auth/login.blade.php:41`;
API: `POST /api/login`, `routes/api.php:30-38`).

- **Non-production install** (the template's default `APP_ENV=local`): the seed
  creates three demo accounts in `database/seeders/UsersTableSeeder.php`, the
  device-derived staff accounts from
  `database/seeders/PersonUserFromDeviceSeeder.php`, and demo
  tickets/todos/activity rows. `RoleSeeder` gives user ids 1–3 the `admin`
  role. Log in with one of the demo national codes and the shared demo
  password defined in `UsersTableSeeder`. These are demo credentials only:
  never seed a production database this way, never reuse that password, and
  treat the seeders' values as public.
- **Production install** (`APP_ENV=production`): **the seed is reference data
  only.** `UsersTableSeeder`, `PersonUserFromDeviceSeeder`, `TicketSeeder`,
  `TodoSeeder` and `ActivityLogSeeder` each refuse to run in production
  (`isAllowed()`), so the seed creates **zero user/staff accounts** and
  **zero demo tickets/todos/activity rows** — also on every re-seed. Reference
  data (boundaries, lookups, unit types/units, persons, diseases, hardware and
  Zabbix devices) still seeds, and `RoleSeeder` still creates the roles and
  permissions; it no longer promotes user ids 1–3 in production, so a re-seed
  cannot grant `admin` to an existing account. Consequently the seed creates
  **no administrator**. There is **no in-repo artisan command** for that yet.
  Provision the administrator out of band before §13 (the go-live soak needs a
  login), from the app root with the deployment's `.env`. Note that
  `php artisan tinker` is **not** available here: §4 installs `--no-dev` and
  `laravel/tinker` is a dev dependency.

  ```bash
  read -rsp 'admin national code: ' ADMIN_N_CODE; echo
  read -rsp 'admin password: ' ADMIN_PASSWORD; echo
  read -rsp 'admin unit id: ' ADMIN_UNIT_ID; echo
  ADMIN_N_CODE="$ADMIN_N_CODE" ADMIN_PASSWORD="$ADMIN_PASSWORD" ADMIN_UNIT_ID="$ADMIN_UNIT_ID" php -r '
  require "vendor/autoload.php";
  $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  $person = App\Models\Person::where("n_code", getenv("ADMIN_N_CODE"))->firstOrFail();
  $user = App\Models\User::create(["n_code" => $person->n_code, "password" => getenv("ADMIN_PASSWORD")]);
  $user->assignRole("admin");
  $user->setPrimaryUnit((int) getenv("ADMIN_UNIT_ID"));
  echo "admin created: user #{$user->id}\n";
  '
  unset ADMIN_PASSWORD ADMIN_N_CODE ADMIN_UNIT_ID
  ```

  The `persons` row must exist first: `users.n_code` is a foreign key to
  `persons.n_code` with `ON DELETE RESTRICT`. The account also needs a unit
  membership: `AccessService::accessibleUnitIds()` reads scope from `user_units`
  only and returns `[]` — the account sees nothing — without one.
  `setPrimaryUnit()` writes that `user_units` row; pass the unit the
  administrator should manage.

After logging in, open a few pages — especially `/hr-dashboard`, which
exercises Livewire view compilation.

### Backup, off-host copy and restore drill (#2270)

A full backup covers all 37 registered tables (including the five Spatie
role/permission tables) plus the attachment bytes, written to
`storage/app/private/backup/scheduled/`. To copy every completed archive to
another host/object store, set the off-host disk in `.env`:

```ini
BACKUP_OFFHOST_DISK=s3          # any disk defined in config/filesystems.php
BACKUP_OFFHOST_PATH=h-dashboard/backups
```

Leave `BACKUP_OFFHOST_DISK` empty for local-only backups. Credentials belong
only in the disk's own environment variables or secret store — never in
`config/backup.php` or the repository. Verify the copy with a manual run:

```bash
php artisan config:clear
php artisan backup:create
# then confirm the reported archive filename exists under the off-host path
```

After enabling it, and before go-live, run a restore drill against a throwaway
PostgreSQL database and temporary storage path — never production. The
procedure, verification queries and cleanup steps are in
`docs/operations/backup-restore-drill.md`; the automated drill is
`TMPDIR="$PWD/storage/framework/testing/tmp" composer test -- tests/Feature/BackupRestoreDrillTest.php`.

---

## 13. Go-live checklist (production)

An install that follows this guide arrives in production with
`CSP_ENFORCING=false` — the template default — so the app ships
`Content-Security-Policy-Report-Only`, which browsers **report but never block**.
Everything in #1281 and #1352 (the switch, the nonce, the CSP-safe build, the CI
gate) only becomes real protection after this section. Finish it in exactly one
of two ways: enforce at handoff (13.1 → 13.3), or take the dated deferral in
"Choosing your exit". A deployment that leaves Report-Only on with neither is the
failure this section exists to prevent.

### 13.1 Report-only soak — before handoff (minutes, not weeks)

Log in and walk the pages the CI gate covers — `/login`, `/dashboard`, `/map`,
`/maps/route2`, `/hr-dashboard`, plus `/todo`, `/units` and `/settings`; when the
deployment keeps the modules enabled (`FEATURE_TICKETS=true` /
`FEATURE_ZABBIX=true`) also `/tickets/inbox`, `/reports/tickets`,
`/it/networks` — then read the report backlog:

```bash
grep 'csp-report' storage/logs/laravel-*.log | tail -n 50
```

**Blocking** is a `script-src` / `connect-src` / `default-src` violation on a
**first-party** asset. Ignore `chrome-extension://`, `moz-extension://`, and
third-party analytics you do not control. Treat the log as an early signal, not
proof: the policy advertises `report-to` without `report-uri` (#742), which
Firefox and Safari do not implement — on those browsers the console walk in
13.3 is the only real proof.

Over HTTPS, also confirm the session cookie carries `Secure`:

```bash
curl -sI https://<host>/login | grep -i '^set-cookie:'
```

### 13.2 Flip

```bash
# in .env
CSP_ENFORCING=true

# then rebuild the cached config (§10)
php artisan config:clear && php artisan optimize
```

Without the cache rebuild the new value never reaches the running app and the
flip silently does nothing.

### 13.3 Verify

```bash
curl -sI http://<host>/login | grep -i '^content-security-policy:'
```

It must print `content-security-policy:` — **never**
`content-security-policy-report-only:`. `Reporting-Endpoints` must still be
present (the middleware emits it in both modes). Then repeat the 13.1 walk with
the browser devtools console open: zero `Content-Security-Policy` errors.

> The check has to hit a **200 web route**. `curl -I http://<host>/` now emits the header
> too — since #2006 the exception renderer applies the same six headers to the auth 302 —
> but a 302 proves only that the header is emitted, not that a rendered page works under it.
> Keep `/login` (200) for the mode check and §13.1 for the console walk (see the table in
> `docs/agents/api-auth.md:86`).

**Rollback:** set `CSP_ENFORCING=false` and re-run
`php artisan config:clear && php artisan optimize` — no web-server restart is
involved.

### 13.4 HTTPS / session cookie

`SESSION_SECURE_COOKIE` stays **unset**, so `Secure` is derived from the request
scheme — safe on every server, including the plain-`http` nginx block in §8.
Force `SESSION_SECURE_COOKIE=true` **only** when TLS terminates at a proxy that
is not pinned in `TRUSTED_PROXIES` (#855). Forced on a plain-`http` deployment it
reproduces the #1003 419 "Page Expired" login wall. The reasoning lives beside
the key in `.env.example.pgsql`; do not copy it into a deployment unread.

### 13.5 Debug

Confirm `APP_DEBUG=false` survived any local debugging. It is the template
default (§6), and a deployment left on `true` leaks stack traces on every error.

### Choosing your exit

- **Enforce at handoff:** 13.1 clean → 13.2 → 13.3 clean. Done.
- **Dated deferral:** if you cannot enforce at handoff, record in YOUR
  deployment's ops log: the reason, the owner, and the date you will re-run
  13.1–13.3 — then re-run them at each release. Leaving it undated is the
  failure this section exists to prevent.

---

## 14. Readiness, monitoring and Sentry

`/up` is only a liveness/boot check. Add `/ready` to the load balancer or
uptime checker — it checks PostgreSQL, Redis and the queue connection and
returns 503 without leaking error details when a dependency is down:

```bash
curl -fsS http://127.0.0.1/ready
# {"status":"ok","checks":{"database":true,"redis":true,"queue":true}}
```

Alert thresholds for failed jobs, disk usage and certificate expiry are
configured in `config/monitoring.php` and its `MONITORING_*` env keys (for
example `MONITORING_FAILED_JOBS_THRESHOLD`, `MONITORING_DISK_WARN_PERCENT`,
`MONITORING_CERT_WARN_DAYS`). The env template ships safe defaults; set
`MONITORING_CERT_ENABLED=true` and `MONITORING_CERT_HOST` after TLS is in place.
The scheduler runs `php artisan ops:check` every five minutes. It evaluates
those thresholds in-repo, logs each alert, records a `monitoring_alert` bell
notification for admins, and writes the `scheduler_heartbeats` row
(`task = ops:check`, `last_run_at`). Integration with an external paging
service is intentionally left to the operator; log + notification record is the
default delivery channel. Run `php artisan ops:check` manually to test it and
confirm `scheduler_heartbeats.last_run_at` advances. The full alert queries,
systemd timer example and `send_default_pii` notes are in
[docs/operations/monitoring.md](docs/operations/monitoring.md).

Sentry is installed but off by default (`SENTRY_LARAVEL_DSN` empty, so no
external traffic). To enable it, set the DSN in `.env`, keep
`send_default_pii` false, rebuild cached config and send a probe event:

```bash
php artisan config:clear && php artisan optimize
php artisan sentry:test
```

---

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| Every page: `Vite manifest not found` | Frontend not built | `npm ci && npm run build` |
| 500 after login; log shows `tempnam(): file created in the system's temporary directory` | Compiled-view cache not writable by FPM user | §7 permissions (owner match or ACLs), then `php artisan view:clear` |
| Composer refuses: `ext-gd ... missing from your system` | GD extension absent for CLI | `apt-get install php8.5-gd` |
| Redis errors / `NOAUTH Authentication required` | Missing ext or wrong password | Install `php8.5-redis`; align `.env REDIS_PASSWORD` with compose |
| Upload of Excel fails with 413 | Body size limit | `client_max_body_size 64M;` in vhost |
| Pages show stale config after `.env` change | Config cached by `optimize` | `php artisan config:clear && php artisan optimize` |
| Livewire Entangle error in console: property cannot be found | Blade wires `wireModel="showHelpModal"` but component lacks it | Add `public bool $showHelpModal = false;` to the page's class/SFC |
| Dashboard banner: `sync زیبکس ناموفق — داده ترافیک در دسترس نیست` | `zabbix_sync_logs.error` = `Zabbix item IDs not configured` | Set `ZABBIX_OUT_ITEM_ID` / `ZABBIX_IN_ITEM_ID` in `.env`, then `php artisan config:clear` |

---

## Appendix: running the test suite (optional)

Tests need a separate Postgres DB + password-less-ish Redis per `phpunit.xml`.
See `AGENTS.md` → "Running Tests (Pest)" for the full procedure
(`php artisan config:clear`, then `REDIS_PASSWORD=<real> ./vendor/bin/pest --no-coverage`).

Note: without `xdebug` installed, run Pest with `--no-coverage`; exporting
`XDEBUG_MODE=coverage` without xdebug present makes the runner exit silently.

