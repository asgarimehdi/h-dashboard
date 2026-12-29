# OpenAPI contract (issue #2142)

| Canonical repo: https://github.com/asgarimehdi/h-dashboard (base branch `beta`).
| Every clone of it is a fork — never hardcode a fork URL or branch, read
| `git remote -v` / `git branch --show-current` first.

The machine-readable contract for every `/api/*` route lives at
**`docs/api/openapi.json`** (OpenAPI 3.1). It is generated from the routes,
FormRequests, controllers and Resources by [Scramble](https://scramble.dedoc.co)
`0.13.x` — pinned exactly in `composer.json` — and **committed**: the file is the
source of truth for API clients, not a build artifact.

`references/api-endpoints.md` stays the human-readable reference. If the two
disagree, the spec is right and the prose is stale.

## Regenerate

```bash
composer openapi
# same as: php artisan scramble:export --path=docs/api/openapi.json
git diff -- docs/api/openapi.json
```

The `test` job in `.github/workflows/test.yml` runs the same export and fails on
any diff, so a route/response change without a re-export cannot merge. This is
the drift guard, not a formatting check — always commit the regenerated file in
the same PR that changes an endpoint.

## What is generated vs. hand-maintained

- **Generated:** paths, HTTP methods, parameters, request bodies, response
  schemas from Resources/models/`@response` docblocks, operationIds from route
  names (`api.*`).
- **`App\OpenApi\Transformers\ApiContractTransformer`:** the error contract and
  document-level metadata Scramble cannot infer:
  - `ErrorResponse` (`message`, optional `errors`), `ValidationError`
    (`message` + required `errors`) and `DomainError` (`message` only, no
    `errors`) schemas;
  - `Unauthorized` (401), `Forbidden` (403), `NotFound` (404) and the two 422
    variants: `ValidationError` for field validation, `DomainError` for a
    state-conflict refusal, and `UnprocessableContent` (`anyOf` both) on
    operations that can answer either (mixed body/query validation + domain
    state conflict). Domain-capable operations are wired explicitly in
    `DOMAIN_422_OPERATIONS`, not guessed from input presence;
  - projected response schemas matching the controllers' allowlists instead of
    raw Eloquent models: `DiseaseSummary` (`GET /gis/diseases` selects
    `id,name_fa,slug`), `PersonProfile` (`PersonController::PERSON_COLUMNS`,
    no `*_folded`, `u_id` nullable, optional relations), `PersonSummary`
    (`HrStatsController` summary columns + optional PII `phone/birth_date/hire_date`
    and relations) and `UnitSummary` (`UnitController::UNIT_COLUMNS`, no
    `geom`/`name_folded`, optional relations, store-safe optional DB defaults);
  - `POST /hardware/bulk-mark` / `bulk-delete` request bodies (`ids: integer[]`
    1..500; `mark: boolean` required on bulk-mark), the two ticket creates
    promoted to 201 (`POST /tickets`, `POST /tickets/{ticket}/attachments`), and
    `POST /login` `expires_at` as a nullable `date-time` string;
  - `ServiceUnavailable` (503) — the same `message` envelope — wired onto the
    two Zabbix availability endpoints (`/zabbix/traffic`,
    `/zabbix/multi-latest`) that map an upstream failure to 503;
  - the two binary download responses (`/tickets/{ticket}/attachments/{attachment}`,
    `/hardware/{hardware}/audits/export`);
  - the `Auth` tag on the five closure-backed authentication operations
    (`/login`, `/user`, `/me`, `/logout`, `/token/refresh`), which otherwise
    have no controller class to derive a tag from;
  - a `PATCH` operation mirroring the `PUT` one for the two
    `Route::match(['put', 'patch'], …)` routes (hardware update, ticket-comment
    update) — Scramble emits only PUT;
  - the pagination/window query parameters validated outside the action's
    inferred validation block (`per_page` on hardware, hardware audits and HR
    personnel; `months` on the two HR trends; `days` on the two report
    aggregates), plus `page` on every paginated list and each `per_page`'s
    1–100 (audits 1–50) bounds;
  - query parameter types, defaults, enums and bounds the controller/rules
    apply but Scramble infers loosely (`sort_by`/`sort_dir`, audit filters,
    todo month/year/date, `initial_limit`, GIS zoom, Zabbix `duration` —
    bounds/default pinned with a prose allowlist rather than a DB-dependent
    enum, #2471 — notifications `cursor`, GIS `bbox` format description), request date
    fields' `format: date`, and route path-parameter constraints (numeric
    pattern, 10-char `n_code`, UUID notification ids);
  - response header families: `Cache-Control` on every response, `X-Request-Id`
    on success responses, rate-limit headers on inline 429s, `ETag`/`Vary` +
    `If-None-Match` on `/notifications/unread-count`, and the download/export
    `Content-Disposition`/security headers;
  - response schema corrections Scramble cannot infer (nullable hardware and
    `person.unit`, nullable `TicketCommentResource.system_event`, required int
    `user_id`, audit `diff_summary` list/show split, boolean-or-string
    `restored_value`, `blockers` integer map, GIS `unit.id` integer);
  - a relative `/api` server so the committed file is host-independent.
- **`App\OpenApi\Transformers\ApiAccessMetadataTransformer`:** copies the route's
  `ability:` / `abilities:` / `role_or_permission:` / `permission:` middleware
  into `x-required-abilities` / `x-required-permissions` and a short access line
  in the operation description. Each value is an ordered list of per-middleware
  group objects (`{"any": [...]}` or `{"all": [...]}`) — groups are
  AND-combined, never flattened. Sanctum `ability:a,b` is ANY, `abilities:a,b`
  is ALL, and Spatie `permission:` / `role_or_permission:` are ANY (`|` splits
  alternatives).

## Phase-1 error contract is documentation-only

The documented 401/403/404/422 bodies are what the controllers **already**
return; no exception renderer was changed (owner decision on #2142). API
clients depend on the current codes and on `errors.<field>` for 422, so a
behavioural unification of the envelope is a separate, breaking change. The
one later tightening of the 404 body itself: every `/api/*` 404 now returns
the identical `{"message":"Not Found"}` (missing record and out-of-scope read
alike, debug included) — see `api-auth.md` and #2287.

The two 503 responses (the Zabbix availability endpoints) have since been
normalized to the same envelope: they now return `{"message": "Service
temporarily unavailable"}` instead of `{"error": …}` (T2, #2211). Status and
text are unchanged; clients that read the old `error` key must switch to
`message`.

`ErrorResponse` is the one envelope to model:

```json
{ "message": "…", "errors": { "unit_id": ["…"] } }
```

`errors` is present only on 422. Clients must branch on the status code and
`errors` keys, never on the `message` text. On a 422, check for `errors`
before reading it: a domain state conflict (closed ticket, stale audit,
missing relation, …) returns `{message}` only (`DomainError`), while field
validation returns `message` plus `errors` (`ValidationError`).

## Pagination and response envelopes (T4, #2211)

Additive pagination convention, owner-approved in #2211 (F03):

- Paginated list endpoints return `data` + `links` + `meta`. `links` is the
  Laravel Resource shape — `first`, `last`, `prev`, `next` — and its URLs keep
  the caller's filters/window (`withQueryString()`), so following one cannot
  silently reset the page size.
- `GET /api/units` (default 15) and `GET /api/persons` (default 20) previously
  returned `{data, meta}` only. They now add `links`; both existing keys are
  unchanged and the 100-row cap is unchanged. They accept the same
  `?per_page=` contract as tickets/notifications (see next bullet).
- `GET /api/units`, `/api/persons`, `/api/tickets` and `/api/notifications` all
  accept `?per_page=` (default 15/20/20/20 respectively, maximum 100). The
  value must be a strict positive integer: booleans, floats, decimal/exponent
  strings, `0`, negatives, arrays and malformed strings are a 422 on
  `per_page`, not a silent clamp or fallback. Ticket/Notification responses
  remain `Resource::collection($paginator)` envelopes; Unit/Person keep their
  `{data, links, meta}` shape.
- #2293 completed the strict `per_page` contract across the remaining list
  endpoints (`/api/hardware` max 100, `/api/hardware/{hardware}/audits` max 50,
  `/api/todos` max 100, `/api/hr/personnel` max 100, and
  `/api/tickets/{ticket}/comments` max 100). Ticket comments, hardware audits
  and HR personnel now also return the `{data, links, meta}` envelope with
  `withQueryString()` so links preserve filters and the page window.
- Notifications' `since` cursor mode is not a page sequence: it keeps
  `{data, meta: {next_since, next_cursor, has_more}}` (no `links`), and
  `per_page` sets the cursor window size. `meta.next_cursor` (the notification
  `seq`) is the progress guarantee: re-send it as `?cursor=` to advance, even
  when more than `per_page` rows share one second. `cursor` wins over `since`,
  which then only feeds the retention guard; cursor mode waits 2 seconds
  before exposing a row, so an in-flight insert is never skipped.
- Expired-cursor resync (`meta.resync = true`) is the one page sequence that
  **drops** query parameters from its links: the offending `since`/`cursor` are
  removed (`appends($request->except(['since', 'cursor']))`) while everything
  else, notably `per_page`, is preserved. Re-sending the expired cursor would
  re-enter the resync branch and replay page 1 forever.

Intentional exceptions — do **not** wrap these in `data`:

- Report aggregates (`GET /api/reports/*`) stay bare objects.
- GIS GeoJSON endpoints (`GET /api/gis/*`, disease map) stay bare
  `FeatureCollection`s.
- `GET /api/notifications/unread-count` stays a bare `{count}` and keeps its
  304/ETag behavior.

## Schema quality

Most routes are typed through their Resource or model. Endpoints that build
arrays by hand carry a `@response array{…}` docblock on the controller method;
add or update one when a response shape changes. `scramble:export
--fail-on-unknown` reports the remaining unknown types — it is **not** a CI gate
yet (owner decision: gradual rollout).

## Dart client smoke test (manual)

The acceptance criterion is that a Dart client can generate models from the
contract. That is proved by running a generator against the committed file —
it is **not** a CI step: OpenAPI Generator's Dart generators only have beta
support for 3.1, and CI must not download a generator on every run.

```bash
# one-off, on a machine with the generator available
openapi-generator-cli generate -i docs/api/openapi.json -g dart -o build/dart_api
```

CI proves the two preconditions instead: the file is valid JSON and every
`/api/*` route and all 13 groups are covered (`OpenApiSpecTest`). If the Dart
smoke test fails on 3.1, the agreed fallback is Scribe with 3.0.3 output
(owner decision on #2142) — do not silently downgrade Scramble.

## No examples

The spec contains no `example`/`examples` values — hospital data is PII. A test
(`OpenApiSpecTest`) fails if one is added.

## Docs UI is local-only

Scramble's bundled UI loads Stoplight Elements from `unpkg.com`, which violates
the offline rule (`docs/agents/offline.md`). `OpenApiServiceProvider` therefore
exposes only the JSON document route (`/docs/api.json`, local env or the
`viewApiDocs` Gate) and **not** the HTML UI. To browse the contract, open
`docs/api/openapi.json` in any OpenAPI viewer on your machine.

## Tests

`tests/Feature/OpenApiSpecTest.php` pins:

- OpenAPI 3.1.2, relative server, no example values;
- every `/api/*` route (all methods) has an operation — the 13 route groups are
  checked explicitly;
- `ErrorResponse` / `ValidationError` / `DomainError` /
  `UnprocessableContent` / `ServiceUnavailable` components and 401/403/404/422
  wiring on every applicable operation, plus 503 on exactly the two Zabbix
  availability endpoints; explicit domain-422 operation enumeration; projected
  schemas checked against the controller allowlists; 201-and-no-200 on all
  seven creates; bulk request bodies and login `expires_at` shape;
- bearer security scheme, unique route-derived operationIds, and the grouped
  `x-required-*` access metadata for representative routes;
- `page`, `per_page` bounds, and query/path parameter types/defaults/enums;
- response header families, nullable schema fields, date formats, and binary
  download responses.
