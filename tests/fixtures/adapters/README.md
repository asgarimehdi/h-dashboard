# Laravel Fixture Adapter Overlay

`laravel-current-core-v1.json` contains only synthetic data required by the current Laravel persistence model. It is intentionally separate from the language-independent fixture in the `h-dashboard/contracts` repository.

## Contents

- One Person profile for every Account alias in the shared fixture.
- A unique 10-digit synthetic `n_code` per profile.
- Explicit first and last names.
- Explicit aliases for the required `tahsils`, `estekhdams`, `radifs`, and `semats` lookup rows.
- An explicit `person_unit` Unit alias. This is required because the current `persons.u_id` column is NOT NULL, including for Accounts with no `user_units` membership.

The lookup rows contain names, not database IDs. The Builder creates every explicit lookup row owned by its own Run, records each resulting ID and alias in that Run manifest, and never resolves or reuses existing lookup or Unit rows by name. Person and User collisions on synthetic `n_code` values fail the run instead of reusing existing rows.

The 10-digit codes in the sample are synthetic examples, not a reserved production range. Before insertion, the Builder checks `persons` and `users` for collisions in the dedicated test database and fails safely rather than reusing an existing Person or User.

## Validation

The `LaravelOverlayValidator` validates the JSON shape, exact Account coverage, unique 10-digit codes, required names, lookup references, and Person Unit references without opening a database connection.

## Prepare command

The command requires all three input files explicitly:

```bash
php artisan contract-fixtures:prepare \
  --fixture=/path/to/core-mvp-v1.json \
  --laravel-overlay=tests/fixtures/adapters/laravel-current-core-v1.json \
  --capability-profile=tests/fixtures/adapters/laravel-identity-organization-v1.json \
  --confirm-test-environment
```

The command runs the environment/database guard first, then refuses to create a Run or open a database write path if the shared fixture has validation errors, requests adapter capabilities that are still unsupported, the Laravel overlay is invalid, or the capability profile projection is invalid.

Validation, environment guard, database resolver, and capability profile projection all complete before the Builder is invoked. The guard accepts only `APP_ENV=testing`, an explicit `--confirm-test-environment`, PostgreSQL, and the configured test database or its PHPUnit parallel worker database name. It is fail-closed.

Before creating a Run or opening a transaction, the connection preflight compares the actual Laravel default connection (configured identity and live PostgreSQL `current_database()`/`current_user`) with the database resolved by `TestDatabaseResolver`. It then opens a second, independent connection to the resolved target and compares what each server reports about itself (`inet_server_addr()`, `inet_server_port()`, `current_database()`, `current_user`, the cluster system identifier and postmaster start time). A matching database name and role are therefore never accepted as proof of a matching server: an already-established PDO that points at another PostgreSQL server fails closed. Comparing the two servers' own reports — instead of the configured hostname against the server address — keeps DNS aliases, IPv4/IPv6, NAT/port-forwarding, Unix sockets and worker databases working. Under Laravel's PHPUnit parallel runner, the only accepted database-name variant is the isolated `{resolved}_test_{token}` database for the active `TEST_TOKEN`; any other mismatch, non-PostgreSQL connection, incomplete configuration, or unverifiable server identity fails closed before any write, and error output never includes connection values or credentials.

## Identity and Organization capability profile

Use `laravel-identity-organization-v1.json` with the shared fixture and Person overlay. It is an explicit projection, not a change to the shared contract fixture.

The profile currently includes:
- Accounts: `U_A`, `U_B`, `U_MULTI`, `U_NO_SCOPE`, `U_DELEGATE`.
- Units: all four Unit aliases.
- Memberships: `M_A`, `M_B`, `M_MULTI_A`, `M_MULTI_B`, `M_DELEGATE_A`.

It explicitly excludes:
- `U_ADMIN`: its platform-admin semantics depend on IAM/Grant behavior outside this slice.
- `U_DISABLED`: the current adapter has no approved disabled-account mapping.
- `M_ADMIN_ROOT`, `M_DISABLED_A`, and `M_EXPIRED`: excluded with their owner or unsupported temporal semantics documented.

Roles, direct permissions, Grants, Records, Workflow definitions, Delegations, and Membership validity fields are explicitly deferred with reasons in the profile. They are not silently mapped to Laravel behavior.

