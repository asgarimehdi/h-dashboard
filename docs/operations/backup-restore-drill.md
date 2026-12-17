# Backup, off-host copy and restore drill

Operational runbook for the backup module (issues #2056, #2270). This covers
what a full backup contains, how to configure the off-host copy without
putting credentials in code, how to restore, and how to run a recoverable
restore drill.

---

## 1. What a backup contains

A full backup is one `.zip` archive written by `php artisan backup:create`
(daily 02:00) or by the admin Backup page.

| Content | Location in the archive |
|---|---|
| Every registered business table — **37 tables**, including the five Spatie authorization tables (`permissions`, `roles`, `model_has_permissions`, `model_has_roles`, `role_has_permissions`) | `<table>.json` |
| Row counts, skipped attachment count and format version | `manifest.json` |
| Attachment bytes referenced by `attachments.file_path` rows | `files/<normalized relative path>` |

Deliberately **not** included: system/laravel tables (`sessions`, `cache`,
`jobs`, `failed_jobs`, `migrations`, `personal_access_tokens`), the backup /
import bookkeeping tables (`backup_runs`, `import_runs`), and PostGIS ledger
tables. Because API tokens and web sessions are never backed up, restoring
always revokes them for accounts that existed before the restore.

Missing or unsafe attachment files (for example an orphan row whose file is
already gone, or a path escaping the private disk root) are skipped during
export instead of failing the whole backup. They are never silent (#2332):
the export counts them, logs a warning with the skipped row ids, and records
`skipped_attachments` in `manifest.json`. A scheduled `backup:create` run
that skipped any payload is recorded in `backup_runs` with status `warning`
and a message carrying the count — never as green `success` — and the Backup
page shows it as a warning. A restore still writes back only attachment
payloads referenced by the restored `attachments` rows, and it refuses —
before touching the database — an archive whose restored rows reference a
payload the archive does not carry, as well as a destination path that leaves
the private disk root or passes through a symlink. Any archive carrying an
unsafe `files/` path is likewise refused before the database or disk is
touched. Manifest per-table row counts are also verified while the restore
validator streams the tables; a row removed from or added to a table document
without updating the manifest is refused before any write. Older manifests that
carry no per-table row counts are still accepted, with the count check skipped.

---

## 2. Off-host copy configuration

The local archive always stays in `storage/app/private/backup/scheduled/`.
Set an off-host destination with two environment variables (see
`config/backup.php`):

```ini
# Name of a filesystem disk configured in config/filesystems.php.
# Leave EMPTY for local-only backups.
BACKUP_OFFHOST_DISK=
# Directory/prefix inside that disk. Default: backups
BACKUP_OFFHOST_PATH=backups
```

The disk itself (S3-compatible object storage, or a custom disk mounted from
another host) is defined in `config/filesystems.php` and its credentials come
from the disk's own environment variables or secret store. Example for the
bundled `s3` disk — set these in the deployment's secret store, never in git:

```ini
AWS_ACCESS_KEY_ID=<from secret store>
AWS_SECRET_ACCESS_KEY=<from secret store>
AWS_DEFAULT_REGION=<region>
AWS_BUCKET=<bucket>
# then:
BACKUP_OFFHOST_DISK=s3
BACKUP_OFFHOST_PATH=h-dashboard/backups
```

Rules:

- Credentials belong only in environment variables / the secret store. Do not
  put keys, passwords, or tokens in `config/backup.php`, the repository, or the
  database.
- After changing `.env`, rebuild the cached config:
  `php artisan config:clear` (or `php artisan config:cache`).
- Every completed export (`backup:create`, manual full export, or a single
  table export) is copied automatically to
  `<BACKUP_OFFHOST_PATH>/<archive filename>` on `BACKUP_OFFHOST_DISK`.
- After the upload the copy is verified against the local archive: its
  destination size must match, and its checksum is compared where the disk
  supports checksumming. A size or checksum mismatch, or an unreadable
  destination, makes `backup:create` exit non-zero and records a failed
  `backup_runs` row; a manual download falls back to the local archive and
  logs the off-host warning. The next consecutive failures trigger the admin
  notification. Check `backup_runs`, the daily-rotated
  `storage/logs/laravel-YYYY-MM-DD.log` files and the backup page after
  deployment.
- Periodic manual spot checks remain useful: run `php artisan backup:create`,
  confirm the same archive name exists on the off-host disk, and compare its
  size/checksum.

---

## 3. Restore procedure (full archive)

A full restore replaces **all 37 registered tables** in one database
transaction. Attachment files are not transactional: they are written to the
private disk only after that transaction commits, and the restore refuses an
archive whose restored attachment rows reference a payload it does not carry or
whose destination path escapes through a symlink. Take a fresh backup and
confirm its off-host copy exists before starting.

1. Put the app in maintenance mode and stop queue workers:
   `php artisan down`; stop the queue services.
2. Optionally take a fresh full backup (`php artisan backup:create`) and note
   its archive name.
3. Open **Tools → Backup** as an admin, confirm the restore warning, and upload
   the full archive (or call `RestoreService::restoreArchive()` from an
   isolated operational path in a non-production test environment).
4. A full restore brings back:
   - every table row, including the Spatie `permissions` / `roles` pivots
     (roles and direct user permissions are restored and the permission cache
     is cleared immediately);
   - attachment files under the private `local` disk for every restored
     `attachments` row;
   - while API tokens and web sessions of pre-restore accounts are **revoked**
     and must be re-created by logging in again.
5. After the restore, verify:
   - `backup_runs`/logs show the restore succeeded, and errors are empty;
   - row counts look right (see the verification queries below);
   - roles and permissions are present and the admin account can reach the
     management pages;
   - an attachment in a ticket downloads successfully;
   - `php artisan up`, restart queue workers, then log in again with a fresh
     browser session.

A **per-table `users`** restore behaves differently: that file carries no
grant tables, so it revokes each pre-restore account's grants, tokens and web
sessions; assign roles/permissions again manually afterward. Restore a full
archive when roles/permissions must come back.

---

## 4. Restore drill (temporary database and path)

Run a restore drill periodically (at least after backup changes and before
go-live) against a **throwaway** database and storage root — never against the
production database or the live attachment directory.

A drill needs:

1. A full archive produced from a known dataset (including at least one user
   with a role/permission and one attachment).
2. A fresh PostgreSQL database for the drill, e.g.:

   ```bash
   createdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" h_dashboard_drill
   ```

3. A temporary storage path and application configuration pointing at the
   drill database:
   - `APP_ENV=testing` (or a staging app copy), `DB_DATABASE=h_dashboard_drill`,
     `FILESYSTEM_DISK=local` with a temporary `storage_path`, and an isolated
     copy of `storage/` so the drill cannot overwrite live attachments or
     backups.
4. Migrate the empty drill database:
   `php artisan migrate --force --no-interaction`.
5. Restore the archive into that environment (via the Backup page on the
   staging copy, or `RestoreService::restoreArchive($archivePath)` in the
   drill process). The restore must use the drill database and drill storage
   path only.
6. Verify against the drill environment:
   - every one of the 37 tables has the expected row count, e.g.:

     ```sql
     SELECT 'users' AS table_name, count(*) FROM users
     UNION ALL SELECT 'permissions', count(*) FROM permissions
     UNION ALL SELECT 'roles', count(*) FROM roles
     UNION ALL SELECT 'model_has_roles', count(*) FROM model_has_roles
     UNION ALL SELECT 'model_has_permissions', count(*) FROM model_has_permissions
     UNION ALL SELECT 'role_has_permissions', count(*) FROM role_has_permissions;
     ```

   - grants survived: the expected roles/permissions exist and the expected
     `model_has_roles` / `model_has_permissions` pairs are present;
   - an archived `files/attachments/...` entry has the same bytes/checksum as
     `<drill storage root>/app/private/attachments/...`;
   - a second restore of the same archive (or a restore after changing a row)
     still ends with the expected counts.
7. Clean up the drill database and temporary storage path:

   ```bash
   dropdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" --force h_dashboard_drill
   rm -rf "<temporary storage root>"
   ```

The automated regression is
`tests/Feature/BackupRestoreDrillTest.php`: it creates a temporary PostgreSQL
database, migrates it, restores a full archive into a separate temporary
storage root, and verifies all 37 table counts, Spatie grants and attachment
bytes. Run it with the focused backup tests (using the workspace `TMPDIR`):

```bash
TMPDIR="$PWD/storage/framework/testing/tmp" \
  composer test -- tests/Feature/BackupRestoreDrillTest.php tests/Feature/BackupCompletenessTest.php tests/Feature/BackupOffhostTest.php
```

Record the date, archive name, operator and result of each manual drill in the
operations log. A drill that cannot restore grants or attachment bytes is a
failed drill, even when the row counts match.
