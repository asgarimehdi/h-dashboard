# Zabbix Integration

| Canonical repo: https://github.com/asgarimehdi/h-dashboard (base branch `beta`).
| Every clone of it is a fork — never hardcode a fork URL or branch, read
| `git remote -v` / `git branch --show-current` first.
| Split out of `AGENTS.md` on 2026-10-16; that file keeps the one-line rules and
| the map of where each topic lives.

### Zabbix transport is a typed value, not an exception (issue #741)

`App\Services\Zabbix\ZabbixClient` (interface) + `ZabbixResult` (final value object) + `ServiceZabbixClient` (the only implementation, bound in `AppServiceProvider`).

- `ZabbixResult::success($data)` / `::fail($failure, $message)`; read with `isOk()`, `failed()`, `data()`, `failure()`, `message()`.
- Failure kinds: `timeout`, `connection`, `invalid_response`, `error`.
- `TrafficController` and `MultiLatestValueController` now **branch on the result** and keep the **503** contract (status 503 with `{"message": "Service temporarily unavailable"}` — the body uses the shared `message` envelope, T2/#2211). Transport failures become a `ZabbixResult` inside `ServiceZabbixClient`, so no `catch (\Throwable)` is needed there; the controllers still wrap their actions in `try/catch (\Throwable)` as a backstop and map that to 503 as well — do not remove either layer or the 503 mapping.
- The point is testability: `tests/Unit/ZabbixAdapterTest.php` proves each classification (timeout, connection refused, HTTP error status, invalid JSON, unexpected) with a **stub client and no Zabbix server**.

> **Do not call `ZabbixService` directly from a controller, queued job or console command.** Depend on `ZabbixClient`; that is the boundary that keeps failures as values.

> **Guard every `result` read.** Any `ZabbixService` method reading `$response['result']` must guard it with `isset()` **and** `is_array()` — never `empty()`, so a valid empty `[]` still returns all-nulls; a malformed 200 envelope (neither `result` nor `error`) then throws a controlled `unexpected response` exception, which `ServiceZabbixClient::from()` classifies as `invalid_response` (#1845).

### Zabbix sync observability (issue #740)

`zabbix_sync_logs` — one row per `SyncZabbixJob` run (`2026_09_30_000002_create_zabbix_sync_logs_table.php`), model `App\Models\ZabbixSyncLog`.

- Columns: `success`, `error`, `ran_at` (indexed).
- A failed traffic result is recorded by `handle()`'s branch (one row, no retry — the next 5-minute scheduler tick is the retry). `failed()` now covers **queue-level failures only** (worker timeout / a non-transport exception exhausting `tries`) and also calls `report($exception)`, so a dead log channel still records it. Concurrent workers can append two rows for the same outage, which is harmless because nothing derives a value from the rows.
- **The unconfigured-skip is now a recorded failure**, not a silent warning: missing `services.zabbix.out_item_id`/`in_item_id` writes a failure row (previously a misconfigured deployment stayed silently broken for weeks).
- Dashboard banner: `getZabbixSyncStatusProperty()` on `/dashboard` reads the **latest row only** and renders `ok` / `stale` (old) / `failing` (last run failed), showing «نمایش از کش قدیمی» when the traffic cache outlived the last good sync.
- The manual `zabbix:sync` command writes through the same `SyncZabbixJob::CACHE_KEY`/`CACHE_TTL_MINUTES` and the same `ZabbixSyncLog::recordSuccess()`/`recordFailure()` methods, so a manual run updates both the traffic cache and the dashboard banner (#1935).

### Zabbix connection test is real (issue #713)

`ZabbixService::testApiConnection()` calls `apiinfo.version` and throws unless the response carries a string `result`. `testConnection()` verifies API reachability **before** item checks and surfaces the reported Zabbix version. `tests/Unit/ZabbixServiceTest.php` + `tests/Feature/ZabbixDeviceTest.php` cover it.

> The `/it` widgets' friendly «دسترسی به سرور مقدور نمی باشد» message (#703) is **client-side and only for a connection failure** — a 422 from bad or unregistered item ids must keep surfacing as an error, or real bugs get hidden. The two endpoints only accept item IDs registered on an **active** `zabbix_devices` row (#1621), checked in validation before any cache or upstream access.

### Batched Zabbix polling (issue #722 sibling, `f002cfc`)

One **batched** poll per `/it/wireless` page (a shared poll, in chunks of at most 100 items — `MultiLatestValueController`: `'item_ids' => 'required|array|max:100'`). `/it/networks` is different: one `network-traffic-chart` component per network, each fetching `/api/zabbix/traffic` on its own 60-second poll.

## Gotchas (transplanted from the former `## Gotchas Quick Reference`)

| Gotcha | Details |
|---|---|
| `ZabbixService` errors | `TrafficController` and `MultiLatestValueController` map a **failed `ZabbixResult`** to 503, never 500. Since #741 transport failures arrive as values from `ServiceZabbixClient`; the controllers' own `try/catch (\Throwable)` backstop also maps to 503 — keep both layers |
| Consumers must depend on `ZabbixClient` | `App\Services\Zabbix\ZabbixClient` is the transport boundary (#741). Calling `ZabbixService` directly from a controller, queued job or console command throws away the failure-as-value design and re-couples you to a live server |
