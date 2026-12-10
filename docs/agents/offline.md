# Offline & external runtime dependencies

| Canonical repo: https://github.com/asgarimehdi/h-dashboard (base branch `beta`).
| Every clone of it is a fork — never hardcode a fork URL or branch, read
| `git remote -v` / `git branch --show-current` first.
| Split out of `AGENTS.md` on 2026-10-28; that file keeps the one-line rules and
| the map of where each topic lives.
| Audited on `beta` @ `a7ce9d17` (issue #1265, phase 1 — documentation only).
| Row anchors re-pinned on `beta` @ `f432ad76` (issue #1307, guard test).
| Row anchors re-derived on `beta` @ `7325b6ec` (issue #1507) — that SHA is the
| one these anchors are true on; re-derive after any merge that moves these files.
| Routing rows re-derived on `beta` @ `5c113cb9` (issue #2190, Gateway `/routing`).
| Map rows re-derived on `beta` @ `394ccd24` (issue #2194, shared `MAP_SERVER_*` Gateway).

> **CSP connect-src (#1281):** the phase-1 policy derives its `connect-src` origins from `config('map.routing_url')` and `config('map.geocoding_url')` (OSRM + Nominatim). An on-prem tile/routing/geocoding host must therefore be added to **both** the config and the resulting policy; otherwise `/maps/route` and `/maps/route2` fail under enforcing. OSRM/Nominatim are documented above as internal.

## Verdict

- **Browser runtime:** all map services (tiles, routing, geocoding) are derived
  from the shared `MAP_SERVER_*` Gateway (`config/map.php`); there is no public
  provider in the default configuration. A non-empty `TILE_URL_TEMPLATE` is the
  only way to point tiles at a different source (for example public OSM or a
  same-origin proxy). Leaflet, draw, routing-machine, jalalidatepicker,
  FullCalendar (v7, bundled by Vite since #2081), Highcharts, the Vazirmatn
  font, the Vite bundle and Livewire are all served by this application.
  One hidden exception: `/op` (served from the Composer package
  `amnuts/opcache-gui`, `vendor/amnuts/opcache-gui/index.php`) pulls
  React, ReactDOM and axios from cdnjs — and that route exists **only** when
  `APP_ENV=local` (`routes/web.php:195` guard, route at `:201`).
- **API docs (#2142):** Scramble's bundled HTML UI loads Stoplight Elements from
  `unpkg.com`, so it is **not registered** (`OpenApiServiceProvider` exposes only
  the gate-protected `/docs/api.json` document). There is no external runtime
  load from the API contract; browse `docs/api/openapi.json` locally instead.
- **Server egress:** nothing reaches the public internet by default. Zabbix
  (`ZABBIX_URL`) and every map service (`MAP_SERVER_*`, with per-service
  `MAP_*_PORT` / `MAP_*_PATH`) are expected to be internal (`127.0.0.1`);
  Sentry and mail only egress when configured.
- **Build / install:** `composer install`, `npm install`, `docker pull` and
  `npx playwright install` need the internet. `npm run build` and `php artisan` do not.
  These are **not** runtime dependencies and must never be counted as such.

> **"Fully offline" is not true today.** With no internet the pages still render, but the
> map basemap is grey/empty. Rendering is not the same as being offline.

## Browser runtime loads

Every row is a **runtime** load. The **Override** column is the knob that changes the
destination without touching code. This table is the allowlist a future guard test
(`tests/Feature/NoExternalRuntimeAssetsTest.php`, separate issue) should pin — so each
row carries `file:line` and local/external, never a general description.

| # | Location | Type | Destination | Scope | Override |
|---|---|---|---|---|---|
| 1 | `resources/views/components/layouts/app.blade.php:11` | font (preload) | `/fonts/Vazirmatn-Regular.woff2` | local | — |
| 2 | `app.blade.php:12` | JS + CSS | `@vite` → `public/build` | local | — |
| 3 | `app.blade.php:18-19` | stylesheet | `css/leaflet/leaflet.css`, `css/other/jalalidatepicker.min.css` | local | — |
| 4 | `app.blade.php:405` | CDN script | `cdn.jsdelivr.net/npm/sweetalert2@11` | **external, commented out — never loads** | — (needs a code change) |
| 5 | `app.blade.php:406-410` | service worker | `/sw.js` | local (no cache/offline — see gaps) | — |
| 6 | `resources/js/map-store.js:122-128` | map tile | `config('map.tile_url_template')` (Gateway `/tiles` by default) | local/internal by default | `MAP_SERVER_*` + `MAP_TILES_*`; `TILE_URL_TEMPLATE` override |
| 7 | `resources/js/map-store.js:122-128` | map tile (no fallback) | missing `tileUrl` disables the basemap, never a public provider | local/internal | `MAP_SERVER_*` + `MAP_TILES_*` |
| 8 | `resources/views/livewire/maps/map.blade.php:12-14,63` | map tile | `tileUrl` handed to the store from `config('map.tile_url_template')` | local/internal by default | `MAP_SERVER_*` + `MAP_TILES_*`; `TILE_URL_TEMPLATE` override |
| 9 | `resources/views/livewire/units/map.blade.php:180` + `resources/js/map-layers.js:501-521` | map tile | `config('map.tile_url_template')` handed over as JSON, `L.tileLayer` built in JS | local/internal by default | `MAP_SERVER_*` + `MAP_TILES_*`; `TILE_URL_TEMPLATE` override |
| 10 | `config/map.php:27-31` | definition | `tile_url_template` composed by `App\Support\MapGateway` from `MAP_SERVER_*` + `MAP_TILES_*` | source of truth | `MAP_SERVER_*` + `MAP_TILES_*`; `TILE_URL_TEMPLATE` override |
| 11 | `resources/views/livewire/maps/route.blade.php:15-16,58` | JS + fetch | Leaflet/LRM local; OSRM `config('map.routing_url')` (`MAP_ROUTING_PATH`, `/routing`) | local/internal | `MAP_SERVER_*` + `MAP_ROUTING_*` |
| 12 | `resources/views/livewire/maps/route2.blade.php:22-24,96` | JS + fetch | Leaflet/LRM local; geocoding `config('map.geocoding_url')` (`/nominatim`); OSRM same `routing_url` | local/internal | `MAP_SERVER_*` + `MAP_GEOCODING_*` / `MAP_ROUTING_*` |
| 13 | `resources/views/livewire/map/map-dashboard.blade.php:155` | fetch | `/api/gis/*` (same origin) | local | — |
| 14 | `resources/js/zabbix-gauges.js:291` (traffic), `:415` (multi-latest) | fetch | `/api/zabbix/*` (same origin) | local | — |
| 15 | `resources/js/todo-calendar.js` dynamic `import('./todo-calendar-fullcalendar')` (#2081) | JS + CSS | Vite async chunk `public/build/assets/todo-calendar-fullcalendar-*.js` / `*.css` | local, /todo only | — |
| 16 | `resources/views/livewire/dashboard.blade.php:655-656`, `reports/advanced.blade.php:672-673`, `reports/{persons,units,todos}.blade.php`, `hr/dashboard.blade.php:172`, `it/network-traffic-chart.blade.php:55` | JS | `js/chart/highcharts.js` (+ `accessibility.js` only on dashboard/advanced) | local | — |
| 17 | `vendor/amnuts/opcache-gui/index.php:536-538` | CDN scripts | `cdnjs.cloudflare.com` → React 18 / ReactDOM 18 / axios | **external — `/op`, local-only** | — (needs a code change; separate issue) |
| 18 | `public/js/leaflet/leaflet-routing-machine.min.js` | library default | `router.project-osrm.org`, `api.mapbox.com` | external defaults, overridden on both pages via `serviceUrl` | `MAP_SERVER_*` + `MAP_ROUTING_*` |

Verified absences (re-run the greps below): no `<iframe>`, `<object>`, `<embed>`,
`<video>`, `<audio>`, external image, `preconnect`/`dns-prefetch`, or `url(http…)` in
CSS. The build output contains only two host strings — `http://www.w3.org` (XML
namespace) and `https://tailwindcss.com` (CSS comment) — no external load. The bundled
routing-machine has **zero** occurrences of `nominatim`, so `L.Routing.control` never
calls an external geocoder by default. There is no broadcasting/WebSocket; every XHR is
same-origin.

## Vendored library versions

`public/js/` is not covered by `npm audit` or Dependabot — the files are hand-vendored, so
their versions are pinned in `tests/Feature/VendoredAssetsVersionTest.php` (version header,
sha256 and a `min_safe` floor per file, plus a canary `highcharts` entry in `package.json`
`devDependencies` so the weekly audit still sees the advisory feed). Bumping or adding a
vendored file without updating that manifest turns the suite red — do not delete the test
or the canary to make a bump pass (#1978).

FullCalendar is the exception since #2081: v7 is ESM-only and is no longer vendored, so it
is consumed from npm/Vite and pinned exactly in `package.json` `devDependencies`. The same
test guards it — a missing canary or a version below the 7.x floor fails the suite, so a
silent slide back to the maintenance 6.x line or a range (`^`/`~`) is caught.

## Offline matrix

Two different questions hide behind "does it work offline":

- **(a) Internet down, application server reachable** — the real hospital deployment
  case.
- **(b) No network at all** (fully offline laptop): the app is server-rendered and the
  service worker caches nothing, so **no page loads at all**. Phase 2 does not fix this
  either — the app is not a PWA.

| Page group | Works in mode (a) | Empty / broken |
|---|---|---|
| Dashboard, lists, forms, tickets, settings, search | fully | — |
| Reports (Highcharts, jalalidatepicker, FullCalendar) | fully | — |
| 6 non-routing map pages: `/maps/county`, `/maps/unit`, `/maps/point`, `/map`, `/reports/map-no-boundary`, `/units/{id}/map` | UI, pan/zoom, popup, GeoJSON layers from the server, draw | **basemap grey/empty** (tiles from the internal Gateway) |
| `/maps/route` | route if the internal OSRM is up | no basemap; without internal OSRM the route is not computed (unrelated to the internet) |
| `/maps/route2` | route + geocoding if internal OSRM/Nominatim are up | no basemap; without internal Nominatim address search does not work |
| `/op` (`APP_ENV=local` only) | HTML shell only | **blank page** — React/axios never arrive from the CDN |
| Browser notifications | if HTTPS and the tab is open | on HTTP the service-worker registration fails and is swallowed silently |

## Server egress and build dependencies

**Not runtime.** These never appear in the browser's network panel.

| Destination | Location | Needs the internet? |
|---|---|---|
| Zabbix API | `config/services.php:38` → `ZABBIX_URL` | no — internal network |
| Sentry | `config/sentry.php`, `SENTRY_LARAVEL_DSN` | only when a DSN is set (empty by default) |
| Mail | `MAIL_*` | only when mail sending is enabled |
| OSRM / Nominatim | `config/map.php:5-27,30-37` | no — `127.0.0.1` |

**Build / install only:** `composer install`, `npm install`, `docker pull` (postgis,
redis), `npx playwright install`. `npm run build` and `php artisan` run offline; the
fonts are committed under `public/fonts/`.

## Reproducing the audit

```bash
# 1) the only real external loads in the views
grep -rnE "(src|href)=[\"'](https?:)?//" resources/views

# 2) every external URL in shipped code (no vendor/build)
grep -rnE "https?://" resources/views resources/js resources/css config

# 3) map consumers and the single Gateway builder (skip bootstrap/cache — it is an artifact)
grep -rnE "tile_url_template|routing_url|geocoding_url|MAP_SERVER_" config resources app routes tests

# 4) retired per-service keys stay retired (#1508 tiles, #2194 routing/geocoding)
#    NOTE: match `map.tile_url` with a word boundary — underscores are word characters,
#    so \b excludes the live `map.tile_url_template` (tile_url is its prefix).
#    A gitignored local .env may still carry a retired TILE_SERVER_* line — harmless,
#    it has no consumer; the committed templates must stay empty (same for the
#    ROUTING_SERVER_* / GEOCODING_SERVER_* keys retired in #2194):
grep -rnE "TILE_SERVER_|ROUTING_SERVER_|GEOCODING_SERVER_|map[.]tile_url\b" config resources app routes tests .env* .env-*   # expected: empty

# 5) network defaults inside vendored libraries
grep -o -E "router[.]project-osrm[.]org|api[.]mapbox[.]com" public/js/leaflet/leaflet-routing-machine.min.js | sort -u
grep -c -i nominatim public/js/leaflet/leaflet-routing-machine.min.js   # expected: 0

# 6) hosts inside the build
grep -rhoE "https?://[a-zA-Z0-9._-]+" public/build/assets | sort -u

# 7) service worker
grep -nE "addEventListener|caches|fetch" public/sw.js
```

Expected: (1) exactly four lines — one commented CDN line plus three
`vendor/amnuts/opcache-gui/index.php` scripts; (2) a longer list, but every hit is a
comment, an XML namespace, a documentation/attribution link (not a resource load) or a
config default; (4) empty with `\b`; (5) two lines; (7) zero `fetch`/`caches`.

### Manual offline review (performed 2026-10-28)

Chromium (headless) against the local stack with every non-`127.0.0.1` request aborted,
after a hard load of each page:

- Dashboard, lists, tickets, todo, settings, search, reports: **zero external requests,
  zero console errors**.
- The eight map pages: **only the shared Gateway's tile requests fail** when that
  internal service is down (pre-#2194 the tile host was
  `*.tile.openstreetmap.org`); everything else is 200. `Alpine.store('map').get()`
  is non-null on the shared-component pages; `/units/{id}/map` keeps its own
  `#unitMap` + `window._drawnItems`.
- `/op` in `APP_ENV=local`: the three cdnjs scripts fail and React throws
  `React is not defined`, leaving the root empty — the deliberate witness.
- `/maps/route`: the Gateway at `127.0.0.1:8080/routing` is refused in this
  environment (local, not internet); `/it/networks` and `/it/wireless` return 503
  while Zabbix is down (local, not internet).

## Gaps / unverified

- **Live offline review** — done on 2026-10-28 with the method above. It confirmed the
  code-read matrix; no discrepancy to correct. The map rows reflect the #2194 Gateway
  cut (a re-run against a Gateway-backed stack is still worthwhile).
- **Map Gateway availability** — the repo now defines the address/port/path contract
  (`MAP_SERVER_*`) and builds every URL from it; the map repository's actual route
  behaviour and the deployment's gateway are outside this workspace. Real traffic to
  `/tiles`, `/routing` and `/nominatim` is not observable here.
- **`/op` in production** — local-only by code (`app()->isLocal()`), but if a deployment
  ever sets `APP_ENV=local`, this page breaks without the internet. Recorded, not fixed.
- **CDN/proxy in front of the deployment** — no nginx config in the repo. A layer outside
  the repo that injects assets is invisible to this audit.
- **Leaflet behaviour when the tile server is down** — inferred from the code (no
  fallback logic): the basemap stays grey. The exact `tileerror` behaviour was not
  exercised; re-check during the phase 2 review.
- **Real request logs** — no access to deployment logs. "Map traffic goes to the
  Gateway" rests on `config('map.tile_url_template')`, `routing_url`,
  `geocoding_url` and `.env`, not on observed production traffic.
- **`public/sw.js` does not make the app offline-capable.** It only handles
  `install/activate/push/notificationclick` — no `fetch` handler and no cache. Nothing
  calls `pushManager.subscribe`, so it is effectively inert; registration on plain HTTP
  fails and `app.blade.php:409` swallows it with `catch(() => {})` (and
  `install-guid.md:137` suggests `APP_URL=http://...`).
- **Tile attribution is still a placeholder.** `map-store.js:125` (every Alpine map
  page) and `map-layers.js:520` (`/units/{id}/map`) both render
  `&copy; Health-Dashboard`. The unit map no longer builds its own attribution —
  `units/map.blade.php:180` only hands the tile template to `map-layers.js`. The
  deployment must publish the Gateway's attribution text and data licence; if an
  operator overrides `TILE_URL_TEMPLATE` with public OSM tiles, OSM requires
  "© OpenStreetMap contributors".
- **CSP is Report-Only by default** (`app/Http/Middleware/SecurityHeaders.php:47`;
  the enforcing branch is `:45`). `img-src` is `'self' data: blob: <tile origin>
  https:` and `connect-src` is `'self' <routing/geocoding origins>`, both derived
  from `config('map.*')`; #2194 therefore also admits the HTTP Gateway tile
  origin, so the enforcing gate (`CSP_ENFORCING=true`, e2e `csp.spec.ts`) passes.
  The exact directive set is pinned in
  `tests/Feature/SecurityHeadersMiddlewareTest.php` — changing it breaks the test.
- **Per-service map host keys were retired in a clean cut.** #1508 retired
  `TILE_SERVER_IP/PORT/SCHEME` and `map.tile_url`; #2194 retired
  `ROUTING_SERVER_*` / `GEOCODING_SERVER_*` and the duplicated host/scheme reads in
  `config/map.php`. The only map configuration now is the shared `MAP_SERVER_IP` /
  `MAP_SERVER_SCHEME`, each service's `MAP_*_PORT` / `MAP_*_PATH`, and the optional
  non-empty `TILE_URL_TEMPLATE` override.
- **`/op` CDN and the `Swal` bug need their own issues** (owner decision, 2026-10-28).
  `app.blade.php:405` really is a comment, yet the `livewire:init` listener at `:412-415`
  calls `Swal.fire` with no other provider anywhere in source or `public/build/assets`;
  it throws `ReferenceError`, so every `dispatch('swal', …)` is a silent no-op — the 11
  call sites in `app/Traits/TicketsInboxFlow.php` (`:273`, `:318`, `:321`, `:361`,
  `:374`, `:387`, `:416`, `:431`, `:449`, `:460`, `:579`), plus `todo/todo.blade.php:253`
  and `tickets/⚡inbox.blade.php:282,338,455`. Recorded here, not fixed — phase 1
  touches no code.
- **Automated guard:** `tests/Feature/NoExternalRuntimeAssetsTest.php` (issue #1307) pins the
  table above — three entries in `self::ALLOWLIST` plus the one in `self::VENDORED_DEFAULTS`
  (count each const, not `grep -c "'path' =>"`, which also matches the `$found[]` push). It scans
  `resources/views`, `resources/js`, `resources/css` and `config`; a new external load
  outside the allowlist fails CI. It does not strip comments: the one commented literal is
  pinned as `kind=commented`, so uncommenting it also goes red.

## Phase 2

Phase 2 was the self-hosted tile server. #2194 closes the default half of it: every
map service now derives from the shared `MAP_SERVER_*` Gateway, so a fresh install
points tiles at `MAP_SERVER_IP:MAP_TILES_PORT/MAP_TILES_PATH` (`/tiles` by default)
and never contacts `tile.openstreetmap.org`.

The preferred topology remains a same-origin proxy, still available without code
changes by setting a non-empty `TILE_URL_TEMPLATE` (for example
`TILE_URL_TEMPLATE=/tiles/{z}/{x}/{y}.png` with an nginx `proxy_pass`), so the future
`img-src 'self'` CSP, HTTPS pages and HSTS (`SecurityHeaders.php:51`) stay consistent.
Public OSM is likewise only an explicit `TILE_URL_TEMPLATE` override.

Open phase-2 items are the Gateway deployment's acceptance ("zero requests to
`tile.openstreetmap.org`", not "the map rendered"), its zoom range, data licence,
attribution text, and a re-run of the manual offline review against the Gateway.
