# Testing & Verification (Pest, PHPStan, Hooks)

| Canonical repo: https://github.com/asgarimehdi/h-dashboard (base branch `beta`).
| Every clone of it is a fork — never hardcode a fork URL or branch, read
| `git remote -v` / `git branch --show-current` first.
| Split out of `AGENTS.md` on 2026-10-16; that file keeps the one-line rules and
| the map of where each topic lives.

### Local Verification & Git Hooks (issue #739)

Feedback comes in three layers. The hook layers stay **light on purpose**: a
commit hook that costs a minute is a hook the team bypasses with `--no-verify`,
which is worse than no hook. CI stays the only authority.

| Layer | What runs | Why there |
|---|---|---|
| `pre-commit` | Pint on staged PHP files | Seconds; catches the most |
| `pre-push` | **Full** PHPStan, plus the JS gates when the pushed range touches `resources/js/**` or `package*.json` (never `npm ci`); tests only if `VERIFY_TESTS` names them | Deterministic with the baseline |
| CI | Everything | The final authority |

- Hooks are **versioned** in `.githooks/` and activated with `core.hooksPath`, not
  symlinked by `composer install`. The old `post-install-cmd` symlink only appeared on
  a *fresh* install, so on an already-provisioned machine the light layer was silently
  absent. `composer hooks:install` fixes an existing clone; `php artisan verify:preflight`
  **warns** when hooks are inactive.
- `pre-push` runs PHPStan over the **whole project**, not the staged subset — a
  staged-only path is an analysis route CI never exercises, so errors surfacing only
  through dependencies would never be seen locally.
- On the **first push of a new branch** there is no remote sha, so `pre-push` diffs the
  branch from the merge-base with the base branch (`origin/beta`, then `upstream/beta`)
  and falls back to **every tracked file matching the gate's pathspec** (PHP, or the JS
  paths for the JS gates) when no base ref resolves (fork without `beta`, shallow
  clone) — the gate runs instead of silently skipping. A docs-only new branch still
  skips.
- **Test selection is manual, never heuristic.** Livewire components are single-file
  Blade views, so no `app/… → tests/…` mapping exists. A heuristic could report green
  without ever running the failing test — an intermittently broken gate is worse than
  no gate. The **behavioural** picture is reported instead: `scripts/coverage-report.sh`
  and `scripts/livewire-test-guard.php` distinguish a component that has a test from
  one whose test asserts a database row, event or error. Definition, baseline and the
  per-PR ratchet: [livewire-testing](livewire-testing.md).
- `composer verify` reproduces CI's **test job** and the **code checks** of the
  `js-lint`/`js-typecheck` jobs (via `scripts/js-gates.sh`), not their `npm audit`
  step — the advisory DB is live (§Dependency audits) and it needs the network —
  and not the coverage gate: CI also runs `--parallel --coverage --min=80`, which
  needs pcov. Coverage is CI-only. It runs the suite **serially** like `composer test`.
- `composer verify:fast <paths>` is the **local TDD loop**: Pint runs on the named
  paths only and PHPStan is skipped, announced by a banner; the JS gates always run
  (they cost ~2 s). It is not CI-equivalent
  and never replaces the default before a push — `pre-push` still runs full PHPStan.
- The preflight **exits 2** (distinct from 1) so callers can tell "your machine is
  wrong" from "your code is wrong". It resolves the effective test database from
  PHPUnit's own precedence — an exported `DB_DATABASE` (or a `DB_URL`) beats
  `phpunit.xml`, because those `<env>` entries carry no `force="true"`. Never run
  `migrate:fresh` before it: a mis-resolved database destroys real data.

