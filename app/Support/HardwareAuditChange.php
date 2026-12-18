<?php

namespace App\Support;

use App\Models\Hardware;
use Carbon\Carbon;

/**
 * The `hardware_audits.changes` contract (#927).
 *
 * The column is documented as a **field-level diff list**, `[{field, old, new}]`
 * (see the `create_hardware_audits_table` migration), and that is the shape the
 * observer's `created` / `updated` writers and the API's `bulk_mark` all emit.
 * Four independent readers assume it: the audit export, the Livewire audit
 * modal, the rollback/restore loops, and the `?field=` filter.
 *
 * `HardwareController::bulkDelete()` was the single writer that did not — it
 * handed `$hw->getAttributes()` (a column => value **map**) to
 * `batchInsertAudits()`, so those rows decoded to an assoc array. The export
 * then interpolated `$c['field']` on a string and threw a `TypeError` out of the
 * row mapper, taking the whole export stream with it.
 *
 * This class owns both halves of the fix:
 *
 *  - **Write** — {@see self::deletionSnapshot()} builds the documented shape for
 *   `bulk_delete`, reusing {@see self::AUDITED_FIELDS} so `created` and
 *   `bulk_delete` agree on which fields are audit-worthy, and
 *   {@see self::toDiffList()} coerces anything else a future bulk writer might
 *   hand over instead of letting it reach the column as an object.
 *  - **Read** — {@see self::lines()} renders *any* stored payload, so a row that
 *   predates the fix (or was written by raw SQL) degrades to a readable
 *   one-liner instead of a 500 or a blank panel.
 */
final class HardwareAuditChange
{
    /**
     * The attributes worth auditing on a device.
     *
     * Shared by the observer's `created` writer and the `bulk_delete` snapshot;
     * `id` / timestamps are deliberately absent.
     *
     * @var list<string>
     */
    public const AUDITED_FIELDS = [
        'n_code', 'pc_name', 'type', 'os', 'cpu', 'ram', 'hdd', 'net_type',
        'switch', 'port', 'vlan', 'motherboard', 'comments',
        'ip_valid', 'ip_local', 'mac', 'shutdown', 'mark', 'clean_at',
    ];

    /**
     * The value written into `new` for a device that is about to disappear.
     */
    public const DELETED_VALUE = 'deleted';

    /**
     * Placeholder for "there is nothing on the other side", matching the
     * `created` writer's use of '—' for `old`.
     */
    public const NO_VALUE = '—';

    /**
     * Build the diff list for a device that is about to be deleted: every
     * audited field that actually holds a value, as `{field, old, new}`.
     *
     * @return list<array{field: string, old: string, new: string}>
     */
    public static function deletionSnapshot(Hardware $hardware): array
    {
        $changes = [];

        foreach (self::AUDITED_FIELDS as $field) {
            $value = $hardware->getAttribute($field);

            if ($value !== null && $value !== '') {
                $changes[] = [
                    'field' => $field,
                    'old' => self::formatValueForDisplay($value),
                    'new' => self::DELETED_VALUE,
                ];
            }
        }

        return $changes;
    }

    /**
     * Coerce a payload on its way into the column into the documented diff list.
     *
     * `HardwareAudit::insert()` bypasses casts, so this is the only place a
     * guard can actually bite — a cast would never see a raw bulk insert. The
     * conversion is deliberately lossless rather than a rejection: a malformed
     * audit payload must never be the reason a bulk delete fails.
     *
     * @return list<array{field: string, old: mixed, new: mixed}>|null
     */
    public static function toDiffList(mixed $changes): ?array
    {
        if ($changes === null) {
            return null;
        }

        if (! is_array($changes)) {
            $changes = [$changes];
        }

        if (self::isDiffList($changes)) {
            return array_values($changes);
        }

        // Not a diff list: treat every key as a field whose value is present.
        // Array keys are `string|int` because PHP folds numeric strings to ints.
        return array_map(
            fn (string|int $field, mixed $value): array => [
                'field' => (string) $field,
                'old' => $value,
                'new' => self::NO_VALUE,
            ],
            array_keys($changes),
            $changes
        );
    }

