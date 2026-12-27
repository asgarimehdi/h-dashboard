# Health Dashboard (داشبورد سلامت) — Agent Rules

> **How this file works:** one fact lives in exactly one file. This file keeps what *every*
> session needs — the project, vocabulary, **hard rules** (one line each, linked to detail),
> commands, and the map below. Everything else lives in `references/` and `docs/agents/`; add
> links, never copies. Split from a 96 KB file (2026-10-16) — keep under **200 lines / 22 KB**. Future growth must move detail to a linked doc, never raise this cap again.
>
> **Canonical repo: https://github.com/asgarimehdi/h-dashboard** (`beta`). Every other copy is
> a fork — never hardcode a fork URL or branch; read `git remote -v` / `git branch --show-current`.

## Project Overview

Health Dashboard is a Laravel 13.x app for hospital/healthcare hardware inventory, organizational units, tickets, and todos. Built with Livewire 4, MaryUI (DaisyUI), and Alpine.js. Persian-first RTL UI with English translation (`lang/fa` + `lang/en`). Served to the web UI; the same application exposes a Sanctum bearer-token API for token-based clients (no Flutter client currently ships in this repository).

### Tech Stack

- **Framework:** Laravel 13.x on PHP ^8.4 (CI runs 8.5; Symfony 8.1 requires ≥8.4)
- **PHP 8.6 preview:** only `brianium/paratest` v7.20.0 (dev) still caps `require.php` below 8.6, so `test-php86` uses `--ignore-platform-req=php`; `nette/schema` + `nette/utils` already allow 8.6 (#1506). Long pole: paratest ≥7.25.0 needs `phpunit ^13` (pest 5).
- **Frontend:** Livewire 4 — **single-file (anonymous-class) components**: the PHP class lives inline at the top of its Blade view under `resources/views/livewire/<feature>/<name>.blade.php`. Alpine.js, MaryUI (DaisyUI), Tailwind CSS 4
- **Database:** PostgreSQL 16 (Docker, `postgis/postgis:16-3.4`) with PostGIS for spatial/GIS data
- **Cache/Session/Queue:** Redis (Docker, image pinned in `docker-compose-pgsql-.yml`, password-protected via `REDIS_PASSWORD`)
- **Auth:** Laravel Sanctum (session guard for web, Bearer tokens for API clients)
- **Package Manager:** Composer (backend); npm (frontend): `npm install` + `npm run build` / `vite build` (Node 24, npm 12)
- **E2E Testing:** Playwright (Chromium, `tests/e2e/`, `npx playwright test`)
- **Code Quality:** PHPStan level 6 with baseline, Laravel Pint (enforced in CI + pre-commit hook)

---

## Area & Vocabulary

- **Person** — HR record in the directory, linked to a `User` one-to-one via `n_code`.
- **User** — authenticated account; Spatie roles/permissions; linked to Person via `n_code`.
- **Unit** — organizational unit (hospital, health center, county); tree via `parent_id`.
- **UnitType** — classification of a Unit; allowed parent types via `unit_type_relationships`.
- **Region** — hierarchical geographic division (province or county).
- **Boundary** — GIS polygon (MULTIPOLYGON, SRID 4326) representing a geographic area.

**Key facts:** the `persons` PK is `id` (bigint) — `n_code` is only a *unique* `string(10)` and is **not** safe to pass to JS. `s_id` (not `semat_id`) is the FK column on `persons` for job title. `user_units` is the user↔unit pivot (`responsible`/`staff`, `is_primary`).

**Abbreviations:** `n_code` national code (person unique ID); `u_id` unit FK on persons; `CTE` common table expression; `GIS` geographic information system; `SRID` spatial reference id (4326 = WGS84).

---

## Hard Rules

Each line is the whole rule; the link holds the detail and the evidence.

- **Unit scope is opt-in, local, and fail-closed.** `AccessibleUnitIds()` may legitimately be `[]` — that means *in scope of nothing*, never *unrestricted*. Never guard a scope predicate with `when($ids, …)`, `! empty($ids)`, or the `&&`-short-circuit spelling; use an unconditional `->whereIn($col, $accessibleIds)` (or `->accessible($col)`), which compiles `[]` to `0 = 1`. There are **three** fail-open spellings and a grep for one misses the other two. → [access-control](docs/agents/access-control.md)
- **`accessibleUnitIds()` is request-scoped UI code.** In a scheduler or queue worker it is always `[]` — use `AccessService::allUnitIds()` there (#836). → [features](docs/agents/features.md)
- **Sidebar link ↔ route gate must carry the same permissions** (`SidebarPermissionsTest` pins both directions). `role_or_permission` syntax is `a|b` = ANY — **not** Sanctum's comma form. Nested `middleware(['a','b'])` and nested permission groups are **AND**, not OR. → [access-control](docs/agents/access-control.md)
- **Spatie `canAny()` returns `false` for an unknown permission name** — a gate on a permission missing from a deployment's DB silently 403s every non-admin. Before adding a *new* permission to a gate, seed it everywhere or reuse an existing one. → [access-control](docs/agents/access-control.md)
- **A page on a read-union gate that also writes must authorize inside the component** (`$this->authorize('…')`), not only at the route — and must re-validate the *submitted* unit id, not just the stored one. → [access-control](docs/agents/access-control.md)
- **A delegated role/user manager can never hand out a privilege it lacks** — and the `admin` role is admin-only (it carries `role:admin` routes, not a permission). → [access-control](docs/agents/access-control.md)
- **`/api/*` needs `auth:sanctum` *and* a token ability** (`ability:a,b` = ANY, `abilities:a,b` = ALL); reads and writes are independent groups (#895); tokens are scoped and revoked on password change and when a role/permission edit changes the holder's ability set (#1823). Five intentional exemptions: `POST /login` (public — it mints the token), plus the self-scoped `GET /user`, `GET /me`, `POST /logout` and `POST /token/refresh` that act on the caller, not a resource — `/me` by #2137 (token abilities + masked `n_code` + units, no raw roles/permissions), logout by #1071, refresh by #2138, following the pre-existing `/user` precedent. → [api-auth](docs/agents/api-auth.md)
- **Disease map aggregates are PII-free and small-cell suppressed** — the three `GET /api/gis/disease*` endpoints ride the `gis` gate (`gis:read` + `map|bw`) and return counts/rates/organizational names only, never patient identifiers, names or dynamic field values; no `manage_diseases` requirement. Counts 1–4 (K=5, one `DiseaseAggregationService::MIN_CELL` constant) are `cases: null, suppressed: true` (region `rate`/`class` null and excluded from `QuantileBuckets::breaks`; stats `rate: null`, population kept; `meta.unmapped_cases` null + `meta.unmapped_suppressed: true`), while 0 and ≥5 stay exact; disease windows snap to full Jalali months (#2430). → [api-auth](docs/agents/api-auth.md)
- **Sanctum refresh tokens carry lineage** — `personal_access_tokens.family_id` is one UUID per login; rotation soft-revokes (`rotated_at`/`revoked_at`) instead of deleting, a replayed rotated token revokes only that family with a generic 401, and revoked rows never count toward `SANCTUM_MAX_TOKENS_PER_USER`. Never log a token, its hash or the Authorization header. → [api-auth](docs/agents/api-auth.md)
- **Controllers, queued jobs and console commands depend on `ZabbixClient`, never `ZabbixService`.** Controllers map a failed `ZabbixResult` to **503**; `SyncZabbixJob` records a failure row; `zabbix:sync` exits 1. → [zabbix](docs/agents/zabbix.md)
- **The Leaflet instance is owned by `Alpine.store('map')`** — never `window.map`, never a "wait until a map exists" loop, never a Leaflet instance in Alpine reactive state. `maps/map.blade.php` is the only place allowed to call `L.map()`. → [maps](docs/agents/maps.md)
- **`units.boundary_id` is `ON DELETE CASCADE`** — null it out (`$unit->update(['boundary_id' => null])`) **before** deleting the boundary row, or that unit row is deleted (#702). Child units do not vanish: `units_parent_fk` is `RESTRICT` and makes the cascade fail. `Boundary::geojson` is a **bare geometry** (no `Feature`, and MultiPolygon must be unwrapped) or `fitBounds` throws. → [maps](docs/agents/maps.md)
- **The disease map layer is read-only and two-group** — it consumes `/api/gis/disease-map` GeoJSON plus the server's `class`/`meta.breaks`, and lives in `diseaseRegions`/`diseaseUnits` panes at `ZOOM_SWITCH=9`; never copy the `units/map` edit flow (`Boundary::geojson`, `_mapGeojson`, `saveMapBoundary`). → [maps](docs/agents/maps.md)
- **`descendantIds` CTE uses `UNION`, not `UNION ALL`** — deliberate: `UNION` dedupes so a `parent_id` cycle terminates instead of hanging the connection. Do not "optimize" it back. → [features](docs/agents/features.md)
- **`units.region_id` is an authorization boundary, checked by `RegionScope`** (one definition for `units.index::saveUnit` and `Api\UnitController`) — a non-null region is writable only when an accessible unit already sits in it, `[]` means "no region", `null` stays writable, org-wide scope (root in `accessibleUnitIds()`) is exempt, and re-submitting a stored region is exempt. Never guard it with `when()`/`! empty()`. → [access-control](docs/agents/access-control.md)
- **Livewire components are single-file, referenced by dot-name; there is no `app/Livewire/*.php`.** A typed Livewire model parameter binds by the model's **route key** — `Person`'s is `n_code` — so prefer `int $id` + `findOrFail($id)` in component methods. **Livewire cannot return file downloads** — export buttons are plain `<a href>`, never `wire:click`. → [features](docs/agents/features.md)
- **By-day charts use `DailySeries`** (`generate_series` + left-join the caller's own filtered query — fills empty days, keeps the picked range), and `['days' => $days]` belongs in the **cache key**. → [features](docs/agents/features.md)
- **Ticket archiving is a timestamp, never a status** — `status = 'completed'` + `archived_at` stamped, one-way (#929). → [features](docs/agents/features.md)
- **"Open ticket" has exactly one definition** — `Ticket::open()` (Eloquent) or `Ticket::openSql()` (raw/`DB::table`), i.e. `created`/`forwarded`/`accepted` and not archived (#1728). Never re-spell it as `status IN ('created','forwarded')` or `!= 'completed'`; the one deliberate `!= 'completed'` is `GenerateDueMaintenance`'s idempotency guard. → [features](docs/agents/features.md)
- **Never write children onto a model in a tree build** — `$unit->children` is a real `hasMany` relation; accumulate into a `$childrenByParent` map keyed by parent id and never read the relation (#933). → [features](docs/agents/features.md)
- **Persian search folds the COLUMN in a stored generated column, never at query time.** `*_folded` on persons/units/semats (#1482) and patients (#1971) (`GENERATED STORED`, `gin_trgm`). Term: `normalizeForSearch()` once, `foldedTerm()` per term; a second list indexed by raw positions walks off the end (#940). `normalizeForQuery()` only for hook-normalized columns. → [search](docs/agents/search.md)
- **Every `$x->user` in a view is nullable** (`SoftDeletes` keeps the row and resolves `null`) — labels via `App\Support\ActorLabel` («سیستم» / «کاربر غیرفعال»). → [features](docs/agents/features.md)
- **`NotificationService::send()` is the static primitive** (creates the row, invalidates the bell cache); `SendNotificationJob` is only its queued per-recipient wrapper and has no `send()` of its own. → [features](docs/agents/features.md)
- **The schedule lives in `bootstrap/app.php` (`->withSchedule(...)`)** — `app/Console/Kernel.php` was never bound and is deleted. `SyncZabbixJob` every 5 min (not the `zabbix:sync` command, which is manual-only). No `->timeout(N)` on schedule entries — throws `BadMethodCallException`. → [features](docs/agents/features.md)
- **New Feature tests use `InteractsWithTestSetup`** — never re-implement user/unit/lookup seeding. After seeding rows with **explicit IDs**, resync the Postgres sequence (`SELECT setval(...)`) or later inserts hit duplicate keys. Assert on the **database**, never on component status. → [testing](docs/agents/testing.md)
- **Run Pest only via `composer test`** — it bakes in `config:clear` + `route:clear` + `CACHE_STORE=array` + `XDEBUG_MODE=off`; a bare run fails on any of those. Stale `routes-v7.php` causes the ~75-failure Livewire endpoint-hash mismatch. → [testing](docs/agents/testing.md)
- **PHPStan baseline is line-keyed** — after editing baselined code, regenerate it and verify `git diff phpstan-baseline.neon` adds **0** entries; start chains `Model::query()->with([...])` and put IN-filters inside `where(Closure)`. → [testing](docs/agents/testing.md)
- **A tracked env file carries no real `APP_KEY` (#953)** and the gitignored working `.env` **must** have one. `composer verify` fails fast if `.env` is missing — deliberate, not a bug. → [testing](docs/agents/testing.md)
- **E2E only via `scripts/e2e-test.sh`** (swaps `.env`, fresh DB, `:8001`) and `.env.e2e` **must** set `APP_LOCALE=fa` — without it 11 Persian-text specs fail. Never point e2e at `h_dashboard`; the e2e DB is wiped every run. → [e2e](docs/agents/e2e.md)
- **No external runtime load (script/style/font/tile/iframe/fetch) without a row in `docs/agents/offline.md`; local by default.** → [offline](docs/agents/offline.md)
- **`docs/api/openapi.json` is the committed machine-readable API contract** — regenerate it with `composer openapi` in the same PR as any route/response change (CI fails otherwise); the docs UI stays disabled because its default assets come from unpkg. → [api-contract](docs/agents/api-contract.md)
- **Every `Blade::component()` alias to `App\View\Components` and every render heredoc needs a `MaryUiMirrorTest` contract, or the suite fails** — `NON_MIRRORS` declares the app-owned exceptions. → [features](docs/agents/features.md)

---

## Development Guidelines

### Conventions
- **RTL:** All layouts use `dir="rtl"` at root level
- **CSS:** Tailwind utility classes over custom CSS
- **Pagination:** `LengthAwarePaginator` with `WithPagination` trait
- **Forms:** MaryUI `x-input`, `x-select`, `x-button` components
- **x-select key mapping:** MaryUI defaults to `optionValue='id'` / `optionLabel='name'`; for `value`/`label` options pass `option-value="value" option-label="label"`, or every `<option>` renders **empty** (#706). Build the list in a component method (`typeOptions()`); a bare `$typeOptions` is undefined in Blade.
- **Modal:** `x-modal` with `close-on-backdrop`
- **Test Review Rule:** Every code change MUST include test review. Before finalizing: (1) check if existing tests cover the changed code, (2) add/update tests for new behavior, bug fixes, or contract changes. No code change ships without corresponding test coverage verification.
- **Factories:** 18 factories exist under `database/factories/` — `Ticket` DOES use `HasFactory`, so `Ticket::factory()` works (old 'no `HasFactory`' gotcha was wrong, #983); `created_at` is not fillable — back-date with `forceFill([...])->saveQuietly()`.
- **Formatting:** run `vendor/bin/pint --dirty --format agent` before finalizing PHP changes.
- **Tinker:** `php artisan tinker --execute '...'` — single quotes to prevent shell expansion. Prefer `database-query`/`database-schema` Boost MCP over raw SQL.
- **Artisan:** New migrations use `YYYY_MM_DD_000001_description.php` (sequential daily counter); pass `--no-interaction`.
- **Frontend rebuild:** After frontend changes run `npm run build`.
- **JS lint/format:** `npm run lint`/`format` after `resources/js/` changes; `npm test` runs Vitest (`tests/js/`). `composer verify` runs lint, `format:check`, `tsc -p tsconfig.js.json` and the `// @ts-check` ratchet (#1886).

### Composer Scripts
```bash
composer test         # ensure-test-app-key (only if .env.testing has none) + config:clear + route:clear + XDEBUG_MODE=off php artisan test
composer verify       # FULL gates: preflight + APP_KEY + view:clear + pint --test + JS gates + phpstan + suite  ← run before push
composer verify tests/Feature/TodoLivewireTest.php   # same FULL gates; only the *test* step is narrowed
composer verify:fast <path>   # local TDD loop: Pint on <path> only, PHPStan skipped — NOT CI-equivalent
composer dev          # concurrently: php artisan serve + queue:listen + npm run dev
composer pint         # Pint --dirty --format agent (auto-staged PHP)
composer phpstan      # phpstan analyse --no-progress
composer phpstan-baseline  # phpstan analyse --generate-baseline
composer hooks:install  # git config core.hooksPath .githooks
```

> Verification layers (pre-commit Pint, pre-push full PHPStan, CI as the final authority) and all hook gotchas: [testing](docs/agents/testing.md).

### Laravel Boost (MCP)
Prefer `database-query`, `database-schema`, `search-docs`, `get-absolute-url`, `browser-logs` over manual alternatives; always search docs before code changes. When no MCP transport is available: `php scripts/boost_tool.php <tool> '<json-args>'` (e.g. `php scripts/boost_tool.php application-info '{}'`).

Discover MCP tools with `tool_search`, load schemas with `tool_describe`, invoke with `tool_call`.

---

## Code Intelligence (CodeGraph)

[CodeGraph](https://github.com/colbymchenry/codegraph) — local (100% on-machine, SQLite, no API keys) code knowledge graph for PHP/Laravel and cross-language flows.

**Hermes Agent MUST use CodeGraph for code-understanding tasks.** Before crawling files with grep/glob/Read to answer a structural question, run `codegraph explore` / `codegraph query` first.

```bash
codegraph explore "how does AccessService accessibleUnitIds resolve unit hierarchy"
codegraph status .
```

> Index is per-machine. `codegraph sync` catches up if a session edited files while no index was running.

### CI/CD

`.github/workflows/test.yml` runs on PRs with **seventeen** jobs — fourteen blocking (`lint`, `js-lint`, `test`, `js-typecheck`, `e2e-1`, `e2e-2`, `e2e-3`, `csp-enforcing`, `smoke`, `mutation-http`, `mutation-domain`, `mutation-support`, `livewire-test-guard`, `phpstan`) and three `continue-on-error` (`coverage-report`, `typecheck`, `test-php86`). Job table + yq derivations: [testing](docs/agents/testing.md). Coverage is CI-only.

---

## Debugging Checklist

When code fails or tests break, follow this order:
1. **CodeGraph** — `codegraph query "<class/service>" --limit 5` for context
2. **Boost MCP** — `php scripts/boost_tool.php db-schema '{}'` or `php scripts/boost_tool.php query '{"sql":"..."}'`
3. **Context7** — query Laravel docs for framework-specific questions
4. **Tinker** — `php artisan tinker --execute '...'` for quick DB checks
5. **Pest** — `composer test` to verify nothing regressed

---

## Where the Detail Lives

| Topic | File |
|---|---|
| Access control, scope semantics, sidebar ↔ route contract, hardware-audit scoping | `docs/agents/access-control.md` |
| API endpoints & token abilities, security headers, CSP reporting, notification API, CORS | `docs/agents/api-auth.md` |
| OpenAPI contract (`docs/api/openapi.json`, Scramble, error envelope, drift check) | `docs/agents/api-contract.md` |
| Zabbix integration (`ZabbixClient`/`ZabbixResult`, sync logs, connection test, polling) | `docs/agents/zabbix.md` |
| Leaflet maps & GIS (map-store lifecycle, boundaries, draw toolbar) | `docs/agents/maps.md` |
| Feature contracts (exports, queued jobs, scheduler, unit tree, daily windows, settings) | `docs/agents/features.md` |
| Testing & verification detail (Pest counts, PHPStan baseline, git hooks, CI job table) | `docs/agents/testing.md` |
| Livewire behavioural coverage (definition, report/JSON, per-PR guard, baseline) | `docs/agents/livewire-testing.md` |
| E2E (Playwright setup, `.env.e2e`, helpers, failure table) | `docs/agents/e2e.md` |
| Persian search & normalization (folding, ZWNJ, `LIKE`) | `docs/agents/search.md` |
| Offline / external runtime dependencies (audit, tile host) | `docs/agents/offline.md` |
| Data model: every table, column, constraint, index, PostGIS geometry and the ERD | `references/data-model.md` |
| API reference, scheduler details, deployment, performance | `references/api-endpoints.md` |

### Issue tracker

Issues and specs live as GitHub Issues on `asgarimehdi/h-dashboard`. `.scratch/` is a local scratch directory, not a tracker. See `docs/agents/issue-tracker.md`.

### Domain docs

Single-context Laravel app - no `CONTEXT.md`; vocabulary and decision records live in the core rules, the topic files, and governing issue comments. See `docs/agents/domain.md`.

### Hermes session rules

Read `docs/agents/hermes-session-rules.md` before the first commit of a session.

## Contracts docs (#2258)

- Preserve existing behavior; test before and after changes.
- Never weaken CI or quality gates (tests, Pint, PHPStan, coverage, mutation, E2E).
- Destructive or architectural changes need explicit owner permission.
- Separate contract (desired) from implementation (current): never present contracts docs as current truth without reconciliation with code.
- Update docs when a contract changes.
- Current implementation: Laravel + Livewire modular monolith. Rust, Flutter and an independent backend are future targets only; no Flutter app exists.
- Index: [docs/README.md](docs/README.md) · Traceability: [docs/contracts-traceability.md](docs/contracts-traceability.md) · Conflicts: [docs/contracts-conflicts.md](docs/contracts-conflicts.md)