Every Account, Unit, and Membership alias in the shared fixture must be classified as included or excluded. The profile validator rejects unknown aliases, unclassified aliases, contradictory declarations, missing exclusion reasons, and non-empty unsupported collections without an explicit exclusion.

Prepare command usage:

```bash
php artisan contract-fixtures:prepare \
  --fixture=/path/to/core-mvp-v1.json \
  --laravel-overlay=tests/fixtures/adapters/laravel-current-core-v1.json \
  --capability-profile=tests/fixtures/adapters/laravel-identity-organization-v1.json \
  --confirm-test-environment
```

The current command now performs the identity-organization-v1 build:

- Creates the four explicit lookup tables' rows from the Laravel overlay (`tahsils`, `estekhdams`, `radifs`, `semats`).
- Creates fixture Units in parent-before-child order.
- Creates Person rows before User rows, preserving `users.n_code -> persons.n_code`.
- Creates selected Memberships, using `User::setPrimaryUnit()` for primary memberships and never inserting a primary pivot row directly.
- Records only the exact resource types/IDs and alias mappings created by that Run in its private manifest. Each Person receives a stable `person` alias derived from its Account alias as `P_<account_alias>`, independent of the Account alias that continues to target the User row.

Construction runs inside one PostgreSQL transaction. The complete resource/alias set is written to the manifest atomically while the transaction is open. A failure before commit rolls the database back and marks the Run `failed` with cleared resource/alias records; a failure injected after commit leaves the exact committed identities recorded on the failed manifest so a later cleanup can address only those rows. No secrets, tokens, raw passwords, or password hashes are written to the fixture or manifest.

Explicitly unsupported paths are rejected rather than mapped silently: disabled accounts, roles/permissions, Grants, Records, Workflow definitions, Delegations, and non-null Membership validity timestamps. A standalone Runner remains out of scope for this slice.

## Cleanup command

`contract-fixtures:cleanup` removes only the exact resources recorded in one Run manifest. Supported manifest resource types are limited to the `identity-organization-v1` slice: `tahsil`, `estekhdam`, `radif`, `semat`, `unit`, `person`, `account`, and `membership`.

Dry-run is the default. Real deletion requires both the reused environment confirmation and an explicit cleanup confirmation:

```bash
# Validate and show the planned reverse-dependency deletion order; no database or manifest writes.
php artisan contract-fixtures:cleanup <Run ID> --confirm-test-environment

# Execute the exact manifest-scoped deletions for one Run.
php artisan contract-fixtures:cleanup <Run ID> --confirm-test-environment --confirm-cleanup
```

The command reuses `TestDatabaseResolver`, `EnvironmentGuard`, and `DatabaseConnectionPreflight`. Before any DELETE it validates: `APP_ENV=testing`, explicit environment confirmation, PostgreSQL driver, allowed test database, the live PostgreSQL server identity (including a second independent connection to the resolved target), Run ID format and existing manifest, manifest schema version and root/resource/alias shapes, canonical positive integer IDs, supported resource types, Run status/cleanup eligibility, and alias targets inside the same Run. Caller-supplied resource IDs are never accepted.

Safety and lifecycle rules:

- The manifest is the sole authority for deletable types/IDs. No `migrate:fresh`, truncate, table drop, prefix/timestamp matching, bulk table DELETE, or user-supplied ID deletion path exists.
- Deletion order is derived from live PostgreSQL FK metadata (`pg_constraint`) and the actual manifest rows, producing reverse dependency order (including `units.parent_id` self-references and `users.n_code -> persons.n_code`). A dependency cycle fails closed before DELETE.
- Before any DELETE the command scans every FK that references a manifest resource, including `ON DELETE CASCADE`/`SET NULL` references, and stops with no database or manifest changes if any out-of-run row references fixture resources. In the cleanup transaction, manifest rows are locked `FOR UPDATE` so concurrent FK inserts are blocked; every DELETE targets exactly one manifest row by `id` and asserts exactly one affected row.
- All deletions for one Run execute in a single PostgreSQL transaction. A mid-cleanup failure rolls back the transaction, marks the Run `cleanup_failed` with failure-stage audit metadata, and remains retryable. A manifest-finalization failure after the database commit leaves the Run `cleaning` with an `after_commit` failure marker; a rerun verifies the exact all-absent state and finalizes without deleting other rows.
- Cleanup is idempotent: a `cleaned` Run exits successfully with no database or manifest changes. `prepared`, `failed` (only when provably committed `after_commit` or provably empty pre-commit), `cleanup_failed`, and resumable `cleaning` Runs are supported; ambiguous partial database states, missing/contradictory failure stages, corrupt manifests, and unknown statuses fail closed before DELETE.
- Each Run has its own non-blocking cleanup lock (`.cleanup.lock`) for the duration of validation/transaction/finalization. A concurrent cleanup of the same Run is rejected; independent Runs use separate lock files and do not interfere.
- The manifest records auditable `cleanup` metadata (`attempts`, `planned_count`, `started_at`, `last_attempt_at`, `completed_at`, `deleted_count`, `last_failure_stage`, `last_failed_at`) while keeping exact resource identities for audit. Command output, manifests, and logs never include passwords, secrets, tokens, or connection credentials; the resolved target is rendered without a password.