    /**
     * Does this payload carry renderable field-level diffs?
     */
    public static function isDiffList(mixed $changes): bool
    {
        if (! is_array($changes) || $changes === [] || ! array_is_list($changes)) {
            return false;
        }

        foreach ($changes as $entry) {
            if (! is_array($entry) || ! array_key_exists('field', $entry)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Render any stored payload as one readable string per field.
     *
     * Diff entries become `field: old → new`; a legacy attribute map becomes
     * `field: value`; a list of scalars is rendered as-is. Returns `[]` when
     * there is nothing to show, so both readers collapse "empty" to the same
     * empty cell.
     *
     * @return list<string>
     */
    public static function lines(mixed $changes): array
    {
        if (! is_array($changes) || $changes === []) {
            return [];
        }

        if (self::isDiffList($changes)) {
            return array_map(
                fn (array $entry): string => sprintf(
                    '%s: %s → %s',
                    $entry['field'],
                    self::renderValue($entry['old'] ?? self::NO_VALUE),
                    self::renderValue($entry['new'] ?? self::NO_VALUE)
                ),
                $changes
            );
        }

        // A bare list has no meaningful keys, so only the values are worth showing.
        if (array_is_list($changes)) {
            return array_map(
                fn (mixed $value): string => is_scalar($value) ? (string) $value : self::formatValueForDisplay($value),
                $changes
            );
        }

        return array_map(
            fn (string|int $field, mixed $value): string => "{$field}: ".self::formatValueForDisplay($value),
            array_keys($changes),
            $changes
        );
    }

    /**
     * Format a value for display in the changes log.
     */
    public static function formatValueForDisplay(mixed $value): string
    {
        if ($value === null) {
            return self::NO_VALUE;
        }
        if (is_bool($value)) {
            return $value ? 'بله' : 'خیر';
        }
        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }

    /**
     * Canonical form of a value as it is **stored** in a `changes` entry.
     *
     * Observer rows store `ExcelCell::escape(formatValueForDisplay($value))`
     * (#927 + #886/#1194), while `HardwareController::bulkMark()` stores the raw
     * boolean. The currency guard (#1669) compares the current attribute to a
     * row's `new` value, so both sides go through this one form — `escape()` is
     * idempotent on an already-escaped string, so a stored value round-trips to
     * itself.
     */
    public static function storedForm(mixed $value): string
    {
        return (string) ExcelCell::escape(self::formatValueForDisplay($value));
    }

    /**
     * Field-aware inverse of {@see self::formatValueForDisplay()} for
     * restore/rollback (#2380).
     *
     * The old parser ignored the destination field, so it mapped the display
     * sentinels for every field: `'—'` → null (500 on NOT NULL `pc_name`),
     * `'بله'`/`'خیر'` → bool wrong for string columns, JSON-looking strings
     * → array, and `(int)` on `ram`/`vlan`/`port` silently rewrote `'016'`
     * and `'1e3'`. Only the model's actual casts can disambiguate a stored
     * display value from a literal string with the same spelling.
     */
    public static function parseStoredValue(mixed $displayValue, string $field): mixed
    {
        // #2181: bulk-mark writers store the raw boolean in `changes`, while
        // the observer/import writers store escaped display strings. Take the
        // bool before the string path coerces `false` to ''.
        if (is_bool($displayValue)) {
            return $displayValue;
        }
        if ($displayValue === null) {
            return null;
        }
        if (! is_string($displayValue)) {
            return is_scalar($displayValue) ? (string) $displayValue : $displayValue;
        }

        // #1748: undo ExcelCell::escape() before any interpretation so the
        // column gets the value that was stored, not the export-safe form.
        $value = ExcelCell::unescape($displayValue);
        $cast = self::fieldCast($field);

        if ($cast === 'boolean' || $cast === 'bool') {
            return match ($value) {
                'بله' => true,
                'خیر' => false,
                default => $value,
            };
        }

        // Legacy nullable-field behaviour: the observer writes '—' for null,
        // and a nullable string/date field has no way to distinguish that
        // from the literal string '—'. Keep interpreting it as null for
        // nullable fields only; required fields (`pc_name`, `n_code`) keep
        // the literal value. A non-nullable cast stays verbatim as well.
        if ($value === self::NO_VALUE && self::fieldIsNullable($field)) {
            return null;
        }

        // Strings and date strings stay verbatim; the model cast parses dates.
        return $value;
    }

    /**
     * Does a parsed restore value fit the field's column cast?
     *
     * Mirrors the web trait's second-line `valueRoundTrips()` defence so an
     * unparseable date is refused with a 422 instead of failing in the query.
     */
    public static function valueFitsField(string $field, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        $cast = self::fieldCast($field);

        if ($cast === 'boolean' || $cast === 'bool') {
            return is_bool($value) || is_numeric($value);
        }

        if (self::isDateCast($cast)) {
            if (! is_string($value) && ! is_numeric($value)) {
                return false;
            }

            try {
                Carbon::parse((string) $value);

                return true;
            } catch (\Throwable) {
                return false;
            }
        }

        return is_scalar($value);
    }

    /**
     * Typed currency check (#1669): does the locked column still hold the
     * value recorded in the audit row's `new`?
     *
     * Both sides used to run through `storedForm()`, where null and the
     * literal '—' (and true vs 'بله') shared one string. Compare the parsed
     * new value against the current attribute by field type instead: bool to
     * bool, null to null, string to string, and dates as Y-m-d.
     */
    public static function storedValueMatches(mixed $current, mixed $storedNew, string $field): bool
    {
        $parsed = self::parseStoredValue($storedNew, $field);
        $cast = self::fieldCast($field);

        if ($cast === 'boolean' || $cast === 'bool') {
            if ($current === null || $parsed === null) {
                return $current === $parsed;
            }

            $currentBool = is_bool($current) ? $current : (is_numeric($current) ? (bool) $current : null);
            $parsedBool = is_bool($parsed) ? $parsed : (is_numeric($parsed) ? (bool) $parsed : null);

            return $currentBool !== null && $parsedBool !== null && $currentBool === $parsedBool;
        }

        if (self::isDateCast($cast)) {
            if ($parsed === null) {
                return $current === null;
            }
            if ($current === null) {
                return false;
            }

            try {
                return Carbon::parse((string) $current)->format('Y-m-d')
                    === Carbon::parse((string) $parsed)->format('Y-m-d');
            } catch (\Throwable) {
                return false;
            }
        }

        if ($current === null || $parsed === null) {
            return $current === $parsed;
        }

        return (is_string($current) || is_numeric($current))
            && (is_string($parsed) || is_numeric($parsed))
            && (string) $current === (string) $parsed;
    }

    /**
     * Resolve a field's Eloquent cast from the model (single source of truth).
     */
    private static function fieldCast(string $field): ?string
    {
        $cast = (new Hardware)->getCasts()[$field] ?? null;

        return is_string($cast) ? $cast : null;
    }

    private static function isDateCast(?string $cast): bool
    {
        return in_array($cast, ['date', 'datetime', 'immutable_date', 'immutable_datetime'], true);
    }

    /**
     * Nullability comes from the shared write rules (the same source the
     * schema mirrors), so required strings such as pc_name are not treated
     * as nullable.
     */
    private static function fieldIsNullable(string $field): bool
    {
        $rule = HardwareRules::webRules([])[$field] ?? null;

        return is_string($rule) && in_array('nullable', explode('|', $rule), true);
    }

    /**
     * Interpolate an already-stored diff value without changing how it reads.
     *
     * Scalars render exactly as string interpolation has always rendered them
     * (`false` → '', `true` → '1'), which is what the audit rows in production
     * already contain. Anything else goes through the display formatter so a
     * nested array cannot throw out of the reader.
     */
    private static function renderValue(mixed $value): string
    {
        return $value === null || is_scalar($value)
            ? (string) $value
            : self::formatValueForDisplay($value);
    }
}
