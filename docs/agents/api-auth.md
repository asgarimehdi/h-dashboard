# API, Auth, Headers & Notifications

| Canonical repo: https://github.com/asgarimehdi/h-dashboard (base branch `beta`).
| Every clone of it is a fork — never hardcode a fork URL or branch, read
| `git remote -v` / `git branch --show-current` first.
| Split out of `AGENTS.md` on 2026-10-16; that file keeps the one-line rules and
| the map of where each topic lives.

## Authentication

**Laravel Sanctum** with two modes:

| Mode | Routes | Auth Method |
|---|---|---|
| **Web (Session)** | Livewire UI pages | Cookie-based session via `web` guard |
| **API (Token)** | `/api/*` routes | Bearer token via `sanctum` guard |

- Livewire components expect session-based auth. **API tokens are NOT accepted** for Livewire pages.
- Login form at `/login`. API login: `POST /api/login` with `n_code` + `password` (throttled 5/min per account **and** per IP; the per-account key is the submitted `n_code`, so rotating IPs does not reset it — #1666).

### Token lifecycle & pruning (#1820)

`POST /api/login` mints a fresh token named `flutter-app` on every call (a fixed name string in `routes/api.php`; it does not imply a Flutter client ships in this repo) and keeps at most `SANCTUM_MAX_TOKENS_PER_USER` (default `10`) live tokens per user: mint and prune run in one transaction, serialised on the user's row (`SELECT … FOR UPDATE`), and the prune deletes the user's oldest **active** rows by `id` beyond that cap (rotated/revoked history is ignored), so within that transaction the token just returned is never the one deleted (#1837, active-only by #2176, concurrency lock #2224). Since #2238 the login also re-reads the holder **under that lock** (a fresh `User::withTrashed()->lockForUpdate()` instance that must be non-trashed, keeps the same password hash and the same `n_code`) and derives `abilities` from that locked snapshot for both the minted token and the response — so a password reset, deactivation or ability downgrade committed while the login was waiting for the lock answers the same generic `401 {"message":"Credentials not match"}` with no token minted (and a fixed `api.login.recheck_failed` warning carrying only `user_id`). The self-service password change (#2251) takes the user row lock first inside its transaction and deletes tokens on the locked instance, serialising on `users → tokens` (no pivot is involved); the two bulk revocations (role and permission delete/rename) take the same holder rows lock in `id` order **before** mutating; refresh (#2238) likewise reads abilities from a fresh user after taking its existing users-row lock; family revocation on reuse (#2257) takes the same holder-row lock before its family `UPDATE`, so a refresh minting a successor while a replay waits is either seen by that `UPDATE` or loses its own locked re-check. Every holder-locking revocation path therefore uses the lock order `users → pivot (where touched) → tokens`; user deactivation through `users.index::delete()` and `users.index::updateUser()` first lock the target plus every live `admin` holder in one `users.id`-ordered `FOR UPDATE` set (`RoleGuard::lockAdminSurvivorSet()`, #2252), so the last-admin guard's count and the write serialise against each other instead of deadlocking. The row lock also makes the cap hold across simultaneous logins instead of only in sequence; with `cap = 1` a later login still legitimately prunes the previous one. A single-live-token policy is still an open product decision — set the env var to `1` to opt in without a code change. Tokens are minted with `expires_at = now + SANCTUM_TOKEN_EXPIRATION` when the configured expiration is positive, and `expires_at = NULL` when it is `0`. That column is **metadata for the client**, not the hard deadline on its own: the guard ANDs `created_at + expiration` with `expires_at`, so no token outlives 24h from its own creation and setting a farther `expires_at` cannot extend it (#2138, see `config/sanctum.php`). Login returns `expires_at` (ISO-8601 UTC) and `expires_in` (seconds) beside `token` so the client can refresh before a 401.

- `sanctum:prune-expired` runs daily at 05:30 (between `imports:prune-sheets` 05:15 and `reports:generate-daily` 06:00) with Sanctum's default 24-hour grace, so a row is deleted once `expires_at` is more than 24h past **or** `created_at` is more than `expiration + 24h` old — 48 hours with the default `SANCTUM_TOKEN_EXPIRATION=1440`. Since #2138 login/refresh write `expires_at = created_at + expiration`, both branches fire at the same 48-hour mark.
- **Lineage (#2176):** every login mints an independent, unguessable `family_id` (UUID) for the token it returns. A rotation mints the replacement in the SAME family; the consumed row is kept and soft-revoked (`rotated_at` + `revoked_at`) instead of deleted, so Sanctum's `findToken()` can still resolve a replay. A family never identifies a user — one user can hold several unrelated families (one per login/device).
- `POST /api/token/refresh` (#2138) **rotates** only the caller's current token: it mints a new `flutter-app` token with abilities rebuilt from `getApiTokenAbilities()` (never copied from the old row, so a #1823 grant/revoke is reflected), inherits the old row's `family_id`, and soft-revokes the old row in one transaction — mint first, so a mint failure never leaves the caller tokenless. Rotation first takes the same per-user `SELECT … FOR UPDATE` on the `users` row that login takes, **before** locking the token row (#2227), then takes a `SELECT … FOR UPDATE` on exactly the caller's row and re-checks it before minting; refresh and login's mint+prune are therefore serialised in the same `users → tokens` order. Two concurrent refreshes of the same token are serialised, the loser gets a plain `401` (the row exists but is already revoked), and the conditional update must change exactly one row (otherwise the fresh mint is rolled back). The **active** count therefore cannot grow under concurrency, so `SANCTUM_MAX_TOKENS_PER_USER` holds (#2168, #2227). If a concurrent login at the cap wins the user lock first and prunes the refreshable token, rotation's re-check answers the same plain `401` — logging in again is the documented recovery, not a cap violation. After commit, rotation logs `api.token.rotated` with the old token id and the user id. Refresh is allowed only in the **last 60 minutes** of the token's life; earlier is `400`, and an expired or revoked token is `401` at the guard. Each token keeps its own absolute 24h cap — refresh never extends an existing row in place. The response carries `token`, `expires_at` and `expires_in` like login.
- **Reuse detection (#2176):** presenting a rotated row again is treated as refresh-token reuse. The central Sanctum callback (`Sanctum::authenticateAccessTokensUsing()`, registered once in `AppServiceProvider` via `App\Support\ApiTokenFamilies`) rejects it and revokes **every still-active token of that family only** — the response is the ordinary generic `401 {"message":"Unauthenticated."}`, with no reason and no hint that the token ever existed. Reuse logs exactly one structured `Log::warning('api.token.reuse_detected', …)` carrying only `token_id`, `user_id`, `family_id` and `timestamp`; it never logs the bearer token, its hash, the Authorization header or any secret. Concurrent replays are idempotent through a conditional `UPDATE … WHERE revoked_at IS NULL` (taken after the same holder-row lock, `users → tokens`, #2257): only the request that actually revokes a row logs. There is **no grace window and no idempotency key** — a duplicate refresh is a `401` and the family is revoked; clients must log in again. Other login families of the same user stay valid.
- Expiry, unknown tokens, session-cookie `TransientToken`s and **ordinary logout** are not reuse: logout soft-revokes only the caller's current token family (#1071/#2398), so a replay is just a revoked token; session-cookie logout closes the web session instead (#2448); password change/revoke-all still delete **all** of the user's tokens (#678/#1030/#1823). Only a row that carries `rotated_at` triggers family revocation.
- Password change deletes **all** of the user's tokens (#678/#1030); logout soft-revokes only the caller's current token family on the Bearer branch (#1071/#2398) and closes the current web session on the session-cookie branch (#2448); refresh rotates only the caller's current token (#2138). None of these paths is a substitute for the prune.
- Deactivating a user through `users.index`'s `delete()` deletes **all** of that user's tokens in the same transaction as the soft delete (#2210), so a later `restore()` brings no API session back — the account must log in again. `restore()` also locks the target row and deletes any token still attached to the trashed account inside its own `users → tokens` transaction (#2252), so even a token minted by a path that raced deactivation cannot come back. A one-off migration sweeps the tokens of accounts already trashed before this fix.
- The #1837 cap bounds the **active** set at login only. Login counts and prunes only rows with `revoked_at IS NULL`; rotated/revoked history must never consume the budget. The cap is not a session inventory and does not change logout (#1071), refresh (#2138) or the revoke-all paths (#678/#1030/#1823). Rotated/revoked rows stay until Sanctum's standard `sanctum:prune-expired` deletes them (default 24h grace, so ~48h with `expiration=1440`); pruning is not customised.
- `SANCTUM_TOKEN_EXPIRATION=0` disables guard expiry: login returns `expires_at: null` and `expires_in: null`, `POST /api/token/refresh` answers `400`, and the command skips the config-based branch with a warning (the `expires_at` branch still runs).

### Cookie-authenticated `/api/*` calls from the web UI (#1399, #1532)

The GIS dashboard and the Zabbix pages call `/api/gis/*` and `/api/zabbix/*` with the **session cookie and no `Authorization` header**. Sanctum only runs the stateful pipeline for such a request when its `Referer`/`Origin` host is in `config('sanctum.stateful')`; otherwise every call answers `401 {"message":"Unauthenticated."}`.

- The list is **merged, never env-only**: the incoming request host (`Sanctum::$currentRequestHostPlaceholder`, resolved per request by `fromFrontend()`) and the `APP_URL` host are always stateful, and `SANCTUM_STATEFUL_DOMAINS` only allowlists extra origins. A deployment served from a host/port outside the env list (sad1:8000, a LAN IP, a second port) therefore works without an env edit — `php artisan config:clear` after deploy.
- The placeholder is safe: it only matches a `Referer`/`Origin` equal to the request's own host, which a cross-site page cannot forge; a forged `Host` gets no victim cookie, and writes still need CSRF + `SameSite=lax`.
- The client side is one shared helper: `resources/js/api-fetch.js` `apiFetch()` adds `Accept: application/json` + `credentials: 'include'` and **latches** 401/403 for the whole page. The latch is terminal — retrying a cookie call cannot make Sanctum trust the host, and a 403 does not heal — so map pans and Zabbix timers stop instead of re-firing. Render `<x-api-auth-banner />` **once per page**; never a per-layer or per-chart message.
- A 401 here is a config/deployment condition, not a transient failure: sign in again or fix `config/sanctum.php` + `config:clear`. `tests/e2e/maps/auth-failure.spec.ts` pins the client half (one request per layer, one banner, zero retries).
- `POST /api/logout` on a stateful cookie request closes the web session (#2448): it records the logout activity, forgets the `user_{id}_display_name` session cache, logs out the `web` guard, calls `invalidate()` + `regenerateToken()`, and returns `204` with `Clear-Site-Data: "cache"`. The session cookie is `401` afterwards; the same user's Bearer tokens stay live.

### Caller capabilities — `GET /api/me` (#2137)

Sanctum tokens are opaque, so `GET /api/user` cannot tell a token-bearing client which modules it may open. `GET /api/me` is self-scoped (`auth:sanctum`, **no ability**) and returns `{id, name, n_code, abilities, units[]}`:

- `abilities` is **only** the token's abilities — `currentAccessToken()->abilities` for a Bearer token, and `getApiTokenAbilities()` when the caller is a session-cookie `TransientToken` (guard with `instanceof PersonalAccessToken`, never read `->abilities` unguarded). Raw roles/permissions are deliberately not exposed.
- `n_code` is **masked on both self-scoped endpoints**: `GET /api/user` and `GET /api/me` both return `User::maskedNCode()` — first 3 + last 2 visible, middle replaced with `*`, and a code of 5 characters or fewer fully masked. Neither endpoint returns the raw national code (#2216; `ApiMeTest::test_user_endpoint_masks_the_national_code_like_me` pins equality).
- `units` is every `user_units` row as `{id, name, role, is_primary}` — not just `primaryUnit()`.
- `POST /api/login` also returns `abilities` additively next to `token`; `/api/me` stays the refresh path.

### API Token Abilities (issue #690)

Every `/api/*` route group additionally requires a **token ability** — `auth:sanctum` alone is not enough (403 otherwise) — **except five intentionally exempt routes**: `POST /api/login` (public; it mints the token), and the self-scoped `GET /api/user`, `GET /api/me` (#2137), `POST /api/logout` and `POST /api/token/refresh` (#2138) that act on the caller, not on a resource — logout by #1071, refresh by #2138, following the pre-existing `/api/user` precedent.

Sanctum middleware semantics: **`ability:a,b` = ANY one of them**, **`abilities:a,b` = ALL of them** (`CheckForAnyAbility` vs `CheckAbilities`).

**Machine-readable contract (issues #2142, #2335):** every route and every `ability:` / `abilities:` / `role_or_permission:` / `permission:` on it is also published in the committed OpenAPI 3.1 document `docs/api/openapi.json` (as `x-required-abilities` / `x-required-permissions`). Each extension value is an ordered list of per-middleware group objects — `[{"any": ["map", "bw"]}, {"any": ["manage_hardware"]}]` — so groups stay AND-combined and `ability:a,b` (ANY), `abilities:a,b` (ALL), and Spatie `permission:`/`role_or_permission:` (ANY, split on `|`) are never flattened into one list. The table below stays the human-readable summary and must not drift from `routes/api.php`; see `docs/agents/api-contract.md` for regeneration and the error envelope.

**Permission → ability mapping is centralized in `app/Support/ApiAbilities.php`.** `User::getApiTokenAbilities()` delegates to `ApiAbilities::forPermissions()`, so the mapping cannot drift from the route gates. Every permission seeded by `PermissionSeeder` must be a key in `ApiAbilities::MAP` or carry a written justification in `ApiAbilities::EXEMPTIONS` (`op-cache`, `manage_users`, `manage_roles`, `manage_zabbix`, `manage_diseases` — web-only capabilities with no `/api/*` route); `ApiAbilitiesTest` fails the suite when a new permission has neither. `hr:read` is minted from **either** `manage_org_chart` or `view_hr_dashboard`: the three `/org-chart*` routes accept either permission, while `/stats`, `/vacancies`, `/personnel*` and `/analytics/*` stay on `view_hr_dashboard`, so `manage_org_chart` alone reaches the org chart and never the dashboard. The emitted array keeps a fixed canonical order (`ApiAbilities::ORDER`) because login/refresh expose it verbatim.

**Out-of-scope reads answer 404, writes answer 403 — and every `/api/*` 404 is the same generic body.** A unit-scope failure on a GET returns 404 with exactly `{"message":"Not Found"}` — identical to a missing record — so a caller cannot distinguish "exists but outside my scope" from "does not exist" (#2287). Use `UnitScopedRequest::assertVisibleUnit()` (404) for reads and `assertAccessibleUnit()` (403) for writes; `HardwareController` / `HardwareAuditController` pass `read: true` to their `assertAccessible()` helper on read endpoints. Direct 404 responses use `App\Support\ApiError::notFound()`; `abort(404)` is normalized by the exception renderers in `bootstrap/app.php`, which also return the same body in debug mode — never attach a resource-specific message or exception detail to an API 404. Attachment downloads are the one exception by surface: the API route answers 404, the web route keeps its 403 (and URL-context redirect contract).

| Route group | Read (GET) | Write (POST/PUT/DELETE) |
|---|---|---|
| `/api/login`, `/api/user`, `/api/me`, `/api/logout`, `/api/token/refresh` | **none** — `POST /api/login` is public (no `auth:sanctum`); `GET /api/user`, `GET /api/me` (#2137) + `POST /api/logout`, `POST /api/token/refresh` are `auth:sanctum` only (self-scoped; logout by #1071, refresh by #2138) | — |
| `/api/units` | `ability:units:read` + `role_or_permission:organization` | `abilities:units:write` + `role_or_permission:organization` |
| `/api/zabbix/traffic`, `/api/zabbix/multi-latest` | `ability:traffic:read` + `role_or_permission:map\|bw`; item IDs must also be registered on an active `zabbix_devices` row (#1621, 422 otherwise), and traffic `duration` must be a UI preset or an active device's `initial_duration` within 60–86400 (#2471, 422 otherwise) | — |
| `/api/hardware/*` | `ability:hardware:read` + `role_or_permission:manage_hardware` | `abilities:hardware:write` + `role_or_permission:manage_hardware` |
| `/api/tickets*` (+ comments, attachment upload) | `ability:tickets:read` + `role_or_permission:view_assigned_tickets\|view_all_tickets` | `abilities:tickets:write` + per-route `permission:create_ticket` / `permission:manage_unit_tickets`; comment update/delete accept **either** (`role_or_permission:create_ticket\|manage_unit_tickets`, #2246 — the real author + 15-minute rule stays in the controller, so `x-required-permissions` is the route gate, not a grant to edit someone else's comment) — **`tickets:read` is NOT required for writes** (#895); reads and writes are two independent groups. `POST /api/tickets` accepts `files[]` under `create_ticket` (#2140); `POST /api/tickets/{ticket}/attachments` adds one file under `manage_unit_tickets` + unit scope, max 5 per ticket. The three picker/meta GETs are **in the write group too** (#2139): `GET /tickets/target-units` + `GET /tickets/meta` (`permission:create_ticket`) and `GET /tickets/{ticket}/assignees` (`permission:manage_unit_tickets`) |
| `/api/reports/*` | `ability:reports:read` + `role_or_permission:manage_personnel` | — |
| `/api/persons/*` | `ability:persons:read` + `role_or_permission:kargozini\|manage_personnel` | `abilities:persons:write` + `role_or_permission:manage_personnel` |
| `/api/todos*` | `ability:todos:read,todos:write` (any of the two) + `role_or_permission:calendar` | `abilities:todos:write` (nested inside the outer group, ALL) + `role_or_permission:calendar` (#837) |
| `/api/hr/*` | `ability:hr:read` + `role_or_permission:manage_org_chart\|view_hr_dashboard` for `/org-chart*`; `role_or_permission:view_hr_dashboard` for `/stats`, `/vacancies`, `/personnel*` and `/analytics/*`; row-level PII in `/personnel*` requires `kargozini\|manage_personnel` | — (no write routes; the group is GET-only) |
| `/api/notifications*` | `ability:notifications:read` | `abilities:notifications:write` (POST `{id}/read` and `read-all`, in their own group since #1002) |
| `/api/gis/units`, `/api/gis/stats`, `/api/gis/clusters` | `ability:gis:read` + `role_or_permission:map\|bw` | — |
| `/api/gis/hardware` (#1743) | same `gis` group **plus** `role_or_permission:manage_hardware` (nested = AND — `gis:read` + `map\|bw` still apply) | — |
| `/api/gis/tickets` (#1743) | same `gis` group **plus** `role_or_permission:view_assigned_tickets\|view_all_tickets` (nested = AND; **no extra assignment filter** — mirrors `/api/tickets`) | — |
| `/api/gis/diseases`, `/api/gis/disease-stats`, `/api/gis/disease-map` (#1245) | same `gis` group: `ability:gis:read` + `role_or_permission:map\|bw` | — (GET-only; no `manage_diseases`). Payloads are **aggregate-only and PII-free** — counts, rates and organizational names, never a patient identifier, name or dynamic field value. Small-cell suppression (#2430): counts 1–4 (`DiseaseAggregationService::MIN_CELL = 5`, the single constant) return `cases: null` + `suppressed: true` (region `rate`/`class` also null and excluded from `QuantileBuckets::breaks`; stats `rate: null` with population kept; `meta.unmapped_cases` null + `meta.unmapped_suppressed: true`), while 0 and ≥5 stay exact. Stats totals whose scope contains any primary-suppressed unit cell are also suppressed (`cases: null`, `rate: null`, `suppressed: true`) — complementary suppression so map markers + the scope total cannot reveal a small cell by subtraction (#2433). Disease windows snap `from`/`to` to full Jalali months, so a one-day window returns the whole month's payload. |

**Adding a new `/api/gis/*` route is an explicit decision**: geographic aggregate (group gate only) or data route (its own data permission too) — the group is no longer a uniform gate (#1743). The map dashboard hides the hardware/ticket layer buttons server-side for the same reason: `apiFetch()` treats 403 as a terminal auth failure, so an unauthorized fetch would stop every other layer from loading (#1532).

- Mint a token with abilities: `$user->createToken('name', ['hardware:read'])->plainTextToken`.
- Groups that also carry `role_or_permission:*` need **both** — token ability and Spatie permission — or the request is 403.
- **Read and write ticket groups are independent (#895).** The reads sit in `ability:tickets:read` + `role_or_permission:view_assigned_tickets|view_all_tickets`; the writes sit in their **own** `abilities:tickets:write` group plus a per-route `permission:*`, and **no write route requires `tickets:read`**. They used to be nested inside the read group, and because nested middleware is AND, a token that satisfied `tickets:write` but not `tickets:read` — which is exactly what `getApiTokenAbilities()` mints for the seeded `user` role, holding `create_ticket` alone — was rejected with `Invalid ability provided.` on every write. `abilities:tickets:write` + `permission:*` per route is load-bearing and must stay on every write. `tickets:write` itself is minted from `create_ticket` **or** `manage_unit_tickets` (#1867) — minting it from `create_ticket` alone left a `manage_unit_tickets`-only token 403'd at the ability gate on every route whose permission it already held.
- **The picker/meta GETs live in the write group and must stay registered before `GET /tickets/{ticket}` (#2139).** `GET /api/tickets/target-units` and `GET /api/tickets/meta` sit in `abilities:tickets:write` + `permission:create_ticket`; `GET /api/tickets/{ticket}/assignees` sits in the same group + `permission:manage_unit_tickets`. Because Laravel matches in registration order, the write group is declared **above** the read group — otherwise `{ticket}` swallows `target-units`/`meta` and the read gate answers 403 (user) or 404 (admin). `target-units` is eligibility-only (`can_receive_tickets && is_active`, the shared `TicketTargetUnit::eligibleUnits()` predicate) and hides the caller's own unit, exactly like the web picker; `store()` aligns by dropping its `assertAccessibleUnit()` and rejecting the caller's own unit, so every listed id is creatable (compatibility test). `assignees` uses `user_units` only (#1830) within the caller's scope; `assign()` aligns by dropping its `persons.u_id` fallback.
- **Notification writes are split from reads (#1002, superseding the #837 arrangement).** `POST /api/notifications/{id}/read` and `POST /api/notifications/read-all` sit in their own group behind `abilities:notifications:write`, and `getApiTokenAbilities()` mints **both** `notifications:read` and `notifications:write`. Tokens minted before the split carry only `read` and get a 403 on the POSTs until they are re-minted — that is expected, not a bug to route around.
- Tokens are **scoped and revoked on password change** (#678) on **both** password-change paths: the self-service form (`resources/views/livewire/auth/changepassword.blade.php`) and an admin reset through `users.index`'s `updateUser()` (#1030) each `delete()` **all** of the account's Sanctum tokens (today any token-based client's; legacy `map-dashboard` tokens from before #1428 die with them), so the two paths stay in lockstep. The self-service path serialises its password write and token deletion in one transaction on the locked `users → tokens` order (no pivot) (#2251), and the admin reset locks the user row first inside its transaction too. The admin path is guarded on an actually-changed password: a profile/role edit that leaves the password untouched does not revoke by itself. Separately (#1823), an edit that **changes the holder's effective API ability set** — a role/permission change through `users.index`, a role permission change through `roles.index`, a role deletion, or a permission deletion or rename through `permissions.index` (a permission's **name** feeds `getApiTokenAbilities()`, so a name change revokes; a label-only edit revokes nothing) — deletes that holder's tokens (on any change, grant or revoke, so token abilities always equal the holder's current abilities); a privilege-neutral edit (no-op, role rename-only, unit-only) revokes nothing. API tests use **real Bearer tokens** with explicit abilities, not bare `Sanctum::actingAs()` — pattern in `tests/Feature/ApiAbilityTest.php`. Re-binding an account to a different person (a real change of `users.n_code` through `users.index::updateUser()`) is an identity change too (#2263): it deletes all of the account's tokens and, in the same transaction, bumps its `session_epoch` and clears `remember_token`, so the previous holder's Bearer token, web session and remember-me cookie all stop working and the new holder must authenticate as the new person.


### Numeric FK validation (#2192, #2218)

**هر `exists` روی ستون عددی API باید با `StrictInteger` (نه `integer` خام) قبل از خودش ولیدیت شود؛ `bail` بخشی از قانون نیست.** Two separate holes, one rule:

- **#2192:** the raw request value reaches `DatabasePresenceVerifier` without a cast, so `"abc"` on a bigint column makes PostgreSQL raise `22P02` and the API answers 500; a pre-`exists` integer check rejects `"abc"`, `"12.5"`, `"1e3"` and 19+ digit strings with a 422 before the query runs. `bail` alone does not, because the guard is the already-recorded message for that attribute, not `shouldStopValidating`. `bail` is only for a single 422 message (the #2173 shape). `bootstrap/app.php` deliberately renders only `NotFound`/`ModelNotFound` as 404; there is no central `QueryException` handler.
- **#2218:** Laravel's `integer` rule is `filter_var($value, FILTER_VALIDATE_INT) !== false`, and `filter_var()` casts to string first — so `filter_var(true, …) === 1` and a JSON `true` passed as FK `1`. `exists` then matched row 1 and the controllers' loose `in_array($validatedId, $accessibleIds)` matched `true` against any non-zero id, a write-side unit-scope bypass (`persons`, `todos`, `units.parent_id`). `App\Rules\StrictInteger` accepts only a real `int` or an integer string and emits the standard `validation.integer` message; it replaces `integer`, before `exists`, never alongside it. The five write-side scope checks also cast to `int` and use `in_array(..., true)` as defence in depth.

Sites: `PersonRules::commonRules()` (all five lookup FKs, shared with the web form), `Api\TodoController::store`, `Api\UnitController::store/update`, `Api\TicketCommentController::store`, `Api\HardwareController::bulkMark/bulkDelete` (`ids.*`). Any new numeric FK on an API write path must use the same rule. Legitimate ints and numeric integer strings still validate identically.

**Hardware routes require full auth:** `auth` + `role_or_permission:manage_hardware`. A guest-bypassing middleware alias used to sit here and was removed in #1287 — do not reintroduce a middleware that skips `auth()->check()` for guests; its test was pinning 200-for-guests.

> **Gotcha:** `test_hardware_page_loads_without_auth` asserts **302 → /login** for guests — a security decision. Do NOT "fix" it back to 200 — that reopens the data leak.

**Unit Context Middleware:** `ValidateUnitContext` ensures `session('current_unit_id')` is set before entering unit-scoped sections.

### Patient registry write path (#1300)

`App\Services\PatientService` is the patient registry's **only write path** — web/Livewire only; **no API route or token ability is added for patients (ADR 0002: no patient write API)**. Input is Jalali (`birth_date_jalali`); `create()` normalizes (digits + trim) *then* re-applies its `validationRules()` on the normalized copy, inserts only the five validated keys, and wraps insert + `ActivityLogService::created` audit in one transaction — a failed audit rolls the patient back. Writes are scope-free (`patients` has no unit column); registry reads are unit-scoped via `Patient::registryVisibleTo()` (ADR 0003), and an out-of-scope national code gets the generic PII-free duplicate message with no open button. A PostgreSQL `23505` becomes a `ValidationException` under the `duplicate` key with a PII-free message; callers keep the friendly path (`duplicateMessage` + `duplicatePatientId` via the scoped lookup) in `disease/patients` and map errors onto `newPatient.<key>` in the case form.

### Security Headers

`App\Http\Middleware\SecurityHeaders` is appended to the **`web` middleware group** in
`bootstrap/app.php` (after the default stack; only `RequestId` sits inside it). Coverage is
therefore a property of that group and of the middleware's position in it — five distinct layers:

| What the client requested | Layer | Headers present |
|---|---|---|
| A web response that enters the group — `GET /login` 200, and controller errors such as `abort(404)` or a thrown 500 (rendered inside the pipeline, so the rendered response unwinds back out through the middleware) | app — `SecurityHeaders` | **all six**: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, `Content-Security-Policy` (enforcing) or `Content-Security-Policy-Report-Only` (default), `Reporting-Endpoints: csp-endpoint="/csp-report"`, `Strict-Transport-Security: max-age=31536000; includeSubDomains` |
| An **authenticated** `web` response — page HTML, `/livewire/{hash}/update` JSON, exports, attachment downloads, `/scope/fingerprint` | app — `NoStoreAuthenticatedResponses` (appended to `web` after `SecurityHeaders`); `$exceptions->respond()` repeats it for an authenticated early 403/404/419/429/500 (#2074) | all six **plus** `Cache-Control: private, no-store, max-age=0` (`App\Support\CacheHeaders::NO_STORE`, `set()` not `append()`). Guest non-Livewire responses keep Symfony's `no-cache, private`; Livewire component pages already carry Livewire's own `no-cache, must-revalidate, no-store, max-age=0, private` from `SupportDisablingBackButtonCache`. `/api/*` is #2046's surface and is not touched here |
| A response rendered **before** `SecurityHeaders` runs — the auth `302 → /login`, an `AuthenticateSession` invalidation, a CSRF `419`, a `429`, a router-level `404`/`405`, and a `500` raised in an earlier pipe or during bootstrap | app — `SecurityHeaders` never ran, so `$exceptions->respond()` in `bootstrap/app.php` applies the same six headers with a **fresh** nonce (#2006) | **all six**. The nonce matches no tag: Laravel's default error page inlines two `<style>` blocks without one, so under `CSP_ENFORCING=true` the error page renders unstyled (report-only, the default, is unaffected) |
| `GET /up` 200 | outside the `web` group **and** outside the exception path | **none of the six** |
| `/api/*` | app — `api` group; `SecurityHeaders` is **not** registered, but `NoStoreApiResponses` is appended (#2046) | `X-Request-Id` (#1068) **plus** `Cache-Control: private, no-store, max-age=0` on every response, including error responses rendered by `$exceptions->respond()` (see [API cache control](#api-cache-control-2046)). The attachment download additionally sets `X-Content-Type-Options: nosniff` and `X-Frame-Options: DENY` (`TicketAttachmentController::DOWNLOAD_HEADERS`) — the inline jpg/jpeg/png/pdf attachment is the only browser-rendered document on the API, so XFO is the one header that does real work there |
| Static assets — `/build/assets`, and the regex locations `/js`, `/css`, `/icons`, `/fonts` | **nginx** | `X-Content-Type-Options: nosniff` via `add_header` in `install-guid.md` (§ static assets, ~lines 262–291); repeated per location because `add_header` does not inherit, and pinned by `InstallGuideNginxConfigTest`. **No `X-Frame-Options`** (#1571): assets are never framing targets, and nginx `add_header` appends rather than replaces, so a value here would ship beside the middleware's `DENY` as a duplicate — the single `X-Frame-Options` a browser sees on web responses comes from the app |

The app-layer CSP is single-sourced in `App\Support\CspPolicy::for($nonce)` with a per-request
nonce: `'unsafe-inline'` is gone from `script-src`/`style-src`; `'unsafe-eval'` (phase 2 PR 2,
#1352 — Livewire serves its CSP-safe build via `config('livewire.csp_safe')`) and
`style-src-attr 'unsafe-inline'` (phase 2 PR 1, #1352, after the `style=` migration) are gone;
`connect-src` carries the OSRM/Nominatim origins from `config/map.php`; the mode switches via
`config('csp.enforcing')` / `CSP_ENFORCING` (#1281, phase 1).

#### Web cache control (#2074)

The header above closes the on-disk / shared-proxy copy only. Chrome's bfcache restores a
`no-store` document from memory (it evicts on a cookie change, and revoking a unit does not change
one), and Livewire v4 keeps up to ten `wire:navigate` DOM snapshots in JS. `layouts/app.blade.php`
therefore embeds `<meta name="scope-fingerprint">`, and `resources/js/scope-guard.js` probes
`GET /scope/fingerprint` on `pageshow` (`persisted`) and `popstate` / the following
`livewire:navigated`; a differing fingerprint or a JSON `401` reloads the page. The fingerprint is
`ScopeFingerprint::for($user)` — a hash of the user id, the session unit and the
`unit_hierarchy` cache version, which every `AccessService::clearCache()` / `clearAllCaches()`
bumps on a user-unit sync or unit-tree edit. `POST /logout` also sends
`Clear-Site-Data: "cache"`; that drops HTTP caches but **not** Livewire's in-memory snapshots,
which is why the guard exists. Note that Livewire's own `SupportDisablingBackButtonCache`
middleware already stamps `no-store` on a rendered component page — this app middleware is what
covers the non-Livewire web responses (exports, file downloads, plain routes) and the exception
path.

> **Do not add `X-XSS-Protection`** — replaced by CSP. The old header is removed.

> **The old "all responses" claim was wrong twice over:** the `web` group did not cover
> responses generated before `SecurityHeaders` runs, and `/api/*` never runs it at all. #2006
> closed the exception half — the exception renderer now applies the same six headers to the
> auth 302, a CSRF 419, a 429, a router-level 404/405, and a 500 raised before the `web` group
> or at bootstrap. What remains uncovered: `GET /up`, `/api/*`, static assets (nginx), and any
> non-exception response produced outside the `web` group.

#### API cache control (#2046)

`App\Http\Middleware\NoStoreApiResponses` is appended to the **`api`** group in
`bootstrap/app.php` and overwrites `Cache-Control` with
`private, no-store, max-age=0` (`App\Support\CacheHeaders::NO_STORE`, `set()` not
`append()`). Every `/api/*` payload is treated as PII-bearing, so a 200 list, the
login 200/401 and a validation 422 carry the same directive.

Responses the exception handler renders never reach the api middleware's after-code
(the `auth:sanctum` 401, an `Authorize` 403, a router-level 404/405, a throttle 429,
a `ValidationException` 422, and a 500). `$exceptions->respond()` in
`bootstrap/app.php` applies the same header to every `/api/*` response, so the policy
is uniform across success and error responses. `tests/Feature/ApiCacheControlTest.php`
pins each of those branches (including 401/403/404/405/422/429).

It deliberately does **not** add the six web security headers; `X-Request-Id` is the
API correlation header. Two narrow caveats: a CORS preflight (`OPTIONS`) answered
early by the global `HandleCors` middleware never enters the api group, and the
attachment download adds its own `X-Content-Type-Options`/`X-Frame-Options`; its
`Cache-Control` is the same no-store value. `GET /api/notifications/unread-count` sets `private, must-revalidate` in the
controller, but the api middleware runs after the controller and overwrites it with
`private, no-store, max-age=0`; the `ETag`/`Vary: Authorization`/304 behavior is
unaffected.

### CSP violation reporting (issue #742)

`POST /csp-report` (name `csp.report`) — **public, no auth**, `throttle:60,1`, handled by `App\Http\Controllers\CspReportController` (extracted from the old `routes/web.php` closure in #1767).

- The CSP header carries `report-to csp-endpoint` and the **deprecated `report-uri` directive is gone** — modern Chrome never acted on it, so it was a lie.
- Route is **CSRF-exempt** via `$middleware->validateCsrfTokens(except: ['csp-report'])` in `bootstrap/app.php` — a browser report carries no token.
- The Reporting API POSTs `application/reports+json`: a **JSON array** of `{"type":"csp-violation","url":…,"body":{…}}` envelopes (plus `age`/`user_agent`). The legacy `application/csp-report` `{"csp-report":{…}}` shape is also accepted for compatibility; no `report-uri` is emitted today. Shape decides — Content-Type is not a gate — and a single Reporting API object (no array) is rejected.
- `CspReportController` validates shape (allowlisted fields per shape, `type === 'csp-violation'`), caps size (16 KiB body, 20 reports/fields, 4 KiB per string), sanitises control characters (Laravel's `LineFormatter` unescapes `\n` back to real newlines — #1767), logs one `Log::warning('csp-report', …)`, and always returns **204** (junk is dropped without a log).
- **The same-app destination is temporary.** The decision on #742: the final target must be a **separate-domain** endpoint once that infrastructure exists — follow-up issue material.

> Gotcha: the endpoint is unauthenticated by design, so a well-formed forged report is still possible at the throttle rate. The fix bounds shape, size, field count and log injection; it does not authenticate the reporter.

### Web download throttling (issue #1712)

- Web downloads (`/hardware/export`, `/units/export`, `/kargozini/persons/export`, `/tools/backup/full|table/{table}`) — `throttle:web-downloads`, 10/min per user (#1712). One shared budget across all five; keyed by user id (IP for a user-less request).
- **Signed GET downloads (#2076, #2049):** the three export routes and both backup downloads carry `signed:relative`; their pages mint a fresh link with `App\Support\SignedDownload::url()` (relative, 60-minute TTL). Unsigned, tampered or expired links are rejected (403) after the auth/role gates. The throttle runs *before* the signature, so an unsigned request still spends the caller's own budget — accepted, never another user's (#855 keeps the relative form so a host/proxy mismatch cannot 403 a legitimate admin).

### API rate limiting

Two independent limiters are registered in `AppServiceProvider::boot()` and attached
in `routes/api.php`:

| Bucket | Middleware | Limit | Key |
|---|---|---|---|
| Authenticated API | `throttle:api-user` on the `auth:sanctum` group | **60 requests/minute** | authenticated user id; IP only if no user is resolved (defensive fallback) |
| Login | `throttle:api-login` on `POST /api/login` only | **5 requests/minute** per IP **and** 5/minute per submitted `n_code` | two independent counters: `ip:<ip>` and `account:<normalized n_code>` |

- The 60/min budget covers every authenticated `/api/*` route, including the
  self-scoped `/user`, `/me`, `/logout`, `/token/refresh`, and the notification
  reads; a 304 from `unread-count` still spends one request (the throttle runs
  before the controller).
- The login budget is **not** the 60/min API limit: the per-account counter is keyed
  on the submitted `n_code` (truncated to 10 characters, lowercased and
  transliterated), so rotating source IPs does not reset it; a missing or
  non-scalar `n_code` falls back to the IP limit. The limiter runs **before**
  validation, so a throttled malformed request is 429 rather than 422 (#1666).
- Exceeding either bucket returns **429** with Laravel's `X-RateLimit-Limit`,
  `X-RateLimit-Remaining`, `X-RateLimit-Reset` and `Retry-After` headers; the JSON
  body is the standard `{"message": "Too Many Attempts."}` envelope, and the
  exception path stamps the API no-store cache header.

### CORS (deployment gate, D-01)

`config/cors.php` allows cross-origin **browser** requests on `api/*` and
`sanctum/csrf-cookie`; it does not affect native/CLI clients, which are not subject
to CORS.

- **Allowed origin:** exactly the single `APP_URL` value (`allowed_origins`), with
  the config default `http://localhost:8000` when unset. A cross-origin browser
  client must be served from that origin, or its origin must be added to the
  deployment's CORS config before it can call the API.
- **Production (`APP_ENV=production`):** `allowed_origins_patterns` is `[]` — there
  are **no** localhost/127.0.0.1 exceptions. Only `APP_URL` is allowed.
- **Non-production:** the same `APP_URL` origin plus `http://localhost[:port]` and
  `http://127.0.0.1[:port]` (`https` also matches) via `allowed_origins_patterns`.
  These patterns are development conveniences and never ship in production.
- `supports_credentials` is `true` (credentialed requests are allowed) and `max_age`
  is `86400` (one preflight cache day).
- **`APP_URL`'s role is broader than CORS:** it is the canonical public URL and the
  fallback host allowlist; Sanctum also always trusts the incoming request host plus
  the `APP_URL` host for same-origin cookie calls. A deployment can therefore accept
  same-origin cookie calls from a host different from `APP_URL` while a
  *cross-origin* browser client still needs its own origin allowed.
- **Native bearer-token clients are unaffected:** CORS is enforced by browsers. A
  mobile/native client sending `Authorization: Bearer …` is not blocked by CORS; it
  still needs the token abilities and Spatie permissions described above.

## Notification API (mobile/bearer clients)

REST API endpoints for token-bearing mobile clients (`/api/notifications/*`):

| Endpoint | Method | Purpose |
|---|---|---|
| `/api/notifications` | GET | Paginated notification list (default 20/page, `?per_page=` 1-100); optional `?since=<ISO8601>` for incremental polls (ascending, `meta.next_since`/`meta.has_more`, 7-day resync) |
| `/api/notifications/unread-count` | GET | Count of unread notifications; `ETag`/`If-None-Match` → 304 |
| `/api/notifications/{id}/read` | POST | Mark single notification as read |
| `/api/notifications/read-all` | POST | Mark all notifications as read |

Controller: `App\Http\Controllers\Api\NotificationController`. Requires Sanctum auth. The
`since`/ETag contract (including the fact that **a 304 still spends the 60/min budget**) is in
`references/api-endpoints.md` → "Notifications".

> **Sanctum token expiration** is 24 hours (1440 min), configurable via the `SANCTUM_TOKEN_EXPIRATION` env var. Expiry is applied by the guard off `created_at`, ANDed with the metadata `expires_at`; login and refresh responses expose `expires_at`/`expires_in`, `POST /api/token/refresh` rotates inside the last 60 minutes, and expired rows are pruned daily — see [Token lifecycle & pruning](#token-lifecycle--pruning-1820).