Limitations: the cleanup lock is a local filesystem lock for the Run directory (not a distributed lock), cleanup requires PostgreSQL catalog access, only the supported `identity-organization-v1` manifest types/statuses are accepted, and referenced out-of-run rows are never cascaded or modified — the operator must resolve them first. The command never merges or alters another Run's manifest.

Real dry-run output from an actual local run against the dedicated test database:

```text
Resolved target: pgsql://h_dashboard@127.0.0.1:5432/h_dashboard_test
Contract fixture cleanup dry-run completed; no database changes were made.
Run ID: 73799c21d5cf8dc8742eefeba8bed6c4
Run status: prepared
Resources in manifest: 23
Resources present: 23
Resources already absent: 0
Planned deletion order (23):
- membership:29 (user_units)
- membership:30 (user_units)
- membership:31 (user_units)
- membership:32 (user_units)
- membership:33 (user_units)
- account:25 (users)
- account:26 (users)
- account:27 (users)
- account:28 (users)
- account:29 (users)
- person:29 (persons)
- person:30 (persons)
- person:31 (persons)
- person:32 (persons)
- person:33 (persons)
- unit:49 (units)
- unit:48 (units)
- unit:50 (units)
- unit:47 (units)
- tahsil:38 (tahsils)
- estekhdam:21 (estekhdams)
- radif:21 (radifs)
- semat:21 (semats)
Dry-run only. No database or manifest changes were made. Pass --confirm-cleanup to execute.
```

The confirmed rerun on the same real Run reported `Contract fixture cleanup completed.`, `Run status: cleaned`, and `Deleted resources: 23`.

### Implemented, tested, and executed status

- Implemented: the `identity-organization-v1` Builder and its integration into `contract-fixtures:prepare`, including environment/database guard enforcement, validation-first orchestration, transaction rollback, atomic manifest recording, failure injection hooks, and explicit unsupported-path rejection.
- Implemented: `contract-fixtures:cleanup` for safe manifest-scoped cleanup, including strict manifest validation, live-FK reverse-dependency planning, external-reference protection, dry-run default, explicit confirmations, transactional exact-ID deletion, auditable `cleanup` metadata, resumable/retryable statuses, idempotency, per-Run cleanup locking, and independent Run cleanup.
- Tested in the repository suite: Builder tests against a real PostgreSQL test database cover ordering, lookup references, Person-before-User and `n_code` linkage, primary membership invariant, alias/manifest identity registration, uniqueness/collision failures, all construction failure-injection stages, unsupported paths, and concurrent execution against separate worker databases. Command feature tests cover successful building and no-write proof for guard/validation rejection. Cleanup unit tests cover manifest validation, reverse-dependency/cycle selection, registry audit transitions, and lock isolation; cleanup feature tests against real PostgreSQL cover dry-run/confirm/idempotency, exact-ID DELETE proof, preservation of pre-existing and other-Run rows, invalid env/driver/database/server-identity/unknown-Run/corrupt-manifest rejection with no writes, external FK protection, mid-delete rollback and after-commit finalization recovery, failed/ambiguous runs, and concurrent same-Run/independent-Run cleanup including parallel worker processes.
- Executed locally during development: targeted relevant suite runs, Pint, PHPStan, and the full `composer verify` gate (see PR/commit evidence for actual results). No shared `h-dashboard/contracts` repository was available in this workspace, so only this local adapter README was updated.
