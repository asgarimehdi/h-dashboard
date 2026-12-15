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

Explicitly unsupported paths are rejected rather than mapped silently: disabled accounts, roles/permissions, Grants, Records, Workflow definitions, Delegations, and non-null Membership validity timestamps. The full cleanup lifecycle and a standalone Runner remain out of scope for this slice.

### Implemented, tested, and executed status

- Implemented: the `identity-organization-v1` Builder and its integration into `contract-fixtures:prepare`, including environment/database guard enforcement, validation-first orchestration, transaction rollback, atomic manifest recording, failure injection hooks, and explicit unsupported-path rejection.
- Tested in the repository suite: Builder tests against a real PostgreSQL test database cover ordering, lookup references, Person-before-User and `n_code` linkage, primary membership invariant, alias/manifest identity registration, uniqueness/collision failures, all construction failure-injection stages, unsupported paths, and concurrent execution against separate worker databases. Command feature tests cover successful building and no-write proof for guard/validation rejection.
- Executed locally during development: targeted relevant suite runs, Pint, PHPStan, and the full `composer verify` gate (see PR/commit evidence for actual results). No shared `h-dashboard/contracts` repository was available in this workspace, so only this local adapter README was updated.