- Branch-sync helper (#744): `scripts/sync-beta.sh` reports `behind X, ahead Y` against the **explicit** `origin/beta` ref and fast-forwards only when safe — never auto-merges (exit 1 on divergence).

## Running Tests (Pest)

Pest is the test runner. Uses **Livewire 4.4**, separate PostgreSQL test database `h_dashboard_test`.

> **✅ Latest full-suite figure:** re-derive with `composer test` and record the `Tests:` line **with the SHA, the date, the PHP version and the status word** (PHPUnit 12 reports `deprecated` instead of `passed` when a deprecation is raised during bootstrap; until #1565 the eager `PDO::MYSQL_ATTR_SSL_CA` fetch in `config/database.php` did exactly that on PHP 8.5 with `pdo_mysql` loaded). Last measured on `beta @ 77cf7a26` (+ #1565, which replaces that fetch with the PHP-version ternary in both MySQL-family blocks and arms `failOnDeprecation`), 2026-11-17, PHP 8.5.12 with `pdo_mysql` loaded: `Tests: 3519 passed (13018 assertions)`, 486.41 s serial — 3,519 runner rows. **`composer test`** is the one-command way. It bakes in the three environment gotchas.
>
> Re-derive these numbers with the command this line names — run `composer test` and copy its `Tests:` summary verbatim; never re-stamp a figure you did not just produce. The 2026-10-16 stamp read `2303 passed, 2 risky, 6644 assertions` (~517s serial); the one before it read `1687 passed, 4268 assertions, ~289s serial` (2026-10-01) and had drifted by **+616 tests / +2376 assertions** before anyone noticed (#983).
>
> **`.env.testing` no longer ships a key (#953).** It is git-tracked, so the `APP_KEY` was blanked there like in every other template — and it is the file `APP_ENV=testing` loads, so a clone that has never run the suite has no key. `composer test` now generates one **only when there is none** (`scripts/ensure-test-app-key.php`) and leaves an existing key byte-identical. Nothing to do by hand; the script never prints the key and never rotates one.
>
> **A zero-assertion test now fails the run.** `failOnRisky="true"` in `phpunit.xml` (issue #1501) turns PHPUnit 12's default `beStrictAboutTestsThatDoNotTestAnything` warning into a non-zero exit, so a test body that ends in `// Should not throw` and never calls an assertion helper can no longer land on `beta`. Name the offenders before pushing: `./vendor/bin/pest --testdox-summary 2>&1 | grep 'did not perform any assertions'`, or `./vendor/bin/pest --log-events-text=/tmp/pest-events.log` and then `grep 'Test Considered Risky' /tmp/pest-events.log`. (`failOnDeprecation="true"` is now **armed** (#1565): it was turned on only after the eager `PDO::MYSQL_ATTR_SSL_CA` fetch left the bootstrap path and a full PHP 8.5 + `pdo_mysql` run measured clean — zero `deprecated`. A deprecation from PHP or a vendor now fails the suite, so expect the non-blocking PHP 8.6 job to go red first; PHPUnit's own deprecations need `failOnPhpunitDeprecation`, a separate switch. `failOnWarning` stays **off** on purpose — separate decision.) If a Pest run fails with `database "h_dashboard_test" does not exist` on a handful of tests while the rest pass, it is a transient Postgres hiccup — re-run the file, then the suite.

### Key test files
Counts are **method** counts; `php artisan test <file> --list-tests` prints one line per **runner** row (method × `#[DataProvider]` rows) and is the authoritative source. A plain grep is wrong in *both* directions: `test(` also matches `Livewire::test(` (46 vs 21 in `MaintenanceLivewireTest`), and `public function test` also matches stub methods named `testApiConnection()` (13 vs 10 in `ZabbixAdapterTest`). Re-derive with `php artisan test <file> --list-tests | grep -c ' - '` — never hand-count.

| File | Tests | Purpose |
|---|---|---|
| `tests/Feature/ApiAbilityTest.php` | 66 | Real Bearer tokens per ability (#690) |
| `tests/Feature/TodoLivewireTest.php` | 37 | Todo Livewire component |
| `tests/Feature/PersonsExportTest.php` | 39 | Personnel export (12 columns, filters, breadcrumb) |
| `tests/Feature/UnitsExportTest.php` | 25 | Units Excel export (8 columns incl. «شهرستان») |
| `tests/Feature/SyncZabbixObservabilityTest.php` | 10 | `zabbix_sync_logs` rows and the dashboard banner (#740) |
| `tests/Unit/PersianNormalizerTest.php` | 11 | `normalizeForSearch`, `escapeLikeWildcards`, `normalizeForQuery` |
| `tests/Feature/SecurityHeadersMiddlewareTest.php` | 33 | Headers incl. `Reporting-Endpoints`; CSP report bodies; exception-path headers (#2006) |
| `tests/Feature/Jobs/JobsTest.php` | 21 | Archive / clean / generate jobs |
| `tests/Feature/MaintenanceLivewireTest.php` | 21 | Maintenance schedule CRUD |
| `tests/Unit/ZabbixAdapterTest.php` | 10 | `ZabbixResult` failure classification with a stub client (#741) |
| `tests/Feature/NotificationApiTest.php` | 17 | Notification API endpoints incl. `since`/ETag (#2141) |
| `tests/Feature/CoverageReportComponentTableTest.php` | 7 | Livewire report contract: table, partials, JSON artifact, CI jobs (#2048) |
| `tests/Feature/LivewireCoverageAnalyzerTest.php` | 11 | Parser + behavioural classifier + changed-component guard (#2048) |

> Per-file counts, not the suite total — use `composer test` output for anything you assert in CI.

### Prerequisites
```bash
docker compose -f docker-compose-pgsql-.yml up -d      # PostGIS on :5432, Redis on :6379
pg_isready -h 127.0.0.1 -p 5432                        # Verify PostGIS healthy
```

**Redis is NOT required for tests** — `phpunit.xml` forces `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`.

### Ensure test database exists
```bash
psql -h 127.0.0.1 -U h_dashboard -d postgres -c \
  "CREATE DATABASE h_dashboard_test WITH OWNER=h_dashboard;"
```

> **No `TEMPLATE=template_postgis`.** PostGIS is enabled by the migrations themselves — `2025_03_20_000009_create_boundaries_table.php` runs `CREATE EXTENSION IF NOT EXISTS postgis` before it creates any geometry column, and four later migrations do the same for `pg_trgm`/geometry. A plain database is enough, and this matches `verify:preflight`, which checks `pg_available_extensions` rather than the existence of a template. Requiring `TEMPLATE=template_postgis` fails outright on a server that has the extension available but not that template — which is exactly the plain `postgis/postgis` image the compose file uses.

### Clear cached config/routes BEFORE running (critical!)
```bash
php artisan config:clear      # must be clear so phpunit.xml can override DB_*
php artisan route:clear       # removes routes-v7.php — fixes Livewire endpoint-hash mismatch
```

### Run
```bash
composer test                 # RECOMMENDED: clears config+routes, runs with XDEBUG_MODE=off
# For a single file:
XDEBUG_MODE=off php artisan test tests/Feature/TodoApiTest.php
```

### Common failure → cause
| Symptom | Cause | Fix |
|---|---|---|
| `NOAUTH`/`WRONGPASS` on Redis | cache still on redis — only `CACHE_DRIVER` set | `config:clear` + use `CACHE_STORE=array` |
| Connection refused (pgsql … 5432) | config cache from `.env`/`.env.testing` wins, or the PostGIS container is down | `config:clear` (+ `docker compose -f docker-compose-pgsql-.yml up -d`) |
| `404` on `->set()`/`->call()`, mutations don't persist (~75 failures) | Livewire endpoint hash mismatch (stale `routes-v7.php`) | `config:clear && route:clear` |
| HTTP 500 on date validation: `Cannot create dynamic property DateMalformedStringException::$xdebug_message` | Xdebug `develop` mode | `XDEBUG_MODE=off` |
| bare `vendor/bin/pest` → usage text | no path argument | pass `tests/` |
| Parallel: ~35 flaky `PermissionDoesNotExist` | spatie cache shared across workers | Keep `CACHE_STORE=array` in phpunit.xml |

## Gotchas (transplanted from the former `## Gotchas Quick Reference`)

| Gotcha | Details |
|---|---|
| Rebuilding a lost `.env` | `.env` is gitignored. Rebuild from `.env-example-github` (the committed dev template) plus the secrets already resolved in `.env.e2e`, override `APP_URL=http://127.0.0.1:8000` and `DB_DATABASE=h_dashboard`, then drop any line whose value still contains `secrets.` (CI placeholders) or artisan dies with "environment file is invalid". **Then run `php artisan key:generate` — never copy a key.** `.env-example-github` ships `APP_KEY=` blank since #953: it is the master secret, it used to sit committed in that template (and three siblings) since 2026-02-07, and copying it is exactly how it reached developer machines. Confirm with `php artisan about --only=environment` (expect `local`, locale `fa`). `parse_ini_file('.env')` fails here — unquoted parens — so scan lines with a regex instead |
| A tracked env file must never carry a real `APP_KEY` (#953) | `.env.example`, `.env.example.pgsql`, `.env-example-github`, `.env.testing` and `.env.e2e.example` all ship `APP_KEY=` **blank**; `php artisan key:generate` produces the value per clone. `scripts/check-app-key-leak.php` fails the build on a non-empty one and runs from **both** `scripts/verify.sh` and the `lint` job in CI (the issue's step 3 said "fail the job" — `verify.sh` alone never runs in CI — see the CI jobs table below for the current job set). Two rules make the guard usable: it reports **tracked files only** (your working `.env` is gitignored and MUST have a key), and it **never prints the value** (a CI log that echoes the secret republishes it). It reads the **git index**, not the working tree, so a per-clone key generated locally is not a finding. **`.env.testing` is tracked AND load-bearing**: `LoadEnvironmentVariables` swaps the env file to it when `APP_ENV=testing` and dotenv is immutable, so a blank key there beats a good `.env` key and kills >1000 tests with `MissingAppKeyException`. That is why `composer test` starts with `php scripts/ensure-test-app-key.php`, which generates one **only when there is none** — an unconditional `key:generate` would rewrite the tracked file on every run and put a fresh key one `git add` from a commit. Pinned by `AppKeyLeakGuardTest`, `AppKeyGuardWiringTest` and `TestAppKeyBootstrapTest` |
| Faker names can collide with a `LIKE` filter | `PersonFactory` draws `fa_IR` `firstNameMale()`. "علی" itself (3/3000) and names containing it like "ابوعلی" (13/3000) come up in ~0.4% of draws, so a test filtering "علی" with `assertDontSee` on its own row flakes under `executionOrder="random"`. Pin both names explicitly in the test — do NOT fix it in `PersonFactory`, other tests assert on the raw faker value |
| Cache keys collide across tests | Postgres sequences are non-transactional, so `RefreshDatabase` restarts ids at 1 every test. `AccessService` keys on `accessible_units:v{version}:{user_id}:{session_unit_id}:{md5(baseIds)}` — byte-identical across tests, so a stale answer leaks from one test into the next. Put the flush in the base `TestCase::setUp()`, not in a test class — the seeder bump happens in the child's `setUp()`, which runs after `parent::setUp()`, so one flush there covers every class and needs no ordering rule. Never flush inside a test method |
| Parallel workers get their OWN database | Pest/Laravel creates `h_dashboard_test_test_{1..N}` per worker (`TestDatabases`), so workers do NOT share a database. Verified by listing the databases. If a parallel-only failure appears, suspect shared *in-process* state (cache keys, static properties), not the DB |
| Testing a cache fix | Assert through the component or the service, never by poisoning a key and expecting it to be ignored — that tests your own poison, not the flush. A test that only passes in isolation is asserting `setUp`, not the fix; assert the behaviour a user sees |
| Factories | **18 factories** exist under `database/factories/` (`ls database/factories/*.php \| wc -l`) — do not hand-roll inserts or claim only `UserFactory` exists. **`Ticket` DOES use `HasFactory`** (`/** @use HasFactory<TicketFactory> */ use HasFactory, HasOrganizationalScope;`), so `Ticket::factory()` works and `TicketFactory` is live — **23** `Ticket::factory()` calls across five files (`tests/Feature/TicketWorkflowTest.php` 14, `tests/Feature/TicketStatusTransitionTest.php` 4, `tests/Feature/CacheVersionMigration1348Test.php` 2, `tests/Feature/ReportsAdvancedAggregateParityTest.php` 2, `tests/Feature/BackupFullRestoreTest.php` 1; `grep -rno 'Ticket::factory()' tests/ \| wc -l`) — re-derive, never hand-count. The row that used to claim otherwise was wrong and told agents to delete a working factory (#983). `Ticket::create([...])` (as in `TicketsInboxLivewireTest`) is still fine where a test wants explicit columns, not because the factory is dead. `created_at` is not fillable, so a back-dated ticket needs `forceFill(['created_at' => ...])->save()` |
| An exported `DB_DATABASE` beats `phpunit.xml` | The `DB_*` `<env>` entries in `phpunit.xml` have no `force="true"`, so PHPUnit skips them when the variable already exists (`vendor/phpunit/phpunit/src/TextUI/Configuration/PhpHandler.php:140`). `DB_URL` is not in `phpunit.xml` at all and outranks everything. `php artisan verify:preflight` resolves the real value — read `.env` or `phpunit.xml` directly and you will check the wrong database |
| `expectsOutputToContain` matches ONE line per expectation | `PendingCommand`'s buffered mock consumes a written line with the first substring that matches it, so two substrings on the same line can never both be asserted. Put each claim on its own output line |
| `assertStringNotContainsString` returns void | Chaining `->and()` after it dies with "Call to a member function and() on null". Same for `assertMatchesRegularExpression` — use separate statements |
| Eloquent chains vs PHPStan (with Larastan) | `Eloquent\Builder` has `@mixin Query\Builder`, so a top-level `whereIn()`/`limit()`/`take()` resolves to the query builder and types the rest of the chain `Collection<int, stdClass>`. Start chains `Model::query()->with([...])` (both declared on Eloquent), put IN-filters inside `where(Closure)`, cap rows with `get()->take(N)` not `->limit(N)->get()`. Do NOT add `@method static whereIn()` to a model to silence this — it re-types every `Model::whereIn()` chain repo-wide and unmasks errors in unrelated files |
| phpstan-baseline is line-keyed | Its entries embed line numbers, so inserting even a comment into a baselined file "unmatches" its entries (`ignore.unmatched` errors). After editing baselined code, run `vendor/bin/phpstan analyse --generate-baseline`, then verify `git diff phpstan-baseline.neon` shows **0 additions** — an addition means a real new error got suppressed |
| `Ticket::create(['created_at' => ...])` is silently ignored | `created_at` is **not fillable** on `Ticket` — the attribute is dropped without error, so every row lands on today and date-window tests pass for the wrong reason. Use `$ticket->forceFill(['created_at' => ...])->saveQuietly()` |
| `Query\Builder::toBase()` does not exist | Only `Eloquent\Builder::toBase()` does. The `@mixin Query\Builder` on `Eloquent\Builder` is one-way, so PHPStan resolves `Ticket::query()` as `Query\Builder` — accept both and branch on `instanceof` rather than adding a `@method` (that re-types the chain repo-wide) |
| `DailySeries` needs explicit generics | `Eloquent\Builder` in a signature without a `TModel` produces `missingType.generics` at level 6. Annotate `@param EloquentBuilder<covariant Model>|QueryBuilder` — otherwise the fix gets buried in `phpstan-baseline.neon` |
| A test must not assert a fixed cell address across a `latest('created_at')` export | `hardware_audits.created_at` is `timestamp(0)` on Postgres, so rows written in the same second tie and their order under `latest('created_at')` is undefined — Postgres decides by physical page layout, so the same test passes on an author machine and fails on CI (issue #886's escape test was red in #920/#923/#924, green in #921/#922, with no commit to blame). In an export test, resolve the column from `headings()` and find the row by its own content; never `getCell('F2')` to mean "the row this test created". Note `paginate()` has the same shape: with a count of 0 it never runs the ORDER BY, so a sort test that seeds nothing passes vacuously |
| `migrate:rollback` may **intentionally refuse** to revert a column (#1525) | Three historical migrations turn a nullable column back into NOT NULL — `tickets.user_id`, `activity_logs.user_id`, `persons.u_id` — and each `down()` now counts its NULL rows and throws *before* its first `Schema::table(`, so Postgres rolls the DDL back, the `migrations` record survives, and the next `migrate` still sees the migration applied. An exception is the only spelling that fails safely: `return false` is a fatal error under `down(): void`, and once the signature is lifted the Migrator ignores the returned value and deletes the record anyway (`Migrator::runDown()`), leaving schema and state divergent. **Consequence in tests:** `TicketFactory` defaults `user_id` to `null` (`database/factories/TicketFactory.php:17`), so a `migrate:refresh` / `migrate:rollback` that reaches `2026_08_29_000005` on a database holding factory-made tickets aborts on purpose — never "fix" that by changing the factory. `MigrationRollbackGuardsTest` pins both directions and fails if a *fourth* migration starts using `->change()` without a guard |

## CI jobs (`.github/workflows/test.yml` — seventeen jobs, fourteen blocking, three informational)

| Job key | Name | Gate |
|---|---|---|
| `lint` | Code Style (Pint) — `vendor/bin/pint --test` | **blocking** |
| `js-lint` | JS Lint & Format (ESLint + Prettier) — `npm run lint` + `npm run format:check` + `npm test` | **blocking** |
| `test` | Tests & Coverage — PHP 8.5, PostGIS + Redis containers, `./vendor/bin/pest --parallel --coverage --min=80` → Codecov | **blocking** |
| `phpstan` | PHPStan Static Analysis — `vendor/bin/phpstan analyse --no-progress` | **blocking** |
| `js-typecheck` | Typecheck (resources/js ratchet) — `npx tsc -p tsconfig.js.json --noEmit` | **blocking** |
| `csp-enforcing` | CSP Enforcing Gate (csp.spec.ts + browser-notifications.spec.ts) | **blocking** |
| `smoke` | Smoke Tests (actions) | **blocking** |
| `livewire-test-guard` | Livewire Behavioural Coverage (changed components) — PR-only, full-history checkout, `php scripts/livewire-test-guard.php --base=origin/<base>`; one behavioural test per changed component class (#2048) | **blocking** |
| `coverage-report` | Coverage Report (Blade-aware, informational) — human table + `livewire-coverage.json` artifact + sticky PR comment | `continue-on-error` |
| `typecheck` | Typecheck (Playwright specs, informational) | `continue-on-error` |
| `e2e-1` | E2E Tests (Playwright) - Shard 1/3 — `npx playwright test --shard=1/3` | **blocking** |
| `e2e-2` | E2E Tests (Playwright) - Shard 2/3 — `npx playwright test --shard=2/3` | **blocking** |
| `e2e-3` | E2E Tests (Playwright) - Shard 3/3 — `npx playwright test --shard=3/3` | **blocking** |
| `mutation-http` | Mutation Testing (HTTP) — `--ignore` the domain + support dirs, `--min=41` | **blocking** |
| `mutation-domain` | Mutation Testing (Domain) — `--ignore` the HTTP + support dirs, `--min=41` | **blocking** |
| `mutation-support` | Mutation Testing (Support) — `--ignore` the HTTP + domain dirs, `--min=41` | **blocking** |
| `test-php86` | PHP 8.6 Preview (non-blocking) | `continue-on-error` |

**Dependency audits (#1506).** No job was added — two steps ride the existing blocking jobs, so the job count and the branch-protection required checks are unchanged. `lint` runs `composer audit --locked --format=json --no-interaction --abandoned=report` *before* `composer install` (a `--locked` audit needs only `composer.lock`, so no dependency code, script or plugin executes first) and pipes the JSON to `scripts/dependency-audit-gate.php`; `js-lint` runs `npm audit --package-lock-only --audit-level=high` before `npm ci` (the lock-only form works without `node_modules`). The **blocking set is Composer `critical`, `high` and a null severity**, and npm `high`/`critical`; `medium` (npm spells the same tier `moderate`) and `low` are printed and written to the step summary but never fail the step, and `abandoned` packages are reported without failing — `--abandoned=report` asks Composer for exactly that. Advisory-level counts, not table rows: the npm audit reports **8 advisories on 3 packages** (registry `metadata.total` 9) — concurrently, eslint and @eslint/config-array carry no advisories of their own and appear only as meta-vulnerability entries in npm's per-package report. Null blocks because Packagist serves null severities for several symfony advisories and they are real issues (path escape, host-header bypass, YAML DoS), while `--ignore-severity` cannot exclude them: Composer applies that filter only to string severities, and validates no value at all, so a `moderate` typo in place of `medium` silently switches the filter off. The script, not the exit code, is the composer decision — `composer audit` exits 1 both for an advisory and for a hard failure, while the script exits 2 when the JSON is missing/invalid or `unreachable-repositories` is non-empty (the advisory list cannot then be proven complete). The advisory DB is live: a new advisory can redden an unrelated PR, and the fix is a lock refresh in its own PR or a documented allowlist — never `continue-on-error`, `--ignore-severity` or `npm audit fix --force`.

**JS unit tests (#1944).** Vitest `^5.1.2` rides the same blocking `js-lint` job as a step after format:check — no job was added, so the job-count / blocking contract is unchanged. Tests live in `tests/js/` (outside `resources/js/`) deliberately: `tsconfig.js.json` includes only `resources/js/**/*`, so tests under `resources/js/` would enter the `tsc` ratchet (#1453) and the `js-typecheck` job. `vitest.config.js` is separate from `vite.config.js`, so the Laravel/Tailwind plugins are not loaded. `eslint`/`prettier` still glob only `resources/js/**/*.js`, so `tests/js` is not linted or formatted — the same gap `tests/e2e` has, a known trade-off. `passWithNoTests` is intentionally NOT enabled (a green empty suite would hide a broken include glob); runner and seed tests ship together. Source files are not refactored for testability: the `Alpine.data()` factories are reached through a three-line stub.

**Contract conformance gate (#2341).** The blocking `js-lint` job now runs `npm_config_loglevel=silent npm run contract:validate` and passes its JSON summary plus exit status to `scripts/contract-validate-gate.mjs`. The runner exits 2 while endpoint bindings are incomplete — on beta 29 of the 33 scenario operations have no binding in `docs/contracts/tests/endpoint-bindings.example.json` — so `tests/contracts/validate-baseline.json` pins that documented gap. The gate fails on a structural error, an invalid binding, a newly unbound operation, a newly bound operation whose baseline was not updated, or a changed fixture/scenario shape; update the baseline in the same PR that changes binding coverage. `contract:run` is intentionally NOT wired: runner v1 creates no fixtures and there is no HTTP fixture-adapter endpoint (only the `contract-fixtures:prepare`/`cleanup` Artisan commands), and it would exit 1 while the capability profile still excludes 19 aliases. Runner logic stays covered by `tests/js/contract-runner.test.js` in the same job.

**Production dependency surface (#1749).** The same `lint` job runs `php scripts/assert-prod-dependency-surface.php` right after the lock check. It asserts that `laravel/boost` and `laravel/tinker` are not in `require`/lock `packages`, and that every lock `packages` entry is reachable from the `require` roots. The reachability half is the point: `composer update --lock` after moving a package in `composer.json` changes only `content-hash`, leaves the package in `packages`, and still passes `composer validate --strict --check-lock` — so production would keep installing it. `composer verify` runs the same guard as step 3d.

`mutation-http`, `mutation-domain` and `mutation-support` split the old single `mutation` job (2026-11-29, #2003): each shard runs the same setup — checkout → Composer install → migrations → `pest --mutate --parallel --covered-only --min=41 --ignore='<other shards\' directories>'` — with no `npm ci` and no Vite build (#1185). The three shards partition `app/` exactly (every file is in one shard), but the grouping is **balanced by measured mutant score, not by layer purity**: a pure Http/Domain/Support split left the support shard at 36.67% (HardwareImport, NormalizePersianText and PersianNormalizer are mostly untested), below the floor. The shipped partition is the unique directory-atomic one that clears 41% on every shard with the widest margin — HTTP: `Http`/`View`/`Policies`/`Providers`/`Exceptions`/`Observers`/`Models` (42.40%); Domain: `Services`/`Console`/`Jobs`/`Rules`/`Exports`/`Imports` (41.89%); Support: `Support`/`Traits` (44.86%) — measured on run 46244877278. Their mutant sets are disjoint and sum to the old single-job count (1004 on #1893; 858 on `46f9cbc`). `--ignore`, not `--class`: `--class` bypasses `@covers` scoping (1004 → 9134 mutants) and its per-mutant `--filter` argument exceeded Linux's 128 KB limit (E2BIG). Mutation is blocking since #1502: each shard's `--min=41` is a starting ratchet on the measured beta floor (41.84%, 359/858 mutants on `46f9cbc`), chosen with a ~0.8pp noise margin; calibrate a shard's floor from its own measured score, never silently lower it. The shards run in parallel with each other and with `e2e`, so while green the wall time is the slowest shard. Each shard's `timeout-minutes: 45` is a cap, not the expected duration.

> Derivation, re-run after any workflow change — no hand count:
> ```bash
yq -r '.jobs | keys | join(", ")' .github/workflows/test.yml              # lint, js-lint, test, coverage-report, livewire-test-guard, typecheck, js-typecheck, e2e-1, e2e-2, e2e-3, csp-enforcing, smoke, mutation-http, mutation-domain, mutation-support, phpstan, test-php86
yq -r '.jobs | to_entries | map(select(.value."continue-on-error" != true) | .key) | join(", ")' .github/workflows/test.yml   # lint, js-lint, test, livewire-test-guard, js-typecheck, e2e-1, e2e-2, e2e-3, csp-enforcing, smoke, mutation-http, mutation-domain, mutation-support, phpstan
> ```

## Derivable invariants (stamp hygiene, #983)

- `InteractsWithTestSetup` usage is counted by `grep -rlE 'use[^;]*InteractsWithTestSetup[^;]*;' tests/ | wc -l` (**214** on `beta @ 5c9f7fbd`, 2026-11-13; the #983 stamp read 110) — a bare `grep -rl 'InteractsWithTestSetup'` also matches the trait file itself and reads 215. Re-derive, never hand-count.
- **214 of the 268** `tests/Feature/**/*Test.php` files consume the shared trait; the other **54** do not (`AppKeyGuardWiringTest`, `LoginLivewireTest`, `Jobs/SendNotificationJobTest`, …), so "every Feature test" is not a rule — re-derive with `comm -23 <(find tests/Feature -name '*Test.php' | sort) <(grep -rlE 'use[^;]*InteractsWithTestSetup[^;]*;' tests/ | sort) | wc -l`. The standard `setUp()` lives in `tests/Feature/ApiAbilityTest.php` — `PermissionSeeder` + `seedLookupTables()`.
- Hand-rolled lookup seeding is **ratcheted at 0** (#1044): `php scripts/find-hand-rolled-lookup-seeding.php`, wired into `composer verify` as step 3c. A test file containing `DB::table('tahsils'|'estekhdams'|'semats'|'radifs')->insert` must also consume `InteractsWithTestSetup` (or call `seedLookupTables()`), otherwise the guard exits 1. A file that legitimately needs an *extra* lookup row may keep an explicit insert as long as it uses the trait too. The trait's own contract is pinned by `tests/Feature/InteractsWithTestSetupTest.php`.
- All **31** Eloquent models under `app/Models/` (`ls app/Models/*.php | wc -l`) carry `@property` PHPDoc annotations (#671) — update the annotation when a column/cast changes; PHPStan level 6 + baseline depends on them.
