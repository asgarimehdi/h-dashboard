# Health Dashboard — Database Schema Reference

> **Status:** verified against a live, fully migrated PostgreSQL instance on **2026-12-12**
> (PostgreSQL 16.4, PostGIS 3.4.3, **89 applied migrations**, 49 base tables, 404 columns,
> 52 foreign keys). Every table, column, type, default, constraint and index below was read
> from the database catalog and cross-checked against `database/migrations/`.
>
> **This file is the schema reference.** `AGENTS.md` keeps the one-line rules an agent needs;
> this file keeps the full data contract. If a migration changes the schema, update this file
> in the same pull request (the error- and ambiguity-prone details are in §11).
>
> **Non-goals:** application behaviour, HTTP contracts (see `references/api-endpoints.md`) and
> deployment. The database is the subject; the models are cited only where they explain a
> constraint or a naming choice.

## Contents

1. [Database platform](#1-database-platform)
2. [Conventions used across every table](#2-conventions-used-across-every-table)
3. [Table inventory](#3-table-inventory)
4. [Entity reference](#4-entity-reference)
5. [Entity relationship diagrams](#5-entity-relationship-diagrams)
6. [PostgreSQL and PostGIS](#6-postgresql-and-postgis)
7. [Delete and update behaviour](#7-delete-and-update-behaviour)
8. [Enumerations: what the database enforces vs what the app assumes](#8-enumerations-what-the-database-enforces-vs-what-the-app-assumes)
9. [Historical and removed schema elements](#9-historical-and-removed-schema-elements)
10. [Reconstructing the database from this document](#10-reconstructing-the-database-from-this-document)
11. [Verification report](#11-verification-report)

---

## 1. Database platform

| Item | Value |
|---|---|
| Engine | PostgreSQL **16** (`postgis/postgis:16-3.4`, verified on 16.4) |
| Spatial extension | **PostGIS 3.4.3** |
| Other required extension | **pg_trgm 1.6** (Persian `LIKE`/similarity search) |
| Schemas | `public` (application tables), extension-owned schemas (`topology`, `tiger`) |
| Connection `search_path` | `public` (`config/database.php`) |
| Character set | UTF8 (`DB_CHARSET=utf8`) |
| Application timezone | `Asia/Tehran` (`APP_TIMEZONE` default) |
| Cache / session / queue driver | Redis (`CACHE_STORE`, `SESSION_DRIVER`, `QUEUE_CONNECTION`) |

The application **requires PostgreSQL with PostGIS**. There is no supported MySQL or SQLite
deployment: several migrations branch on `DB::getDriverName()` and silently skip the PostGIS and
`pg_trgm` work on other drivers, which would leave the schema incomplete. Do not document or
provision MySQL as an equivalent target.

The Docker image also ships `fuzzystrmatch`, `postgis_tiger_geocoder` and `postgis_topology`.
No application table, index or query depends on them; only `postgis` and `pg_trgm` are required.

---

## 2. Conventions used across every table

These are properties of the whole schema, not repeated per table.

- **Primary keys** are `bigint` columns named `id`, backed by an owned sequence and a
  `nextval(...)` default (Laravel `$table->id()`, i.e. `bigserial` semantics). They are *not*
  `GENERATED … AS IDENTITY`. Exceptions: `cache.key`, `cache_locks.key`, `job_batches.id`,
  `migrations.id` (integer), `password_reset_tokens.email`, `sessions.id`, `notifications.id`
  (uuid), `spatial_ref_sys.srid`, and the three Spatie pivots, which use composite primary keys.
- **`unsignedBigInteger()` is not unsigned in PostgreSQL.** Every Laravel "unsigned" integer is
  a plain `bigint`; there is no `CHECK (col >= 0)`.
- **Strings** are `varchar(255)` unless the migration passes a length. The lengths actually in use
  are `10`, `20`, `45`, `64`, `100`, `191`, `256` and `2048`. `text` is used for free-form content.
- **`$table->enum(...)` is not a PostgreSQL enum type.** Laravel creates `varchar(255)` plus a
  named `CHECK` constraint (e.g. `tickets_priority_check`). Read "enum" in a migration as
  "varchar with a CHECK that must be replaced to add a value".
- **Timestamps** are `timestamp(0) without time zone`: **nullable and with no database default**.
  Eloquent writes `created_at`/`updated_at`; a raw `INSERT` that omits them stores `NULL`.
  `created_at` is absent on `activity_log_archives`, `cache`, `cache_locks`, `failed_jobs`,
  `migrations`, `model_has_permissions`, `model_has_roles`, `role_has_permissions`, `sessions`,
  `spatial_ref_sys` and `zabbix_sync_logs`.
- **Foreign keys are explicitly named** (`persons_u_id_foreign_units`, `tickets_user_fk`,
  `ta_ticket_fk`, …). Never rely on Laravel's generated name for these; use the name in the FK
  list of each table when writing DDL by hand.
- **`onDelete` defaults to `NO ACTION`** when the migration does not say otherwise. `NO ACTION`
  and `RESTRICT` both block the delete; `NO ACTION` checks at the end of the statement,
  `RESTRICT` immediately. This document prints the catalog value, not an interpretation.
- **Soft deletes** exist on exactly two tables: `users.deleted_at` and `ticket_comments.deleted_at`.
  Every other "delete" is a hard `DELETE`.
- **JSON vs JSONB.** `json` is used for audit/log payloads and settings
  (`activity_logs.old_values`, `notifications.data`, `users.settings`, …); `jsonb` is used where
  the schema is queried or indexed (`hardware_audits.changes`, `disease_cases.fields`).
- **No money or decimal columns, no application-defined views, no application triggers and no
  application-defined functions.** The views in `public` (`geometry_columns`,
  `geography_columns`) and the one non-internal trigger (`topology.layer_integrity_checks`)
  belong to PostGIS.
- **No row-level security and no per-row tenant column.** Unit scoping is enforced by application
  code (`AccessService`), not by the database.

---

## 3. Table inventory

49 base tables in `public`: **40 application tables** and **9 platform tables** (Laravel framework
and PostGIS infrastructure). The entity reference in §4 covers all 49.

### Application tables

**People and access** — `persons`, `users`, `user_units`, `semats`, `tahsils`, `estekhdams`,
`radifs`, `roles`, `permissions`, `role_has_permissions`, `model_has_roles`,
`model_has_permissions`, `personal_access_tokens`

**Organization and geography** — `units`, `unit_types`, `unit_type_relationships`, `regions`,
`boundaries`, `unit_populations`

**Work management** — `tickets`, `todos`, `task_activities`, `attachments`, `ticket_comments`,
`ticket_comment_reactions`, `maintenance_schedules`, `daily_reports`

**Hardware** — `hardwares`, `hardware_audits`

**Disease registry** — `patients`, `diseases`, `disease_field_defs`, `disease_cases`

**Notifications, audit and operations** — `notifications`, `activity_logs`,
`activity_log_archives`, `backup_runs`, `import_runs`, `scheduler_heartbeats`,
`zabbix_devices`, `zabbix_sync_logs`

### Platform tables (framework / extension)

`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations`, `sessions`,
`password_reset_tokens`, `spatial_ref_sys`.

With Redis as the cache/session/queue driver, `cache`, `cache_locks`, `sessions` and the three
queue tables are normally empty. `spatial_ref_sys` is owned by PostGIS and must never be written.

There is **no** `provinces` table (a province is a `regions` row with `type = 'province'`) and
**no** `hardware_histories` table (replaced by `hardware_audits`; see §9).

---

## 4. Entity reference

Each table lists the catalog columns in physical order. `Key` marks primary key (`PK`),
foreign key (`FK →`), a column of a unique constraint (`U`) and stored generated columns (`G`).
The bullets after the table are the actual constraints and indexes, followed by a note list for
behaviour the migration does not convey (application invariants, cascades, unused tables).

### 4.1 Identity, people and access

#### `persons` — HR records

The HR directory. A person is keyed by its surrogate `id`; the national code (`n_code`) is a unique
business key but never the primary key and must not be exposed to JavaScript.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(persons_id_seq)` | PK |
| `n_code` | varchar(10) | no | — | U |
| `f_name` | varchar(255) | no | — |  |
| `l_name` | varchar(255) | no | — |  |
| `t_id` | bigint | no | — | FK → `tahsils.id` |
| `e_id` | bigint | no | — | FK → `estekhdams.id` |
| `s_id` | bigint | no | — | FK → `semats.id` |
| `r_id` | bigint | no | — | FK → `radifs.id` |
| `u_id` | bigint | yes | — | FK → `units.id` |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `birth_date` | date | yes | — |  |
| `hire_date` | date | yes | — |  |
| `status` | varchar(20) | no | `'active'` |  |
| `phone` | varchar(20) | yes | — |  |
| `f_name_folded` | text | yes | generated | G |
| `l_name_folded` | text | yes | generated | G |
| `full_name_folded` | text | yes | generated | G |
| `full_name_rev_folded` | text | yes | generated | G |

- **Primary key:** (`id`)
- **Foreign key:** `e_id` → `estekhdams.id` — ON DELETE RESTRICT, ON UPDATE CASCADE
- **Foreign key:** `r_id` → `radifs.id` — ON DELETE RESTRICT, ON UPDATE CASCADE
- **Foreign key:** `s_id` → `semats.id` — ON DELETE RESTRICT, ON UPDATE CASCADE
- **Foreign key:** `t_id` → `tahsils.id` — ON DELETE RESTRICT, ON UPDATE CASCADE
- **Foreign key:** `u_id` → `units.id` — ON DELETE SET NULL, ON UPDATE CASCADE
- **Unique:** (`n_code`)
- `idx_persons_f_name_trgm` — gin (f_name `gin_trgm_ops`)
- `idx_persons_l_name_trgm` — gin (l_name `gin_trgm_ops`)
- `idx_persons_n_code_trgm` — gin (n_code `gin_trgm_ops`)
- `persons_birth_date_index` — btree (birth_date)
- `persons_e_id_index` — btree (e_id)
- `persons_f_name_folded_trgm` — gin (f_name_folded `gin_trgm_ops`)
- `persons_full_name_folded_trgm` — gin (full_name_folded `gin_trgm_ops`)
- `persons_full_name_rev_folded_trgm` — gin (full_name_rev_folded `gin_trgm_ops`)
- `persons_fullname_rev_trgm_idx` — gin (`<expression>` `gin_trgm_ops`)
- `persons_fullname_trgm_idx` — gin (`<expression>` `gin_trgm_ops`)
- `persons_l_name_folded_trgm` — gin (l_name_folded `gin_trgm_ops`)
- `persons_r_id_index` — btree (r_id)
- `persons_s_id_index` — btree (s_id)
- `persons_status_index` — btree (status)
- `persons_t_id_index` — btree (t_id)
- `persons_u_id_f_name_l_name_idx` — btree (u_id, f_name, l_name)
- `persons_u_id_index` — btree (u_id)
- `persons_u_id_n_code_idx` — btree (u_id, n_code)
- `persons_u_id_s_id_idx` — btree (u_id, s_id)
- `persons_u_id_s_id_n_code_idx` — btree (u_id, s_id, n_code)

> **Notes**
>
> - `f_name_folded`, `l_name_folded`, `full_name_folded` and `full_name_rev_folded` are PostgreSQL
>   **stored generated columns** (see §6.4), not application-maintained fields; never write them.
> - The four `*_folded` GIN trigram indexes serve Persian search; the bare-column trigram indexes
>   (`idx_persons_f_name_trgm`, `idx_persons_l_name_trgm`, `idx_persons_n_code_trgm`,
>   `persons_fullname_trgm_idx`, `persons_fullname_rev_trgm_idx`) still serve call sites that normalize
>   at query time.
> - `status` defaults to `active`; the application vocabulary is `active`, `inactive`, `retired` (no DB
>   CHECK).
> - `u_id` duplicates the *primary unit* information carried by `user_units`; `persons.u_id` is the HR
>   record, `user_units` is the access assignment, and the seeder keeps them aligned.

#### `users` — authenticated accounts

Authenticated accounts. There is **no `email` and no `name` column** — login is `n_code` +
`password`, and the display name comes from the linked `persons` row. `n_code` is a unique FK to
`persons.n_code` (not to `persons.id`).

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(users_id_seq)` | PK |
| `n_code` | varchar(10) | no | — | FK → `persons.n_code`, U |
| `password` | varchar(255) | no | — |  |
| `deleted_at` | timestamp(0) | yes | — |  |
| `remember_token` | varchar(100) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `settings` | json | yes | — |  |
| `session_epoch` | integer | no | `0` |  |

- **Primary key:** (`id`)
- **Foreign key:** `n_code` → `persons.n_code` — ON DELETE RESTRICT, ON UPDATE CASCADE
- **Unique:** (`n_code`)

> **Notes**
>
> - Soft deletes: `deleted_at` is set, the row stays. `User::person()` resolves to `null` once the
>   person is gone, which is why every `$x->user` in a view must be treated as nullable.
> - `session_epoch` is bumped when a `user_units` membership is removed; `ValidateSessionEpoch` rejects
>   sessions holding an older value.
> - `settings` is a free-form JSON column (user preferences).
> - Deleting a person is blocked while an account references it (`ON DELETE RESTRICT`).

#### `user_units` — user ↔ unit assignments (pivot)

Many-to-many user ↔ unit assignment with a surrogate `id`, a `role` and an `is_primary` flag. This
is the authorization pivot used by `AccessService`.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(user_units_id_seq)` | PK |
| `user_id` | bigint | no | — | FK → `users.id`, U |
| `unit_id` | bigint | no | — | FK → `units.id`, U |
| `role` | varchar(255) | no | `'staff'` |  |
| `is_primary` | boolean | no | `false` |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `unit_id` → `units.id` — ON DELETE CASCADE
- **Foreign key:** `user_id` → `users.id` — ON DELETE CASCADE
- **Unique:** (`user_id`, `unit_id`)
- **Check** (`user_units_role_check`): ((role) = ANY ((ARRAY['responsible', 'staff'])))
- `user_units_one_primary_per_user` — btree (user_id) WHERE is_primary *(partial)*
- `user_units_unit_id_index` — btree (unit_id)

> **Notes**
>
> - `user_units_one_primary_per_user` is a **partial unique index** on `(user_id) WHERE is_primary` — at
>   most one primary assignment per user, enforced by the database.
> - `role` is `responsible` or `staff` (DB CHECK), default `staff`.
> - Deleting a user or a unit cascades the pivot row.

#### `semats` — job titles

Lookup table for job titles (`name`).

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(semats_id_seq)` | PK |
| `name` | varchar(255) | no | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `name_folded` | text | yes | generated | G |

- **Primary key:** (`id`)
- `semats_name_folded_trgm` — gin (name_folded `gin_trgm_ops`)

#### `tahsils` — education levels

Lookup table for education levels (`name`).

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(tahsils_id_seq)` | PK |
| `name` | varchar(255) | no | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)

#### `estekhdams` — employment types

Lookup table for employment types (`name`).

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(estekhdams_id_seq)` | PK |
| `name` | varchar(255) | no | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)

#### `radifs` — ranks / grades

Lookup table for ranks / grades (`name`).

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(radifs_id_seq)` | PK |
| `name` | varchar(255) | no | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)

#### `roles` — Spatie roles

Spatie role table with an app-added `label` column for the Persian display name.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(roles_id_seq)` | PK |
| `name` | varchar(255) | no | — | U |
| `guard_name` | varchar(255) | no | — | U |
| `label` | varchar(255) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Unique:** (`name`, `guard_name`)

#### `permissions` — Spatie permissions

Spatie permission table with an app-added `label` column.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(permissions_id_seq)` | PK |
| `name` | varchar(255) | no | — | U |
| `guard_name` | varchar(255) | no | — | U |
| `label` | varchar(255) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Unique:** (`name`, `guard_name`)

#### `role_has_permissions` — role ↔ permission (pivot)

Spatie role → permission pivot. Composite PK, no surrogate id.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `permission_id` | bigint | no | — | PK, FK → `permissions.id` |
| `role_id` | bigint | no | — | PK, FK → `roles.id` |

- **Primary key:** (`permission_id`, `role_id`)
- **Foreign key:** `permission_id` → `permissions.id` — ON DELETE CASCADE
- **Foreign key:** `role_id` → `roles.id` — ON DELETE CASCADE

#### `model_has_roles` — role assignments (polymorphic pivot)

Spatie role assignment pivot. `model_type`/`model_id` are a polymorphic reference with **no FK**; in
this app the model is always `App\Models\User`.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `role_id` | bigint | no | — | PK, FK → `roles.id` |
| `model_type` | varchar(255) | no | — | PK |
| `model_id` | bigint | no | — | PK |

- **Primary key:** (`role_id`, `model_id`, `model_type`)
- **Foreign key:** `role_id` → `roles.id` — ON DELETE CASCADE
- `model_has_roles_model_id_model_type_index` — btree (model_id, model_type)

#### `model_has_permissions` — direct permission grants (polymorphic pivot)

Spatie direct-permission pivot (same polymorphic caveat as `model_has_roles`).

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `permission_id` | bigint | no | — | PK, FK → `permissions.id` |
| `model_type` | varchar(255) | no | — | PK |
| `model_id` | bigint | no | — | PK |

- **Primary key:** (`permission_id`, `model_id`, `model_type`)
- **Foreign key:** `permission_id` → `permissions.id` — ON DELETE CASCADE
- `model_has_permissions_model_id_model_type_index` — btree (model_id, model_type)

#### `personal_access_tokens` — Sanctum bearer tokens (with refresh lineage)

Sanctum tokens. The app adds refresh-token lineage: `family_id` groups one login and all its
rotations, `rotated_at` marks a consumed token, `revoked_at` marks a token that must not
authenticate.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(personal_access_tokens_id_seq)` | PK |
| `tokenable_type` | varchar(255) | no | — |  |
| `tokenable_id` | bigint | no | — |  |
| `name` | varchar(255) | no | — |  |
| `token` | varchar(64) | no | — | U |
| `abilities` | text | yes | — |  |
| `last_used_at` | timestamp(0) | yes | — |  |
| `expires_at` | timestamp(0) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `family_id` | uuid | no | `gen_random_uuid()` |  |
| `rotated_at` | timestamp(0) | yes | — |  |
| `revoked_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Unique:** (`token`)
- `personal_access_tokens_family_id_index` — btree (family_id)
- `personal_access_tokens_tokenable_type_tokenable_id_index` — btree (tokenable_type, tokenable_id)

**`sessions` and `password_reset_tokens`.** Both are platform tables: `sessions` is Laravel's
database session store (unused with `SESSION_DRIVER=redis`), and `password_reset_tokens` is the
default email-reset table. The application has **no `users.email` column and no email-reset
route**, so `password_reset_tokens` is dead schema kept for framework compatibility. See §4.7 for
their columns.

### 4.2 Organization, geography and GIS

#### `units` — organizational units (tree)

Organizational unit tree (`parent_id` self-reference). Optional `unit_type_id` and `region_id`;
optional `boundary_id` for the map polygon; optional `lat`/`lng` point; **no geometry is
mandatory**.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(units_id_seq)` | PK |
| `region_id` | bigint | yes | — | FK → `regions.id` |
| `parent_id` | bigint | yes | — | FK → `units.id` |
| `name` | varchar(255) | no | — |  |
| `unit_type_id` | bigint | yes | — | FK → `unit_types.id` |
| `lat` | double precision | yes | — |  |
| `lng` | double precision | yes | — |  |
| `description` | text | yes | — |  |
| `boundary_id` | bigint | yes | — | FK → `boundaries.id` |
| `is_active` | boolean | no | `true` |  |
| `can_receive_tickets` | boolean | no | `false` |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `geom` | geometry(Point,4326) | yes | — |  |
| `name_folded` | text | yes | generated | G |

- **Primary key:** (`id`)
- **Foreign key:** `boundary_id` → `boundaries.id` — ON DELETE CASCADE
- **Foreign key:** `parent_id` → `units.id` — ON DELETE RESTRICT, ON UPDATE CASCADE
- **Foreign key:** `region_id` → `regions.id` — ON DELETE RESTRICT, ON UPDATE CASCADE
- **Foreign key:** `unit_type_id` → `unit_types.id` — ON DELETE NO ACTION
- `idx_units_geom` — gist (geom)
- `units_is_active_parent_id_index` — btree (is_active, parent_id)
- `units_lat_lng_index` — btree (lat, lng)
- `units_name_folded_trgm` — gin (name_folded `gin_trgm_ops`)
- `units_name_trgm_idx` — gin (name `gin_trgm_ops`)
- `units_parent_id_index` — btree (parent_id)

> **Notes**
>
> - `geom` is `geometry(Point,4326)` backfilled **once** from `lat`/`lng` by the migration that added
>   it. It is a stale internal WKB duplicate of `lat`/`lng` with no consumer — nothing in `app/` writes
>   it and `UnitController::UNIT_COLUMNS` deliberately excludes it (#1954). `lat`/`lng` are the live
>   point; `boundary_id` is the live polygon.
> - `boundary_id` is **nullable** and **not unique** in the database, although `Boundary::unit()` is
>   declared `hasOne()`. Two units could legally reference the same boundary row.
> - `boundary_id` is `ON DELETE CASCADE`: null it out (`$unit->update(['boundary_id' => null])`) before
>   deleting the boundary, or the unit row is deleted. Child units block the cascade via
>   `units_parent_fk` (RESTRICT), so the damage is limited to a leaf.
> - There is no index on `boundary_id` or `region_id`; only `parent_id` (plus the composite
>   `is_active, parent_id`) is indexed.
> - `name_folded` is a stored generated column (see §6.4).

#### `unit_types` — unit classifications

Classification of units. Uniqueness is on `name` only.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(unit_types_id_seq)` | PK |
| `name` | varchar(255) | no | — | U |
| `description` | varchar(255) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Unique:** (`name`)

#### `unit_type_relationships` — allowed parent types per unit type

Whitelists which parent unit types a child type may have. **No unique constraint** on
`(child_unit_type_id, allowed_parent_unit_type_id)` — duplicates are possible.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(unit_type_relationships_id_seq)` | PK |
| `child_unit_type_id` | bigint | no | — | FK → `unit_types.id` |
| `allowed_parent_unit_type_id` | bigint | no | — | FK → `unit_types.id` |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `child_unit_type_id` → `unit_types.id` — ON DELETE CASCADE
- **Foreign key:** `allowed_parent_unit_type_id` → `unit_types.id` — ON DELETE CASCADE

> **Notes**
>
> - Both FKs cascade: deleting a unit type removes the rules that mention it.

#### `regions` — geographic divisions (province → county)

Geographic divisions. `type` is a free string; the seeded vocabulary is `province` and `county` and
counties point at their province through `parent_id`. There is **no `provinces` table**.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(regions_id_seq)` | PK |
| `name` | varchar(255) | no | — |  |
| `parent_id` | bigint | yes | — | FK → `regions.id` |
| `type` | varchar(255) | no | — |  |
| `boundary_id` | bigint | yes | — | FK → `boundaries.id` |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `boundary_id` → `boundaries.id` — ON DELETE CASCADE
- **Foreign key:** `parent_id` → `regions.id` — ON DELETE RESTRICT, ON UPDATE CASCADE
- `regions_parent_id_index` — btree (parent_id)

> **Notes**
>
> - `boundary_id` is nullable and `ON DELETE CASCADE`: deleting a boundary row deletes the region that
>   points at it. Clear `regions.boundary_id` first when the region must survive.
> - `parent_id` is RESTRICT + UPDATE CASCADE: a province with counties cannot be deleted.
> - The seeded tree is defined in `RegionSeeder`; migrations contain no region data.

#### `boundaries` — PostGIS polygons

PostGIS `MultiPolygon, 4326` polygons. Referenced by `units.boundary_id` and `regions.boundary_id`;
the polygon itself does not know which unit it belongs to.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(boundaries_id_seq)` | PK |
| `boundary` | geometry(MultiPolygon,4326) | no | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- `boundaries_boundary_spatial_index` — gist (boundary)

> **Notes**
>
> - `boundary` is `geometry(MultiPolygon,4326) NOT NULL`. A boundary row cannot store a `Polygon` or a
>   `Point`; callers must wrap single polygons in a MultiPolygon.
> - `ST_AsGeoJSON` is exposed through `Boundary::geojson`, which returns a **bare geometry** object (no
>   `Feature` wrapper).
> - The GIST index `boundaries_boundary_spatial_index` serves `ST_Contains`, `ST_Intersects` and
>   `ST_DistanceSphere` queries.

#### `unit_populations` — yearly population per unit

One population row per unit per year, unique on `(unit_id, year)`. Application rule: only the
base/leaf unit types in `BaseUnitTypes::IDS` own rows; an upper layer's population is always the
subtree sum, never an upper-layer row.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(unit_populations_id_seq)` | PK |
| `unit_id` | bigint | no | — | FK → `units.id`, U |
| `year` | smallint | no | — | U |
| `population` | integer | no | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `unit_id` → `units.id` — ON DELETE NO ACTION
- **Unique:** (`unit_id`, `year`)

> **Notes**
>
> - `year` is `smallint`; there is no CHECK on its range.
> - The unique `(unit_id, year)` allows exactly one population per unit-year.
> - The base-type-only rule is an application invariant (`BaseUnitTypes::IDS`), not a database
>   constraint. `DiseaseAggregationService::populationOf()` takes each unit's latest year and sums the
>   subtree, so a row on an upper-layer unit would be ignored rather than double-counted.

### 4.3 Work management: tickets, tasks and files

#### `tickets` — support tickets

Support tickets. `user_id` is the creator; it is nullable so system-generated tickets have no owner.
`status` has no DB CHECK; `priority` has a five-value CHECK that is wider than the app's three-value
vocabulary.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(tickets_id_seq)` | PK |
| `ticket_code` | varchar(255) | no | — | U |
| `user_id` | bigint | yes | — | FK → `users.id` |
| `unit_id` | bigint | no | — | FK → `units.id` |
| `subject` | varchar(255) | no | — |  |
| `content` | text | no | — |  |
| `priority` | varchar(255) | no | `'normal'` |  |
| `status` | varchar(255) | no | `'created'` |  |
| `current_assignee_id` | bigint | yes | — | FK → `users.id` |
| `accepted_at` | timestamp(0) | yes | — |  |
| `completed_at` | timestamp(0) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `task_id` | bigint | yes | — | FK → `todos.id` |
| `deadline` | date | yes | — |  |
| `archived_at` | timestamp(0) | yes | — |  |
| `schedule_id` | bigint | yes | — | FK → `maintenance_schedules.id` |

- **Primary key:** (`id`)
- **Foreign key:** `current_assignee_id` → `users.id` — ON DELETE SET NULL
- **Foreign key:** `schedule_id` → `maintenance_schedules.id` — ON DELETE SET NULL
- **Foreign key:** `task_id` → `todos.id` — ON DELETE SET NULL
- **Foreign key:** `unit_id` → `units.id` — ON DELETE RESTRICT
- **Foreign key:** `user_id` → `users.id` — ON DELETE CASCADE
- **Unique:** (`ticket_code`)
- **Check** (`tickets_priority_check`): ((priority) = ANY (ARRAY['urgent', 'high', 'normal', 'medium', 'low']))
- `tickets_archived_at_index` — btree (archived_at)
- `tickets_assignee_status_idx` — btree (current_assignee_id, status)
- `tickets_completed_at_index` — btree (completed_at)
- `tickets_content_folded_trgm_idx` — gin (`<folded expression>` `gin_trgm_ops`)
- `tickets_content_trgm_idx` — gin (content `gin_trgm_ops`)
- `tickets_created_at_index` — btree (created_at)
- `tickets_current_assignee_id_index` — btree (current_assignee_id)
- `tickets_schedule_id_idx` — btree (schedule_id)
- `tickets_status_created_at_idx` — btree (status, created_at)
- `tickets_status_index` — btree (status)
- `tickets_subject_folded_trgm_idx` — gin (`<folded expression>` `gin_trgm_ops`)
- `tickets_subject_trgm_idx` — gin (subject `gin_trgm_ops`)
- `tickets_task_status_idx` — btree (task_id, status)
- `tickets_ticket_code_folded_trgm_idx` — gin (`<folded expression>` `gin_trgm_ops`)
- `tickets_unit_id_index` — btree (unit_id)
- `tickets_unit_status_created_idx` — btree (unit_id, status, created_at)
- `tickets_updated_at_index` — btree (updated_at)
- `tickets_user_id_index` — btree (user_id)

> **Notes**
>
> - `status` has **no DB CHECK**; the application vocabulary is `created`, `forwarded`, `accepted`
>   (open) and `completed`, `rejected` (closed). Archiving is `archived_at`, never a sixth status.
> - `priority` has a DB CHECK accepting **five** values (`urgent`, `high`, `normal`, `medium`, `low`),
>   while `Ticket::PRIORITIES` understands only `low`, `normal`, `urgent`. A `medium`/`high` row is
>   storable but reportable by nothing: no UI bucket, aggregation or validation rule reads it.
> - `ticket_code` is unique and generated in application code (`T-` + 8 uppercase characters), not by a
>   sequence or default.
> - `user_id` became nullable so system-generated tickets (`maintenance:generate-due`) can exist without
>   an owner; `unit_id` stays mandatory and RESTRICT, so a unit with tickets cannot be deleted.
> - `task_id` is not unique: one todo can be the task of several tickets.
> - `archived_at`, `completed_at`, `created_at`, `updated_at`, `status`, `unit_id`,
>   `current_assignee_id` and `schedule_id` all carry dedicated or composite indexes; see the list
>   above.

#### `todos` — tasks

Tasks, optionally attached to a unit and a user. `start_at` is mandatory; `end_at` and completion
are optional.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(todos_id_seq)` | PK |
| `title` | varchar(255) | no | — |  |
| `start_at` | timestamp(0) | no | — |  |
| `end_at` | timestamp(0) | yes | — |  |
| `is_completed` | boolean | no | `false` |  |
| `unit_id` | bigint | yes | — | FK → `units.id` |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `user_id` | bigint | yes | — | FK → `users.id` |

- **Primary key:** (`id`)
- **Foreign key:** `unit_id` → `units.id` — ON DELETE SET NULL
- **Foreign key:** `user_id` → `users.id` — ON DELETE SET NULL
- `todos_completed_created_idx` — btree (is_completed, created_at)
- `todos_completed_end_at_idx` — btree (is_completed, end_at)
- `todos_created_at_index` — btree (created_at)
- `todos_start_at_idx` — btree (start_at)
- `todos_title_trgm_idx` — gin (title `gin_trgm_ops`)
- `todos_unit_completed_idx` — btree (unit_id, is_completed)
- `todos_unit_id_index` — btree (unit_id)
- `todos_updated_at_index` — btree (updated_at)
- `todos_user_id_index` — btree (user_id)

> **Notes**
>
> - `start_at` is NOT NULL; `end_at` is optional and may precede `start_at` (no CHECK).
> - `is_completed` is a boolean; completion time is not stored.
> - There is no template or recurrence column: `template_id`, `recurrence_rule`, `recurrence_interval`
>   and `last_generated_at` were added and then dropped on 2026-11-25 (§9), so a generated todo carries
>   no link to its template.

#### `task_activities` — ticket workflow events

Append-only workflow log for a ticket (forward, accept, complete, comment, …). `action` is
app-defined and has no DB CHECK.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(task_activities_id_seq)` | PK |
| `ticket_id` | bigint | no | — | FK → `tickets.id` |
| `user_id` | bigint | no | — | FK → `users.id` |
| `action` | varchar(255) | no | — |  |
| `description` | text | yes | — |  |
| `to_unit_id` | bigint | yes | — | FK → `units.id` |
| `to_user_id` | bigint | yes | — | FK → `users.id` |
| `is_internal` | boolean | no | `false` |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `ticket_id` → `tickets.id` — ON DELETE CASCADE
- **Foreign key:** `to_unit_id` → `units.id` — ON DELETE SET NULL
- **Foreign key:** `to_user_id` → `users.id` — ON DELETE SET NULL
- **Foreign key:** `user_id` → `users.id` — ON DELETE RESTRICT
- `task_activities_ticket_id_index` — btree (ticket_id)
- `task_activities_user_id_index` — btree (user_id)

> **Notes**
>
> - `action` is app-defined (`forward`, `accept`, `complete`, `reject`, `comment`, …) with no DB CHECK.
> - `is_internal` hides an activity from the reporter.
> - `to_unit_id` / `to_user_id` record the forward target and become NULL when that target is deleted.

#### `attachments` — ticket / activity files

Files attached to a ticket and, optionally, to the specific `task_activities` row that introduced
them.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(attachments_id_seq)` | PK |
| `ticket_id` | bigint | no | — | FK → `tickets.id` |
| `user_id` | bigint | no | — | FK → `users.id` |
| `file_path` | varchar(255) | no | — |  |
| `file_name` | varchar(255) | no | — |  |
| `file_size` | integer | no | — |  |
| `activity_id` | bigint | yes | — | FK → `task_activities.id` |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `activity_id` → `task_activities.id` — ON DELETE CASCADE
- **Foreign key:** `ticket_id` → `tickets.id` — ON DELETE CASCADE
- **Foreign key:** `user_id` → `users.id` — ON DELETE RESTRICT
- `attachments_activity_id_index` — btree (activity_id)
- `attachments_file_path_index` — btree (file_path)
- `attachments_ticket_id_index` — btree (ticket_id)
- `attachments_user_id_index` — btree (user_id)

> **Notes**
>
> - A file row points at a ticket and optionally at the specific activity that introduced it.
> - `user_id` is RESTRICT: the uploading account cannot be hard-deleted while the file exists.
> - Deleting the ticket or the activity cascades the file row (and the file on disk is removed by the
>   application).

#### `ticket_comments` — ticket discussion

Threaded comments (self-referencing `parent_id`) with soft deletes.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(ticket_comments_id_seq)` | PK |
| `ticket_id` | bigint | no | — | FK → `tickets.id` |
| `user_id` | bigint | no | — | FK → `users.id` |
| `parent_id` | bigint | yes | — | FK → `ticket_comments.id` |
| `body` | text | no | — |  |
| `body_html` | text | yes | — |  |
| `is_system` | boolean | no | `false` |  |
| `system_event` | varchar(255) | yes | — |  |
| `deleted_at` | timestamp(0) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `parent_id` → `ticket_comments.id` — ON DELETE CASCADE
- **Foreign key:** `ticket_id` → `tickets.id` — ON DELETE CASCADE
- **Foreign key:** `user_id` → `users.id` — ON DELETE CASCADE
- `ticket_comments_ticket_id_parent_id_created_at_index` — btree (ticket_id, parent_id, created_at)
- `ticket_comments_user_id_created_at_index` — btree (user_id, created_at)

> **Notes**
>
> - Soft deletes: `deleted_at` is set; the row and its position in the thread survive.
> - `parent_id` is a cascade self-FK (deleting a hard row removes its replies), but the normal path is a
>   soft delete.
> - `is_system` + `system_event` mark generated comments (status changes and similar) that are not
>   authored by a person.

#### `ticket_comment_reactions` — emoji reactions

One emoji reaction per user per comment; the unique key includes the reaction so a user may add
several different emojis.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(ticket_comment_reactions_id_seq)` | PK |
| `comment_id` | bigint | no | — | FK → `ticket_comments.id`, U |
| `user_id` | bigint | no | — | FK → `users.id`, U |
| `reaction` | varchar(255) | no | — | U |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `comment_id` → `ticket_comments.id` — ON DELETE CASCADE
- **Foreign key:** `user_id` → `users.id` — ON DELETE CASCADE
- **Unique:** (`comment_id`, `user_id`, `reaction`)
- `ticket_comment_reactions_comment_id_reaction_index` — btree (comment_id, reaction)

> **Notes**
>
> - Unique `(comment_id, user_id, reaction)` — the same user may react with several different emojis,
>   but not twice with the same one.

#### `maintenance_schedules` — recurring maintenance templates

Recurring maintenance templates that `maintenance:generate-due` turns into tickets. `frequency` has
no DB CHECK.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(maintenance_schedules_id_seq)` | PK |
| `unit_id` | bigint | yes | — | FK → `units.id` |
| `title` | varchar(255) | no | — |  |
| `frequency` | varchar(255) | no | `'monthly'` |  |
| `recurrence_interval` | integer | no | `1` |  |
| `last_generated_at` | timestamp(0) | yes | — |  |
| `next_due_at` | timestamp(0) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `unit_id` → `units.id` — ON DELETE SET NULL
- `maint_sched_unit_idx` — btree (unit_id)
- `maintenance_schedules_next_due_at_index` — btree (next_due_at)

> **Notes**
>
> - `frequency` is a free string (`daily` / `weekly` / `monthly` in the UI); no CHECK.
> - `last_generated_at` is the idempotency marker, `next_due_at` is the scheduler's due probe (indexed).
> - Tickets generated from this row keep `schedule_id`; deleting the schedule sets it NULL instead of
>   deleting history.

#### `daily_reports` — per-unit per-day report snapshots

Generated per-unit, per-day report snapshot. The unique `(unit_id, report_date)` is the race guard
for `reports:generate-daily`; `unit_id IS NULL` rows (orphaned after a unit delete) are exempt
because PostgreSQL treats NULLs as distinct.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(daily_reports_id_seq)` | PK |
| `unit_id` | bigint | yes | — | FK → `units.id`, U |
| `report_date` | date | no | — | U |
| `summary` | text | yes | — |  |
| `payload` | json | yes | — |  |
| `generated_by` | bigint | yes | — | FK → `users.id` |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `unit_id` → `units.id` — ON DELETE SET NULL
- **Foreign key:** `generated_by` → `users.id` — ON DELETE SET NULL
- **Unique:** (`unit_id`, `report_date`)
- `daily_reports_report_date_unit_id_index` — btree (report_date, unit_id)

> **Notes**
>
> - `payload` is a JSON snapshot, `summary` is the rendered text.
> - Both FKs are SET NULL: reports outlive the unit and the generating user.

### 4.4 Hardware inventory and audit

#### `hardwares` — hardware inventory

Hardware inventory. `n_code` is a **logical** link to `persons.n_code` with no FK, so hardware can
outlive the person record.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(hardwares_id_seq)` | PK |
| `n_code` | varchar(10) | no | — |  |
| `pc_name` | varchar(255) | no | — |  |
| `type` | varchar(255) | yes | — |  |
| `os` | varchar(255) | yes | — |  |
| `ip_valid` | varchar(255) | yes | — |  |
| `ip_local` | varchar(255) | yes | — |  |
| `mac` | varchar(255) | yes | — |  |
| `net_type` | varchar(255) | yes | — |  |
| `switch` | varchar(255) | yes | — |  |
| `port` | varchar(255) | yes | — |  |
| `shutdown` | boolean | no | `true` |  |
| `vlan` | varchar(255) | yes | — |  |
| `motherboard` | varchar(255) | yes | — |  |
| `cpu` | varchar(255) | yes | — |  |
| `ram` | varchar(255) | yes | — |  |
| `hdd` | varchar(255) | yes | — |  |
| `comments` | text | yes | — |  |
| `mark` | boolean | no | `false` |  |
| `clean_at` | date | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- `hardwares_comments_trgm_idx` — gin (comments `gin_trgm_ops`)
- `hardwares_cpu_index` — btree (cpu)
- `hardwares_hdd_index` — btree (hdd)
- `hardwares_ip_local_index` — btree (ip_local)
- `hardwares_ip_local_trgm_idx` — gin (ip_local `gin_trgm_ops`)
- `hardwares_ip_valid_trgm_idx` — gin (ip_valid `gin_trgm_ops`)
- `hardwares_mac_index` — btree (mac)
- `hardwares_mac_trgm_idx` — gin (mac `gin_trgm_ops`)
- `hardwares_mark_index` — btree (mark)
- `hardwares_n_code_index` — btree (n_code)
- `hardwares_net_type_index` — btree (net_type)
- `hardwares_pc_name_trgm_idx` — gin (pc_name `gin_trgm_ops`)
- `hardwares_ram_index` — btree (ram)
- `hardwares_shutdown_index` — btree (shutdown)
- `hardwares_type_os_shutdown_index` — btree (type, os, shutdown)
- `hardwares_type_trgm_idx` — gin (type `gin_trgm_ops`)
- `idx_hardware_n_code_trgm` — gin (n_code `gin_trgm_ops`)

> **Notes**
>
> - `shutdown` defaults to `true` and `mark` to `false`.
> - `clean_at` is a nullable date (last cleaning).
> - Search indexes: GIN trigram on `pc_name`, `type`, `comments`, `ip_local`, `ip_valid`, `mac` and
>   `n_code`; plain B-tree on `n_code`, `cpu`, `hdd`, `ram`, `mac`, `ip_local`, `net_type`, `mark`,
>   `shutdown` and the composite `(type, os, shutdown)`.

#### `hardware_audits` — hardware change audit trail

Field-level hardware audit trail. `hardware_id` deliberately has **no FK** so the trail survives
hardware deletion; `changes` is JSONB with a `jsonb_path_ops` GIN index.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(hardware_audits_id_seq)` | PK |
| `hardware_id` | bigint | no | — |  |
| `user_id` | bigint | yes | — | FK → `users.id` |
| `action` | varchar(255) | no | — |  |
| `changes` | jsonb | yes | — |  |
| `source` | varchar(255) | no | `'web'` |  |
| `ip_address` | varchar(255) | yes | — |  |
| `user_agent` | text | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `user_id` → `users.id` — ON DELETE SET NULL
- `hardware_audits_action_index` — btree (action)
- `hardware_audits_changes_gin_idx` — gin (changes jsonb_path_ops)
- `hardware_audits_hardware_id_created_at_index` — btree (hardware_id, created_at)
- `hardware_audits_user_id_index` — btree (user_id)

> **Notes**
>
> - `hardware_id` has no FK on purpose: the audit row must survive the hardware row.
> - `changes` is JSONB: full attributes for `created`/`deleted`, a `[{field, old, new}]` diff for
>   `updated`.
> - `action` vocabulary: `created`, `updated`, `deleted`, `bulk_mark`, `bulk_delete`, `force_deleted`,
>   `rollback`; `source` is `web`, `api`, `import` or `bulk` (both app-level, no CHECK).
> - `user_id` is SET NULL; `ip_address`/`user_agent` are stored as plain strings here (unlike
>   `activity_logs`, whose IP is `inet`).

### 4.5 Disease registry

#### `patients` — disease-registry patients

Disease-registry patients, intentionally separate from `persons` (decision 4). The only link is a
possibly-equal `kod_melli`; there is no FK in either direction. No soft deletes.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(patients_id_seq)` | PK |
| `kod_melli` | varchar(10) | no | — | U |
| `first_name` | varchar(255) | no | — |  |
| `last_name` | varchar(255) | no | — |  |
| `birth_date` | date | yes | — |  |
| `gender` | varchar(255) | no | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `first_name_folded` | text | yes | generated | G |
| `last_name_folded` | text | yes | generated | G |
| `full_name_folded` | text | yes | generated | G |
| `full_name_rev_folded` | text | yes | generated | G |

- **Primary key:** (`id`)
- **Unique:** (`kod_melli`)
- `patients_first_name_folded_trgm` — gin (first_name_folded `gin_trgm_ops`)
- `patients_full_name_folded_trgm` — gin (full_name_folded `gin_trgm_ops`)
- `patients_full_name_rev_folded_trgm` — gin (full_name_rev_folded `gin_trgm_ops`)
- `patients_last_name_folded_trgm` — gin (last_name_folded `gin_trgm_ops`)

> **Notes**
>
> - `birth_date` is a Gregorian `date`; the Jalali picker is a UI concern.
> - `gender` is `male`/`female` by application validation only — no DB CHECK.
> - The four `*_folded` columns are stored generated columns (see §6.4) with GIN trigram indexes.
> - `kod_melli` is unique but has no FK to `persons.n_code`.

#### `diseases` — disease catalogue

Disease catalogue. `slug` is the stable machine key.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(diseases_id_seq)` | PK |
| `name_fa` | varchar(255) | no | — |  |
| `slug` | varchar(255) | no | — | U |
| `is_active` | boolean | no | `true` |  |
| `sort` | integer | no | `0` |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Unique:** (`slug`)

> **Notes**
>
> - `is_active` lets a disease disappear from new forms without deleting its cases; `sort` orders the
>   catalogue.

#### `disease_field_defs` — per-disease dynamic fields

Dynamic form fields per disease. `type` is the only enum-like column in the disease schema that is
enforced by a DB CHECK.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(disease_field_defs_id_seq)` | PK |
| `disease_id` | bigint | no | — | FK → `diseases.id`, U |
| `field_key` | varchar(255) | no | — | U |
| `label_fa` | varchar(255) | no | — |  |
| `type` | varchar(255) | no | — |  |
| `unit` | varchar(255) | yes | — |  |
| `options` | json | yes | — |  |
| `required` | boolean | no | `false` |  |
| `sort` | integer | no | `0` |  |
| `is_active` | boolean | no | `true` |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `disease_id` → `diseases.id` — ON DELETE CASCADE
- **Unique:** (`disease_id`, `field_key`)
- **Check** (`disease_field_defs_type_check`): ((type) = ANY ((ARRAY['number', 'text', 'select', 'date'])))

> **Notes**
>
> - `type` is the only disease-schema column with a DB CHECK: `number`, `text`, `select`, `date`.
> - `options` (JSON) is meaningful only for `select`.
> - `is_active` retires a field without destroying historical `disease_cases.fields` values keyed by
>   `field_key`.
> - This is the only disease-registry FK that cascades (deleting a disease deletes its field
>   definitions).

#### `disease_cases` — recorded disease cases

Recorded cases. `unit_id` is the registering unit, `subject_unit_id` is the patient's unit, and
`recorded_by_user_id` is the staff account that recorded the case. Four FKs are plain NO ACTION /
RESTRICT — health data is never cascaded away — while `recorded_by_user_id` is nullable and SET
NULL on user deletion so removing a staff account keeps its cases.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(disease_cases_id_seq)` | PK |
| `patient_id` | bigint | no | — | FK → `patients.id`, U |
| `disease_id` | bigint | no | — | FK → `diseases.id`, U |
| `unit_id` | bigint | no | — | FK → `units.id` |
| `subject_unit_id` | bigint | no | — | FK → `units.id` |
| `recorded_by_user_id` | bigint | yes | — | FK → `users.id` |
| `diagnosed_at` | date | no | — | U |
| `recorded_at` | date | no | — |  |
| `fields` | jsonb | no | `'{}'` |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `disease_id` → `diseases.id` — ON DELETE NO ACTION
- **Foreign key:** `patient_id` → `patients.id` — ON DELETE NO ACTION
- **Foreign key:** `recorded_by_user_id` → `users.id` — ON DELETE SET NULL
- **Foreign key:** `subject_unit_id` → `units.id` — ON DELETE NO ACTION
- **Foreign key:** `unit_id` → `units.id` — ON DELETE NO ACTION
- **Unique:** (`patient_id`, `disease_id`, `diagnosed_at`)
- `disease_cases_diagnosed_at_index` — btree (diagnosed_at)
- `disease_cases_disease_id_subject_unit_id_index` — btree (disease_id, subject_unit_id)
- `disease_cases_patient_id_index` — btree (patient_id)
- `disease_cases_subject_unit_id_index` — btree (subject_unit_id)

> **Notes**
>
> - `fields` is JSONB defaulting to `{}`; keys are `disease_field_defs.field_key` values, validated by
>   the application (no schema per disease).
> - `recorded_at` is NOT NULL and has **no database default**; "today" is application behaviour.
> - Unique `(patient_id, disease_id, diagnosed_at)` — one case of a disease per patient per diagnosis
>   day.
> - The patient/disease/unit FKs are plain NO ACTION (`disease_cases_*_foreign`): patients, diseases
>   and units with cases cannot be deleted. `recorded_by_user_id` is nullable and ON DELETE SET NULL
>   (`disease_cases_recorded_by_user_id_foreign`), so deleting a staff user keeps the case.

### 4.6 Notifications, audit and operations

#### `notifications` — in-app notifications

Custom in-app notification table (not Laravel's `DatabaseNotification`). The UUID primary key is
assigned by the application, not by a database default.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | uuid | no | — | PK |
| `user_id` | bigint | no | — | FK → `users.id`, U |
| `type` | varchar(255) | no | — |  |
| `title` | varchar(255) | no | — |  |
| `body` | text | yes | — |  |
| `icon` | varchar(255) | no | `'o-bell'` |  |
| `color` | varchar(255) | no | `'text-info'` |  |
| `url` | varchar(255) | yes | — |  |
| `data` | json | yes | — |  |
| `is_read` | boolean | no | `false` |  |
| `read_at` | timestamp(0) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |
| `dedupe_key` | varchar(191) | yes | — | U |

- **Primary key:** (`id`)
- **Foreign key:** `user_id` → `users.id` — ON DELETE CASCADE
- **Unique:** (`user_id`, `dedupe_key`)
- `notifications_is_read_index` — btree (is_read)
- `notifications_user_id_index` — btree (user_id)
- `notifications_user_read_created_idx` — btree (user_id, is_read, created_at)

> **Notes**
>
> - `id` is `uuid` with **no DB default**; the model's `creating` hook and `NotificationService::send()`
>   assign `Str::uuid()`.
> - `type` is app-defined (`ticket_created`, `ticket_forwarded`, `ticket_completed`, `todo_assigned`,
>   …); no CHECK.
> - `data` is optional JSON payload; `url` is the click target.
> - Unique `(user_id, dedupe_key)`: passing the same `dedupeKey` twice for one user collides.
>   `dedupe_key` is NULL by default and PostgreSQL allows any number of NULLs.
> - `user_id` cascades, but users are soft-deleted, so the cascade only fires on a hard delete.

#### `activity_logs` — user action audit trail

User-action audit trail. `subject_type`/`subject_id` are a polymorphic pair with no FK; `user_id` is
SET NULL so logs survive user deletion.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(activity_logs_id_seq)` | PK |
| `user_id` | bigint | yes | — | FK → `users.id` |
| `type` | varchar(255) | no | — |  |
| `subject_type` | varchar(255) | yes | — |  |
| `subject_id` | bigint | yes | — |  |
| `description` | text | no | — |  |
| `old_values` | json | yes | — |  |
| `new_values` | json | yes | — |  |
| `ip_address` | inet | yes | — |  |
| `user_agent` | varchar(255) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `user_id` → `users.id` — ON DELETE SET NULL
- `activity_logs_created_at_index` — btree (created_at)
- `activity_logs_subject_type_subject_id_index` — btree (subject_type, subject_id)
- `activity_logs_type_index` — btree (type)
- `activity_logs_user_created_idx` — btree (user_id, created_at)
- `activity_logs_user_id_index` — btree (user_id)

> **Notes**
>
> - `ip_address` is PostgreSQL `inet`, not a string.
> - `subject_type`/`subject_id` are a polymorphic pair with no FK; `user_id` is SET NULL.
> - Rows older than 12 months are moved to `activity_log_archives` by `data:archive`.

#### `activity_log_archives` — cold storage for activity logs

Cold-storage mirror of `activity_logs`, written by `data:archive`. It keeps the original timestamps
and adds `archived_at`.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(activity_log_archives_id_seq)` | PK |
| `user_id` | bigint | yes | — |  |
| `type` | varchar(255) | no | — |  |
| `subject_type` | varchar(255) | yes | — |  |
| `subject_id` | bigint | yes | — |  |
| `description` | text | no | — |  |
| `old_values` | json | yes | — |  |
| `new_values` | json | yes | — |  |
| `ip_address` | inet | yes | — |  |
| `user_agent` | varchar(255) | yes | — |  |
| `original_created_at` | timestamp(0) | yes | — |  |
| `original_updated_at` | timestamp(0) | yes | — |  |
| `archived_at` | timestamp(0) | no | `CURRENT_TIMESTAMP` |  |

- **Primary key:** (`id`)
- `activity_log_archives_original_created_at_index` — btree (original_created_at)
- `activity_log_archives_subject_type_subject_id_index` — btree (subject_type, subject_id)
- `activity_log_archives_user_id_index` — btree (user_id)

> **Notes**
>
> - No FK to `users`: archived rows keep the numeric `user_id` even after the user is hard-deleted.
> - `original_created_at` / `original_updated_at` preserve the source timestamps; `archived_at` is NOT
>   NULL with a `CURRENT_TIMESTAMP` default.

#### `backup_runs` — scheduled backup run history

One row per `backup:create` attempt (`success`/`failure`). Deliberately outside `TableRegistry`: it
is scheduler state, not restorable hospital data.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(backup_runs_id_seq)` | PK |
| `status` | varchar(20) | no | — |  |
| `message` | text | yes | — |  |
| `archive` | varchar(255) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- `backup_runs_created_at_index` — btree (created_at)

> **Notes**
>
> - `status` is `success` or `failure` (application vocabulary, no CHECK).
> - `archive` is the archive file name/path; `message` carries the failure reason.

#### `scheduler_heartbeats` — scheduler liveness evidence

One row per scheduled task heartbeat (#2333). `ops:check` updates
`task = ops:check` every five minutes. Deliberately outside `TableRegistry`:
scheduler state is not restorable hospital data.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(scheduler_heartbeats_id_seq)` | PK |
| `task` | varchar(100) | no | — | U |
| `last_run_at` | timestamp(0) | yes | — |  |
| `last_status` | varchar(20) | yes | — |  |
| `alerts_count` | integer | no | `0` |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- `scheduler_heartbeats_task_unique` — unique (task)

> **Notes**
>
> - `last_status` is `ok`, `warning` or `alert` (application vocabulary, no CHECK).
> - `alerts_count` is the number of alerts emitted by the latest `ops:check` run.

#### `import_runs` — committed import runs

Durable proof that an import transaction committed, so a retried worker can answer "did this run
commit?". `entity` is `hardware`, `persons` or `units`.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(import_runs_id_seq)` | PK |
| `token` | varchar(255) | no | — | U |
| `user_id` | bigint | yes | — | FK → `users.id` |
| `entity` | varchar(20) | no | — |  |
| `path` | varchar(255) | no | — |  |
| `created` | integer | no | `0` |  |
| `updated` | integer | no | `0` |  |
| `skipped` | integer | no | `0` |  |
| `errors` | integer | no | `0` |  |
| `error_messages` | json | yes | — |  |
| `committed_at` | timestamp(0) | no | — |  |
| `published_at` | timestamp(0) | yes | — |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- **Foreign key:** `user_id` → `users.id` — ON DELETE SET NULL
- **Unique:** (`token`)
- `import_runs_committed_at_index` — btree (committed_at)

> **Notes**
>
> - `entity` is `hardware`, `persons` or `units` (application vocabulary, no CHECK).
> - `committed_at` is stamped inside the sheet transaction; `published_at` after the result is
>   published.
> - `imports:prune-sheets` deletes `import_runs` history rows older than 30 days by default (uploaded
>   sheets after 7).
> - Counts are `unsignedInteger` columns in the migration; PostgreSQL stores them as plain `integer`
>   with a `0` default.

#### `zabbix_devices` — monitored Zabbix devices

Monitored Zabbix devices; replaces the old hard-coded item-ID arrays. `type` is `network` or
`wireless` (app-level, no CHECK).

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(zabbix_devices_id_seq)` | PK |
| `name` | varchar(255) | no | — |  |
| `type` | varchar(20) | no | — |  |
| `out_item_id` | varchar(255) | yes | — |  |
| `in_item_id` | varchar(255) | yes | — |  |
| `signal_item_id` | varchar(255) | yes | — |  |
| `frequency_item_id` | varchar(255) | yes | — |  |
| `response_item_id` | varchar(255) | yes | — |  |
| `initial_duration` | integer | no | `3600` |  |
| `min` | double precision | yes | — |  |
| `max` | double precision | yes | — |  |
| `sort_order` | integer | no | `0` |  |
| `is_active` | boolean | no | `true` |  |
| `created_at` | timestamp(0) | yes | — |  |
| `updated_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`id`)
- `zabbix_devices_sort_order_index` — btree (sort_order)
- `zabbix_devices_type_is_active_index` — btree (type, is_active)

> **Notes**
>
> - `type` is `network` or `wireless` (`ZabbixDevice::TYPE_*`), no CHECK.
> - The five `*_item_id` columns are Zabbix item IDs stored as strings; any of them may be NULL for a
>   device that does not expose that metric.
> - `initial_duration` defaults to 3600 (seconds); `min`/`max` are optional display bounds.

#### `zabbix_sync_logs` — Zabbix sync run history

Append-only history of Zabbix sync runs. No `created_at`/`updated_at`; the event time is `ran_at`.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(zabbix_sync_logs_id_seq)` | PK |
| `success` | boolean | no | — |  |
| `error` | text | yes | — |  |
| `ran_at` | timestamp(0) | no | — |  |

- **Primary key:** (`id`)
- `zabbix_sync_logs_ran_at_index` — btree (ran_at)

> **Notes**
>
> - `consecutive_failures` was dropped; the table has only `success`, `error` and `ran_at` besides the
>   id.
> - No timestamps: `ran_at` is both the event time and the index key.

### 4.7 Framework and platform tables

These tables come from Laravel stubs or the PostGIS extension. They are reproduced here so an
independent team can recreate a byte-compatible schema, but they are not application data.

#### `cache` — framework cache store

Laravel cache table. `CACHE_STORE=redis` in the shipped configuration, so this table is normally
empty.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `key` | varchar(255) | no | — | PK |
| `value` | text | no | — |  |
| `expiration` | integer | no | — |  |

- **Primary key:** (`key`)

> **Notes**
>
> - `value` is `text` (serialized payload), `expiration` is a Unix timestamp `integer`.

#### `cache_locks` — framework cache locks

Laravel cache-lock table, same driver caveat as `cache`.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `key` | varchar(255) | no | — | PK |
| `owner` | varchar(255) | no | — |  |
| `expiration` | integer | no | — |  |

- **Primary key:** (`key`)

> **Notes**
>
> - `owner` identifies the lock holder; `expiration` is a Unix timestamp.

#### `jobs` — framework queue jobs

Laravel queue table. `QUEUE_CONNECTION=redis` in the shipped configuration.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(jobs_id_seq)` | PK |
| `queue` | varchar(255) | no | — |  |
| `payload` | text | no | — |  |
| `attempts` | smallint | no | — |  |
| `reserved_at` | integer | yes | — |  |
| `available_at` | integer | no | — |  |
| `created_at` | integer | no | — |  |

- **Primary key:** (`id`)
- `jobs_queue_index` — btree (queue)

> **Notes**
>
> - Standard Laravel queue table: `reserved_at`, `available_at` and `created_at` are Unix timestamps
>   stored as `integer`.

#### `job_batches` — framework job batches

Laravel batch metadata table.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | varchar(255) | no | — | PK |
| `name` | varchar(255) | no | — |  |
| `total_jobs` | integer | no | — |  |
| `pending_jobs` | integer | no | — |  |
| `failed_jobs` | integer | no | — |  |
| `failed_job_ids` | text | no | — |  |
| `options` | text | yes | — |  |
| `cancelled_at` | integer | yes | — |  |
| `created_at` | integer | no | — |  |
| `finished_at` | integer | yes | — |  |

- **Primary key:** (`id`)

> **Notes**
>
> - `failed_job_ids` and `options` are serialized `text`; batch timestamps are Unix `integer` values.

#### `failed_jobs` — framework failed queue jobs

Laravel failed-job table.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | bigint | no | `nextval(failed_jobs_id_seq)` | PK |
| `uuid` | varchar(255) | no | — | U |
| `connection` | text | no | — |  |
| `queue` | text | no | — |  |
| `payload` | text | no | — |  |
| `exception` | text | no | — |  |
| `failed_at` | timestamp(0) | no | `CURRENT_TIMESTAMP` |  |

- **Primary key:** (`id`)
- **Unique:** (`uuid`)

> **Notes**
>
> - `failed_at` defaults to `CURRENT_TIMESTAMP`; `uuid` is unique.

#### `migrations` — framework migration ledger

Ledger of applied migrations; 89 rows on a fully migrated database at the time of writing.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | integer | no | `nextval(migrations_id_seq)` | PK |
| `migration` | varchar(255) | no | — |  |
| `batch` | integer | no | — |  |

- **Primary key:** (`id`)

> **Notes**
>
> - `batch` groups migrations applied together; `migration` is the file's basename.

#### `sessions` — framework session store

Laravel's database session table. The shipped configuration sets `SESSION_DRIVER=redis`, so this
table is normally empty.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `id` | varchar(255) | no | — | PK |
| `user_id` | bigint | yes | — |  |
| `ip_address` | varchar(45) | yes | — |  |
| `user_agent` | text | yes | — |  |
| `payload` | text | no | — |  |
| `last_activity` | integer | no | — |  |

- **Primary key:** (`id`)
- `sessions_last_activity_index` — btree (last_activity)
- `sessions_user_id_index` — btree (user_id)

#### `password_reset_tokens` — framework password-reset store

Laravel's default email-based reset table. The application has no `users.email` column and no email
reset route, so this table is unused.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `email` | varchar(255) | no | — | PK |
| `token` | varchar(255) | no | — |  |
| `created_at` | timestamp(0) | yes | — |  |

- **Primary key:** (`email`)

#### `spatial_ref_sys` — PostGIS spatial reference systems

PostGIS extension table (8 500 SRID definitions). It is owned by the extension and is never written
by the application.

| Column | Type | Null | Default | Key |
|---|---|---|---|---|
| `srid` | integer | no | — | PK |
| `auth_name` | varchar(256) | yes | — |  |
| `auth_srid` | integer | yes | — |  |
| `srtext` | varchar(2048) | yes | — |  |
| `proj4text` | varchar(2048) | yes | — |  |

- **Primary key:** (`srid`)
- **Check** (`spatial_ref_sys_srid_check`): ((srid > 0) AND (srid <= 998999))

> **Notes**
>
> - Owned by the `postgis` extension. Never migrate, seed or write it from application code.

---

## 5. Entity relationship diagrams

The diagrams are [Mermaid `erDiagram`](https://mermaid.js.org/syntax/entityDiagram.html) blocks,
rendered by GitHub. They cover the **40 application tables**. Solid lines are database foreign
keys; dashed lines are references the application maintains without a constraint (explained in
the label). Cardinality is read left-to-right: `A ||--o{ B` means "one A relates to zero or many
B; each B relates to exactly one A".

Attribute lists are deliberately reduced to the primary key and the foreign keys — the full column
list is §4, which is the single source of truth. A nullable FK makes the relationship optional
(`|o`); a `NOT NULL` FK makes it mandatory (`||`).

### 5.1 People and access

```mermaid
erDiagram
    PERSONS {
        bigint id PK
        varchar n_code
        bigint u_id FK
        bigint s_id FK
    }
    USERS {
        bigint id PK
        varchar n_code FK
        int session_epoch
    }
    USER_UNITS {
        bigint id PK
        bigint user_id FK
        bigint unit_id FK
        varchar role
        boolean is_primary
    }
    UNITS {
        bigint id PK
        varchar name
    }
    SEMATS {
        bigint id PK
        varchar name
    }
    TAHSILS {
        bigint id PK
        varchar name
    }
    ESTEKHDAMS {
        bigint id PK
        varchar name
    }
    RADIFS {
        bigint id PK
        varchar name
    }

    PERSONS ||--o| USERS : "n_code (UNIQUE FK)"
    UNITS |o--o{ PERSONS : "u_id (nullable)"
    SEMATS ||--o{ PERSONS : "s_id"
    TAHSILS ||--o{ PERSONS : "t_id"
    ESTEKHDAMS ||--o{ PERSONS : "e_id"
    RADIFS ||--o{ PERSONS : "r_id"
    USERS ||--o{ USER_UNITS : "user_id"
    UNITS ||--o{ USER_UNITS : "unit_id"
```

### 5.2 Roles, permissions and tokens

```mermaid
erDiagram
    USERS {
        bigint id PK
        varchar n_code FK
    }
    ROLES {
        bigint id PK
        varchar name
    }
    PERMISSIONS {
        bigint id PK
        varchar name
    }
    ROLE_HAS_PERMISSIONS {
        bigint role_id PK
        bigint permission_id PK
    }
    MODEL_HAS_ROLES {
        bigint role_id PK
        varchar model_type PK
        bigint model_id PK
    }
    MODEL_HAS_PERMISSIONS {
        bigint permission_id PK
        varchar model_type PK
        bigint model_id PK
    }
    PERSONAL_ACCESS_TOKENS {
        bigint id PK
        varchar tokenable_type
        bigint tokenable_id
        uuid family_id
    }

    ROLES ||--o{ ROLE_HAS_PERMISSIONS : "role_id"
    PERMISSIONS ||--o{ ROLE_HAS_PERMISSIONS : "permission_id"
    ROLES ||--o{ MODEL_HAS_ROLES : "role_id"
    PERMISSIONS ||--o{ MODEL_HAS_PERMISSIONS : "permission_id"
    USERS |o..o{ MODEL_HAS_ROLES : "model_id (polymorphic, no FK)"
    USERS |o..o{ MODEL_HAS_PERMISSIONS : "model_id (polymorphic, no FK)"
    USERS |o..o{ PERSONAL_ACCESS_TOKENS : "tokenable (polymorphic, no FK)"
```

### 5.3 Organization and geography

```mermaid
erDiagram
    UNITS {
        bigint id PK
        bigint parent_id FK
        bigint unit_type_id FK
        bigint region_id FK
        bigint boundary_id FK
        geometry geom
    }
    UNIT_TYPES {
        bigint id PK
        varchar name
    }
    UNIT_TYPE_RELATIONSHIPS {
        bigint id PK
        bigint child_unit_type_id FK
        bigint allowed_parent_unit_type_id FK
    }
    REGIONS {
        bigint id PK
        bigint parent_id FK
        bigint boundary_id FK
        varchar type
    }
    BOUNDARIES {
        bigint id PK
        geometry boundary
    }
    UNIT_POPULATIONS {
        bigint id PK
        bigint unit_id FK
        smallint year
        integer population
    }
    PERSONS {
        bigint id PK
        bigint u_id FK
    }

    UNITS |o--o{ UNITS : "parent_id (nullable)"
    UNITS |o--o{ PERSONS : "u_id (nullable)"
    UNIT_TYPES |o--o{ UNITS : "unit_type_id (nullable)"
    UNIT_TYPES ||--o{ UNIT_TYPE_RELATIONSHIPS : "child_unit_type_id"
    UNIT_TYPES ||--o{ UNIT_TYPE_RELATIONSHIPS : "allowed_parent_unit_type_id"
    REGIONS |o--o{ REGIONS : "parent_id (nullable)"
    REGIONS |o--o{ UNITS : "region_id (nullable)"
    BOUNDARIES |o--o{ UNITS : "boundary_id (nullable, not unique)"
    BOUNDARIES |o--o{ REGIONS : "boundary_id (nullable)"
    UNITS ||--o{ UNIT_POPULATIONS : "unit_id"
```

### 5.4 Tickets, tasks and files

```mermaid
erDiagram
    TICKETS {
        bigint id PK
        bigint user_id FK
        bigint unit_id FK
        bigint current_assignee_id FK
        bigint task_id FK
        bigint schedule_id FK
        varchar status
        timestamp archived_at
    }
    TODOS {
        bigint id PK
        bigint unit_id FK
        bigint user_id FK
    }
    MAINTENANCE_SCHEDULES {
        bigint id PK
        bigint unit_id FK
        varchar frequency
    }
    TASK_ACTIVITIES {
        bigint id PK
        bigint ticket_id FK
        bigint user_id FK
        bigint to_unit_id FK
        bigint to_user_id FK
    }
    ATTACHMENTS {
        bigint id PK
        bigint ticket_id FK
        bigint activity_id FK
        bigint user_id FK
    }
    TICKET_COMMENTS {
        bigint id PK
        bigint ticket_id FK
        bigint user_id FK
        bigint parent_id FK
        timestamp deleted_at
    }
    TICKET_COMMENT_REACTIONS {
        bigint id PK
        bigint comment_id FK
        bigint user_id FK
        varchar reaction
    }
    USERS {
        bigint id PK
    }
    UNITS {
        bigint id PK
    }

    UNITS ||--o{ TICKETS : "unit_id (RESTRICT)"
    USERS |o--o{ TICKETS : "user_id (creator, nullable)"
    USERS |o--o{ TICKETS : "current_assignee_id (nullable)"
    TODOS |o--o{ TICKETS : "task_id (nullable)"
    MAINTENANCE_SCHEDULES |o--o{ TICKETS : "schedule_id (nullable)"
    UNITS |o--o{ TODOS : "unit_id (nullable)"
    USERS |o--o{ TODOS : "user_id (nullable)"
    UNITS |o--o{ MAINTENANCE_SCHEDULES : "unit_id (nullable)"
    TICKETS ||--o{ TASK_ACTIVITIES : "ticket_id"
    USERS ||--o{ TASK_ACTIVITIES : "user_id (RESTRICT)"
    UNITS |o--o{ TASK_ACTIVITIES : "to_unit_id (nullable)"
    USERS |o--o{ TASK_ACTIVITIES : "to_user_id (nullable)"
    TICKETS ||--o{ ATTACHMENTS : "ticket_id"
    TASK_ACTIVITIES |o--o{ ATTACHMENTS : "activity_id (nullable)"
    USERS ||--o{ ATTACHMENTS : "user_id (RESTRICT)"
    TICKETS ||--o{ TICKET_COMMENTS : "ticket_id"
    USERS ||--o{ TICKET_COMMENTS : "user_id"
    TICKET_COMMENTS |o--o{ TICKET_COMMENTS : "parent_id (nullable)"
    TICKET_COMMENTS ||--o{ TICKET_COMMENT_REACTIONS : "comment_id"
    USERS ||--o{ TICKET_COMMENT_REACTIONS : "user_id"
```

### 5.5 Disease registry

```mermaid
erDiagram
    PATIENTS {
        bigint id PK
        varchar kod_melli
        varchar gender
    }
    DISEASES {
        bigint id PK
        varchar slug
        boolean is_active
    }
    DISEASE_FIELD_DEFS {
        bigint id PK
        bigint disease_id FK
        varchar field_key
        varchar type
    }
    DISEASE_CASES {
        bigint id PK
        bigint patient_id FK
        bigint disease_id FK
        bigint unit_id FK
        bigint subject_unit_id FK
        date diagnosed_at
        date recorded_at
        jsonb fields
    }
    UNITS {
        bigint id PK
    }
    UNIT_POPULATIONS {
        bigint id PK
        bigint unit_id FK
        smallint year
        integer population
    }

    PATIENTS ||--o{ DISEASE_CASES : "patient_id"
    DISEASES ||--o{ DISEASE_CASES : "disease_id"
    UNITS ||--o{ DISEASE_CASES : "unit_id (registering unit)"
    UNITS ||--o{ DISEASE_CASES : "subject_unit_id (patient unit)"
    DISEASES ||--o{ DISEASE_FIELD_DEFS : "disease_id (CASCADE)"
    UNITS ||--o{ UNIT_POPULATIONS : "unit_id"
```

`patients` has **no foreign key to `persons`**: the only link is a possibly-equal `kod_melli` /
`n_code` value (decision 4).

### 5.6 Hardware inventory

```mermaid
erDiagram
    PERSONS {
        bigint id PK
        varchar n_code
    }
    HARDWARES {
        bigint id PK
        varchar n_code
        varchar pc_name
    }
    HARDWARE_AUDITS {
        bigint id PK
        bigint hardware_id
        bigint user_id FK
        varchar action
        jsonb changes
    }
    USERS {
        bigint id PK
    }

    PERSONS |o..o{ HARDWARES : "n_code (logical, no FK)"
    HARDWARES ||..o{ HARDWARE_AUDITS : "hardware_id (no FK, survives deletes)"
    USERS |o--o{ HARDWARE_AUDITS : "user_id (SET NULL)"
```

### 5.7 Notifications, audit and operations

```mermaid
erDiagram
    USERS {
        bigint id PK
    }
    NOTIFICATIONS {
        uuid id PK
        bigint user_id FK
        varchar type
        varchar dedupe_key
    }
    ACTIVITY_LOGS {
        bigint id PK
        bigint user_id FK
        varchar subject_type
        bigint subject_id
    }
    ACTIVITY_LOG_ARCHIVES {
        bigint id PK
        bigint user_id
    }
    DAILY_REPORTS {
        bigint id PK
        bigint unit_id FK
        bigint generated_by FK
        date report_date
    }
    IMPORT_RUNS {
        bigint id PK
        varchar token
        bigint user_id FK
        varchar entity
    }
    UNITS {
        bigint id PK
    }
    BACKUP_RUNS {
        bigint id PK
        varchar status
    }
    ZABBIX_DEVICES {
        bigint id PK
        varchar type
    }
    ZABBIX_SYNC_LOGS {
        bigint id PK
        boolean success
        timestamp ran_at
    }

    USERS ||--o{ NOTIFICATIONS : "user_id (CASCADE)"
    USERS |o--o{ ACTIVITY_LOGS : "user_id (SET NULL)"
    ACTIVITY_LOGS |o..o{ ACTIVITY_LOG_ARCHIVES : "cold storage (no FK)"
    UNITS |o--o{ DAILY_REPORTS : "unit_id (SET NULL)"
    USERS |o--o{ DAILY_REPORTS : "generated_by (SET NULL)"
    USERS |o--o{ IMPORT_RUNS : "user_id (SET NULL)"
```

`backup_runs`, `zabbix_devices` and `zabbix_sync_logs` have no relationships; they are shown
because they are standalone application tables, not because they link to anything.

---

## 6. PostgreSQL and PostGIS

### 6.1 Geometry inventory

There are exactly **two** spatial columns. Everything else called "geometry" in the UI is derived
at read time.

| Table.column | Type | SRID | Nullable | Spatial index |
|---|---|---|---|---|
| `boundaries.boundary` | `geometry(MultiPolygon,4326)` | 4326 | no | GIST `boundaries_boundary_spatial_index` |
| `units.geom` | `geometry(Point,4326)` | 4326 | yes | GIST `idx_units_geom` |

There are **no** geography columns, no `geometry(Polygon)`, no Z/M dimensions, no spatial
constraints beyond the type modifier, and no triggers that maintain geometry.

### 6.2 The Unit / Region / Boundary model

The map data model has three distinct layers. They are easy to conflate; keep them apart:

1. **`units.lat` / `units.lng`** — `double precision`, nullable, written by the application.
   This is the live point of a unit. It is indexed as a plain B-tree `(lat, lng)` for bounding-box
   filters (`Unit::scopeWithinBounds`, `scopeNearby`).
2. **`units.geom`** — `geometry(Point,4326)`, nullable. It was backfilled **once** from
   `lat`/`lng` by `2026_08_03_004321_add_geometry_to_units_table` and is not written by any
   application code. It is a stale internal duplicate of `lat`/`lng` with no consumer (#1954);
   after a unit's coordinates change, `geom` is stale. `lat`/`lng` remain authoritative.
3. **`boundaries.boundary`** — `geometry(MultiPolygon,4326)`, NOT NULL, the polygon. A unit and a
   region point at a boundary row through `boundary_id`; the boundary row does not know its owner.

Consequences:

- **A unit does not need any geometry.** `lat`, `lng`, `geom` and `boundary_id` are all nullable.
  Map layers must tolerate units with none of them.
- **Region geometry is not stored on `regions`.** It is `regions.boundary_id → boundaries.boundary`
  (nullable). Provinces and counties differ only by `regions.type` and `parent_id`; there is no
  separate province table.
- **Polygon queries go through the relation**, e.g. `Unit::scopeContainingPoint` uses
  `ST_Contains(boundaries.boundary, point)`, and `scopeIntersectsBoundary` uses `ST_Intersects`.
  Both are served by the GIST index on `boundaries.boundary`.
- **GeoJSON is derived**, never stored: `Boundary::geojson` runs `ST_AsGeoJSON` and returns a
  **bare geometry** object (no `Feature` wrapper, MultiPolygon intact). This is a documented
  contract — `fitBounds` throws if a Feature wrapper is introduced.
- **`units.boundary_id` is `ON DELETE CASCADE`.** Clear `units.boundary_id` (and
  `regions.boundary_id` where relevant) before deleting the boundary row, or the referencing row
  is deleted with it. `units_parent_fk` is `RESTRICT`, so units with children block the cascade
  (the damage is limited to a leaf).

### 6.3 Spatial functions referenced by the application and its migrations

`ST_Contains`, `ST_Intersects`, `ST_DistanceSphere`, `ST_GeomFromText`, `ST_SetSRID`,
`ST_MakePoint`, `ST_AsGeoJSON`, `ST_GeomFromEWKB`. All are PostGIS built-ins; the application
defines no SQL functions of its own.

### 6.4 Stored generated columns and trigram search

Ten columns are PostgreSQL **`GENERATED ALWAYS AS (...) STORED`** columns. They are computed by the
database on every write, including raw `DB::table()->insert()`; never insert or update them.

| Table | Columns | Expression source |
|---|---|---|
| `persons` | `f_name_folded`, `l_name_folded`, `full_name_folded`, `full_name_rev_folded` | `PersianNormalizer::foldSeparatorsSql()` |
| `units` | `name_folded` | same |
| `semats` | `name_folded` | same |
| `patients` | `first_name_folded`, `last_name_folded`, `full_name_folded`, `full_name_rev_folded` | same |

The fold: replace ZWNJ/ZWJ with a space, map Arabic `ي`/`ك` to Persian `ی`/`ک`, unify `أ`/`إ`/`آ`
to `ا`, transliterate Persian and Arabic-Indic digits to ASCII, and collapse runs of spaces.

Each folded column has a GIN trigram index (`gin (col gin_trgm_ops)`). `tickets` additionally has
GIN trigram **expression** indexes on the folded forms of `subject`, `content` and `ticket_code`
(`tickets_subject_folded_trgm_idx`, `tickets_content_folded_trgm_idx`,
`tickets_ticket_code_folded_trgm_idx`), plus plain-column trigram indexes on `subject`, `content`,
`title` (todos), `name` (units) and the hardware text columns.

`pg_trgm` is therefore a hard deployment requirement, not an optional search enhancement: without
it these indexes cannot be created and `LIKE '%term%'` search degrades to a sequential scan.

### 6.5 JSON and JSONB

| Column | Type | Purpose |
|---|---|---|
| `activity_logs.old_values`, `.new_values` | `json` | before/after snapshot |
| `activity_log_archives.old_values`, `.new_values` | `json` | archived copy |
| `users.settings` | `json` | user preferences |
| `notifications.data` | `json` | notification payload |
| `daily_reports.payload` | `json` | report snapshot |
| `disease_field_defs.options` | `json` | select options |
| `import_runs.error_messages` | `json` | per-row errors |
| `hardware_audits.changes` | `jsonb` | audit diff; GIN `jsonb_path_ops` |
| `disease_cases.fields` | `jsonb` | dynamic field values; default `'{}'` |

---

## 7. Delete and update behaviour

Complete matrix of the 52 foreign keys, grouped by the effect on the **referencing** row.

### `ON DELETE CASCADE` — the child row is deleted with the parent

| Child | FK | Parent |
|---|---|---|
| `regions` | `regions_boundary_fk` | `boundaries` |
| `units` | `units_boundary_fk` | `boundaries` |
| `unit_type_relationships` | `utr_child_fk`, `utr_parent_fk` | `unit_types` |
| `disease_field_defs` | `disease_field_defs_disease_id_foreign` | `diseases` |
| `user_units` | `uu_user_fk`, `uu_unit_fk` | `users`, `units` |
| `tickets` | `tickets_user_fk` | `users` |
| `task_activities` | `ta_ticket_fk` | `tickets` |
| `attachments` | `att_ticket_fk`, `att_activity_fk` | `tickets`, `task_activities` |
| `ticket_comments` | `ticket_comments_ticket_id_foreign`, `.parent_id_foreign`, `.user_id_foreign` | `tickets`, `ticket_comments`, `users` |
| `ticket_comment_reactions` | `comment_id`, `user_id` | `ticket_comments`, `users` |
| `notifications` | `notifications_user_id_foreign` | `users` |
| `role_has_permissions` | both FKs | `roles`, `permissions` |
| `model_has_roles` | `role_id` | `roles` |
| `model_has_permissions` | `permission_id` | `permissions` |

Because `users` is soft-deleted, the user cascades only fire on a hard delete.

### `ON DELETE SET NULL` — the child row survives, the FK becomes NULL

| Child | FK | Parent |
|---|---|---|
| `persons` | `persons_u_id_foreign_units` | `units` (`ON UPDATE CASCADE`) |
| `tickets` | `tickets_assignee_fk`, `tickets_task_id_foreign`, `tickets_schedule_fk` | `users`, `todos`, `maintenance_schedules` |
| `todos` | `todos_unit_fk`, `todos_user_id_foreign` | `units`, `users` |
| `task_activities` | `ta_tounit_fk`, `ta_touser_fk` | `units`, `users` |
| `maintenance_schedules` | `maint_sched_unit_fk` | `units` |
| `daily_reports` | `daily_report_unit_fk`, `daily_report_user_fk` | `units`, `users` |
| `activity_logs` | `activity_logs_user_id_foreign` | `users` |
| `hardware_audits` | `hardware_audits_user_id_foreign` | `users` |
| `import_runs` | `import_runs_user_id_foreign` | `users` |

### `NO ACTION` / `RESTRICT` — the delete is blocked

| Child | FK | Parent |
|---|---|---|
| `users` | `users_n_code_fk` | `persons.n_code` (`ON UPDATE CASCADE`) |
| `persons` | `persons_t_id_fk`, `persons_e_id_fk`, `persons_s_id_fk`, `persons_r_id_fk` | lookups (`ON UPDATE CASCADE`) |
| `units` | `units_parent_fk` (`ON UPDATE CASCADE`), `units_region_fk` (`ON UPDATE CASCADE`), `units_type_fk` | `units`, `regions`, `unit_types` |
| `regions` | `regions_parent_fk` (`ON UPDATE CASCADE`) | `regions` |
| `attachments` | `att_user_fk` | `users` |
| `task_activities` | `ta_user_fk` | `users` |
| `tickets` | `tickets_unit_fk` | `units` |
| `disease_cases` | all four FKs | `patients`, `diseases`, `units` |
| `unit_populations` | `unit_populations_unit_id_foreign` | `units` |

Nine `ON UPDATE CASCADE` rules sit on lookup keys and on self-referencing id columns
(the five `persons` FKs, `units.parent_id`, `units.region_id`, `regions.parent_id`,
`users.n_code`).
No other FK has a non-default update rule.

---

## 8. Enumerations: what the database enforces vs what the app assumes

The schema contains **no PostgreSQL `ENUM` types**. Some string columns have a `CHECK`; most are
validated only in application code. Reconstructing the database correctly does not mean recreating
the application vocabulary — but a team reading the schema needs to know where each lives.

| Column | Database enforcement | Application vocabulary |
|---|---|---|
| `tickets.priority` | **CHECK, 5 values**: `urgent, high, normal, medium, low` | `low, normal, urgent` (`Ticket::PRIORITIES`) — a wider DB is deliberate |
| `tickets.status` | none | `created, forwarded, accepted` (open) / `completed, rejected` (closed) |
| `user_units.role` | **CHECK**: `responsible, staff` | same two values |
| `disease_field_defs.type` | **CHECK**: `number, text, select, date` | same four values |
| `persons.status` | none | `active, inactive, retired`; default `active` |
| `patients.gender` | none | `male, female` |
| `maintenance_schedules.frequency` | none | `daily, weekly, monthly`; default `monthly` |
| `zabbix_devices.type` | none | `network, wireless` (`ZabbixDevice::TYPE_*`) |
| `import_runs.entity` | none | `hardware, persons, units` |
| `backup_runs.status` | none | `success, failure` |
| `hardware_audits.action` | none | `created, updated, deleted, bulk_mark, bulk_delete, force_deleted, rollback` |
| `hardware_audits.source` | none | `web, api, import, bulk`; default `web` |
| `notifications.type` | none | `ticket_created`, `ticket_forwarded`, `ticket_completed`, `todo_assigned`, … |
| `task_activities.action` | none | `forward`, `accept`, `complete`, `reject`, `comment`, … |
| `activity_logs.type` | none | login/logout and per-module CRUD verbs |

`regions.type` is also unconstrained; the seeded values are `province` and `county`.

---

## 9. Historical and removed schema elements

These are **not** part of the current schema. They are recorded so the documentation is not
confused with an older snapshot, and so nobody recreates them.

| Element | Status | Detail |
|---|---|---|
| `provinces` table | **never existed** | A province is a `regions` row with `type = 'province'`. The old data-model document listed a `provinces` table; that was phantom. |
| `users.email`, `users.name` | **never existed** | `users` has `n_code`, `password`, `deleted_at`, `remember_token`, `timestamps`, `settings`, `session_epoch`. Login is `n_code` + password. |
| `regions.unit_type_id` | **never existed** | `regions` has a free-string `type`; unit types belong to `units.unit_type_id`. |
| `persons.semat_id` | **never existed** | The job-title FK column is `persons.s_id`; `semat_id` is only an HTTP/query alias. |
| `hardware_histories` | **dropped** (2026-08-03) | Migrated into `hardware_audits` by `2026_08_03_133916_migrate_hardware_histories_to_audits`, then dropped. `HardwareHistorySeeder` keeps its historical name but writes `hardware_audits` rows. |
| `patients.city` | **dropped** (2026-10-26) | Added in the original `patients` migration, removed one day later. `attnum` still has a gap at position 7. |
| `todos.recurrence_rule`, `recurrence_interval`, `last_generated_at` | **dropped** (2026-11-25) | Added 2026-08-29, removed when recurring todos moved to `maintenance_schedules`. |
| `todos.template_id` | **dropped** (2026-11-25) | Added 2026-11-22 to record a generated todo's template, removed three days later. Generated todos no longer carry a template identity. |
| `zabbix_sync_logs.consecutive_failures` | **dropped** (2026-11-11) | The streak counter moved out of the schema. `attnum` now jumps from 2 (`success`) to 4 (`error`). |
| Duplicate hardware trigram indexes | **dropped** (2026-11-16) | `add_trgm_indexes_to_hardware_and_units_search` (2026-08-26) and `add_trigram_indexes_to_hardware_and_persons` (2026-09-06) built overlapping `pg_trgm` GIN indexes under two naming families. The cleanup dropped the five duplicate `idx_hardware_*` copies, keeping `hardwares_*` plus `idx_hardware_n_code_trgm`, which exists only in the second family. |
| `tickets.priority` as a three-value enum | **superseded** (2026-07-28) | The original CHECK allowed `low, normal, urgent`; `add_medium_priority_to_tickets_table` replaced it with the current five-value CHECK. |

Migration timestamps are part of the names; the dates above are the filename dates, not deployment
dates.

---

## 10. Reconstructing the database from this document

### 10.1 Recommended path

1. Start `postgis/postgis:16-3.4` (or any PostgreSQL 16 with PostGIS 3.4 and `pg_trgm`).
2. Set `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`,
   `DB_CHARSET=utf8`; keep `search_path=public`.
3. Run `php artisan migrate --no-interaction` — **this is the authoritative reconstruction**,
   it also creates the extensions (`CREATE EXTENSION IF NOT EXISTS postgis`, `… pg_trgm`).
4. Run `php artisan db:seed --no-interaction`. Seeding is **not optional** for a working system:
   roles, permissions, unit types, regions/boundaries, units, semats/tahsils/estekhdams/radifs and
   the Zabbix device list are data, not schema. A migrated but unseeded database has no users,
   roles or organization tree. `UsersTableSeeder` deliberately skips the demo accounts in
   production, so a production deployment must create its own first account.

### 10.2 What the migration history alone does not tell you

These are the details an independent team must take from this document (or from the running
database), because a naive replay of `Schema::create()` calls will miss them:

1. **Extensions.** `postgis` and `pg_trgm` must exist before the geometry and trigram objects;
   the migrations create them themselves but only on `pgsql`.
2. **Stored generated columns.** The exact `foldSeparatorsSql()` expression is in the migration and
   in the catalog; it must be reproduced byte-for-byte (ZWNJ/ZWJ handling, Arabic→Persian letter
   mapping, digit transliteration, space collapsing). The PHP trait is the single source.
3. **GIN operator classes.** Trigram indexes are `gin (column gin_trgm_ops)`; a plain `gin (column)`
   fails. `hardware_audits.changes` uses `gin (changes jsonb_path_ops)`.
4. **Partial unique index.** `user_units_one_primary_per_user` is
   `CREATE UNIQUE INDEX … ON user_units (user_id) WHERE is_primary` — a table-level `UNIQUE` cannot
   express it.
5. **Expression trigram indexes on `tickets`** are built on the folded expression, not on a column.
6. **Volatile default.** `personal_access_tokens.family_id` is `uuid NOT NULL DEFAULT
   gen_random_uuid()`; existing rows were backfilled by that default at `ALTER TABLE` time.
7. **`units.geom` is not maintained.** Recreating the column is easy; keeping it in sync is not
   something the schema does.
8. **Seeded vocabulary and polygons.** `RegionSeeder`, `BoundarySeeder` and friends hold the
   province/county tree and the polygon data; these are data rows, not migrations.
9. **Application-level invariants** that the database does **not** enforce. The full list is §10.4;
   the schema-relevant ones are: `units.boundary_id` is not unique although the model treats it as
   one-to-one; `persons.u_id` and `user_units` can disagree (only the "one primary per user" rule is
   enforced, by a partial index); and `daily_reports` uniqueness exempts `unit_id IS NULL` rows by
   SQL semantics.
10. **Timestamps have no database defaults.** A reconstruction that inserts rows with raw SQL must
    write `created_at`/`updated_at` itself or accept `NULL`.

### 10.3 Reconstruction checklist

| Requirement | Where it is answered |
|---|---|
| Create the database | §1 (engine, extensions, encoding, schema) |
| Create all tables and columns | §4 (49 tables, 404 columns, types, nullability, defaults) |
| Reproduce constraints and indexes | §4 bullets, §6.4, §7, §8 |
| Recreate foreign keys | §7 (all 52, with delete/update rules) |
| Configure PostGIS columns and indexes | §6.1–§6.3 |
| Understand Unit / Region / Boundary | §6.2 |
| Separate database contracts from application invariants | §8, §10.2, §10.4, §11.3 |

### 10.4 Facts that live only in application code

A schema-only reconstruction produces a database that cannot enforce these; each is a contract the
application layer owns and a reader must not infer from the tables:

- **Unit scoping.** `AccessService::accessibleUnitIds()` is request-scoped and `[]` means *no
  access*, not *unrestricted*. Scheduler and queue code must call `AccessService::allUnitIds()`
  instead, because the request-scoped value is always `[]` outside HTTP.
- **"Open ticket".** `created` / `forwarded` / `accepted` **and** `archived_at IS NULL`, defined once
  in `Ticket::open()` / `Ticket::openSql()`. There is no `open` value in `status`.
- **Archiving is a timestamp.** `archived_at` is stamped on a completed ticket; it is never a sixth
  status value and the transition is one-way.
- **Boundary deletion order.** Clear `units.boundary_id` and `regions.boundary_id` before deleting a
  `boundaries` row; the cascades would otherwise delete the referencing rows.
- **`ticket_code` format.** `T-` followed by eight uppercase random characters, generated in each
  create path; the database only enforces uniqueness.
- **Population ownership.** Only base/leaf unit types (`BaseUnitTypes::IDS`) own
  `unit_populations` rows; every upper layer is the subtree sum.
- **Notification dedupe.** Writers go through `NotificationService::send()`; `(user_id, dedupe_key)`
  is the idempotency key and `dedupe_key IS NULL` disables it.
- **Disease case payload.** `disease_cases.fields` is a JSON object whose keys must be the
  `disease_field_defs.field_key` values of the same disease, validated in application code.
- **`patients` ↔ `persons`.** The only link is a possibly-equal `kod_melli` / `n_code`; there is no
  foreign key in either direction, by design.
- **`hardwares.n_code`.** A logical link to `persons.n_code` with no FK, so hardware survives the
  person record.
- **`users.session_epoch`.** Bumped when a `user_units` membership is removed;
  `ValidateSessionEpoch` rejects a session carrying an older value.
- **Role delegation.** A delegated role/user manager can never grant a privilege it does not hold,
  and `admin` is admin-only; the schema has no column for either rule.

---

## 11. Verification report

### 11.1 Sources

| Source | Use |
|---|---|
| `database/migrations/*.php` (89 files) | authoritative DDL history; provenance and intent comments |
| Live PostgreSQL 16.4 / PostGIS 3.4.3 catalog (`pg_class`, `pg_attribute`, `pg_attrdef`, `pg_constraint`, `pg_indexes`, `pg_extension`) | current physical schema: columns, types, defaults, constraints, indexes |
| `pg_dump --schema-only` | independent cross-check of the catalog queries |
| `app/Models/*.php` (34 models) | relationship names, soft deletes, casts, application vocabulary |
| `database/seeders/*.php` | seeded regions, boundaries, Zabbix devices, roles/permissions |
| `AGENTS.md`, `docs/agents/*.md`, `references/api-endpoints.md` | existing claims to reconcile and de-duplicate |

### 11.2 Checks performed

- **Table count.** 89 applied migrations → 49 base tables in `public`; every table in §4 exists in
  the database and every database table appears in §4. No `provinces`, no `hardware_histories`.
- **Columns and types.** 404 columns; each row of §4 is generated from the catalog, not retyped.
- **Foreign keys.** 52 FKs, each listed with its real delete/update rule; the §7 matrix is grouped
  from the same catalog rows.
- **Unique constraints.** 18 unique constraints plus 1 partial unique index, all present.
- **Checks.** 4 CHECK constraints (`tickets.priority`, `user_units.role`,
  `disease_field_defs.type`, `spatial_ref_sys.srid`); no enum types.
- **Spatial.** 2 geometry columns, both SRID 4326, both with GIST indexes; MultiPolygon vs Point
  distinction documented; nullable geometry verified.
- **Generated columns.** 10 stored generated columns; expressions verified against
  `PersianNormalizer::foldSeparatorsSql()` and the catalog.
- **Indexes.** 189 index objects; constraint-backed indexes are represented by their constraint,
  the remainder listed per table (including partial, GIN, trigram and expression indexes).
- **History.** Dropped objects were read from the migrations that drop them
  (`hardware_histories`, `patients.city`, todo recurrence/template columns,
  `zabbix_sync_logs.consecutive_failures`, duplicate hardware indexes).

### 11.3 Known limitations and unresolved ambiguities

1. **`units.geom` is stale by design.** The migration backfills it once from `lat`/`lng`; no
   application code writes or reads it, and `UnitController::UNIT_COLUMNS` excludes it on purpose
   (#1954). The remaining risk is data, not schema: after a unit's coordinates change, `geom` no
   longer matches. `lat`/`lng` are authoritative; do not add a consumer without adding a writer.
2. **`units.boundary_id` is not unique while `Boundary::unit()` is `hasOne()`.** The database permits
   many units per boundary; the model assumes one. The safe reading is "one boundary per unit by
   convention, many units per boundary by schema" — the point cannot be settled from the schema.
3. **`persons.u_id` vs `user_units`.** Two sources of "which unit does this person belong to".
   Seeder alignment does not create a database invariant; no migration enforces agreement.
4. **`tickets.priority` CHECK is wider than the application vocabulary.** `medium`/`high` are
   storable but not represented in `Ticket::PRIORITIES`, labels or UI buckets. This is deliberate
   per the model comment; a data audit could still find such rows.
5. **`tickets.task_id` is not unique.** The model calls it `task()` (a `belongsTo`), but the schema
   allows one todo to be the task of many tickets. Do not read the model name as cardinality.
6. **`password_reset_tokens` and the database `sessions` table are unused** with the shipped Redis
   configuration and the password-change UI; they remain because the framework stubs created them.
   They are not part of the runtime contract.
7. **`spatial_ref_sys` is extension-owned.** `pg_dump` omits it; recreating the schema through
   migrations re-creates it with PostGIS. Do not treat it as application data or seed it.
8. **Seed data is required but not versioned in migrations.** A schema-only reconstruction yields
   an empty, non-functional system. Which seeders are mandatory is a README concern, not a schema
   constraint; this document names the ones that carry reference data.
9. **Row counts, index sizes and query plans** are environment-specific and deliberately omitted.

---

*Last verified: 2026-12-12. Maintenance: when a migration changes the schema, regenerate the
catalog sections from the running database and update §11.1–§11.3; do not hand-edit a column
table without checking the catalog.*
