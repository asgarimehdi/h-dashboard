<?php

namespace App\Observers;

use App\Models\Hardware;
use App\Models\HardwareAudit;
use App\Support\ExcelCell;
use App\Support\HardwareAuditChange;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;

class HardwareAuditObserver
{
    /**
     * Check if audit logging should be suppressed.
     *
     * Supports both static flag (standard PHP-FPM) and request attributes
     * (Laravel Octane / long-running workers).
     */
    protected function shouldSuppress(): bool
    {
        return Hardware::$suppressAudit
            || request()->attributes->get('suppress_audit', false);
    }

    /**
     * Handle the Hardware "created" event.
     */
    public function created(Hardware $hardware): void
    {
        if ($this->shouldSuppress()) {
            return;
        }

        $fields = HardwareAuditChange::AUDITED_FIELDS;
        $changes = [];
        foreach ($fields as $field) {
            $value = $hardware->getAttribute($field);
            if ($value !== null && $value !== '') {
                $changes[] = [
                    'field' => $field,
                    'old' => '—',
                    'new' => $this->formatValueForDisplay($value),
                ];
            }
        }
        $this->recordAudit($hardware, 'created', $changes ?: null, $this->detectSource());
    }

    /**
     * Handle the Hardware "updated" event.
     *
     * `updated` fires from `performUpdate()` after the UPDATE has succeeded and
     * before `syncOriginal()`, so `getChanges()` holds this save's attributes
     * and `getOriginal()` still holds the previous values. Using `updating`
     * wrote the audit row before the UPDATE, leaving a phantom row whenever the
     * save was aborted or failed.
     *
     * Known trade-off (R1): if the audit INSERT itself fails after a successful
     * UPDATE, the data change persists without an audit row. Fixing that needs
     * a transaction at every call site — out of scope for #1279.
     */
    public function updated(Hardware $hardware): void
    {
        if ($this->shouldSuppress()) {
            return;
        }

        $changes = $this->getChangedFields($hardware);

        if (! empty($changes)) {
            $this->recordAudit($hardware, 'updated', $changes, $this->detectSource());
        }
    }

    /**
     * Handle the Hardware "deleted" event.
     *
     * `deleted` fires from `performDeleteOnModel()` after the DELETE has
     * succeeded. Using `deleting` wrote the audit row before the DELETE,
     * leaving a phantom row whenever the delete was aborted or failed.
     *
     * Known trade-off (R1): if the audit INSERT itself fails after a
     * successful DELETE, the hardware is gone without an audit row. Fixing
     * that needs a transaction at every call site — out of scope for #1345.
     */
    public function deleted(Hardware $hardware): void
    {
        if ($this->shouldSuppress()) {
            return;
        }

        $hardwareId = $hardware->id;
        // #2473: the deletion row is the final-state snapshot restore and
        // trash resolve from (final value in `old`, DELETED_VALUE in `new`).
        $this->recordAudit(
            $hardware,
            'deleted',
            HardwareAuditChange::deletionSnapshot($hardware),
            $this->detectSource(),
            $hardwareId
        );
    }

    /**
     * Handle the Hardware "forceDeleted" event.
     */
    public function forceDeleted(Hardware $hardware): void
    {
        if ($this->shouldSuppress()) {
            return;
        }

        // #2473: keep the final snapshot for history completeness; the
        // resolver rejects restore (422) and hides it from the trash.
        $this->recordAudit(
            $hardware,
            'force_deleted',
            HardwareAuditChange::deletionSnapshot($hardware),
            $this->detectSource()
        );
    }

    /**
     * Record a bulk operation audit entry (bulk_mark / bulk_delete).
     * Used by the API controller for bulk actions so each affected
     * hardware record gets its own audit row.
     */
    public function recordBulkAudit(Hardware $hardware, string $action, ?array $changes): void
    {
        $this->recordAudit($hardware, $action, $changes, 'bulk');
    }

    /**
     * Record a rollback audit entry (creates a new audit row for traceability).
     */
    public function recordRollbackAudit(Hardware $hardware, array $rollbackChanges, ?int $userId = null): void
    {
        HardwareAudit::create([
            'hardware_id' => $hardware->id,
            'user_id' => $userId ?? Auth::id(),
            'action' => 'rollback',
            'changes' => $this->sanitizeChanges($rollbackChanges),
            'source' => $this->detectSource(),
            'ip_address' => request()->ip(),
            // #886 (CWE-1236): user_agent is attacker-controlled; neutralise
            // '='-leading values at the source so the payload never persists.
            'user_agent' => ExcelCell::escape(request()->userAgent()),
        ]);
    }

    /**
     * Resolve the current route in a way PHPStan treats as nullable regardless
     * of the framework's (overly certain) inference for request()->route().
     */
    protected function currentRoute(): ?Route
    {
        return request()->route();
    }

    protected function detectSource(): string
    {
        $route = $this->currentRoute();

        if ($route instanceof Route && $route->getName() === 'hardware.import') {
            return 'import';
        }

        if ($route instanceof Route && str_starts_with($route->uri(), 'api/')) {
            return 'api';
        }

        return 'web';
    }

    /**
     * Record an audit entry for the hardware.
     */
    protected function recordAudit(Hardware $hardware, string $action, ?array $changes, string $source, ?int $hardwareId = null): void
    {
        $user = Auth::user();
        $request = request();

        HardwareAudit::create([
            'hardware_id' => $hardwareId ?? $hardware->id,
            'user_id' => $user?->id,
            'action' => $action,
            'changes' => $this->sanitizeChanges($changes),
            'source' => $source,
            'ip_address' => $request->ip(),
            // #886 (CWE-1236): see recordRollbackAudit.
            'user_agent' => ExcelCell::escape($request->userAgent()),
        ]);
    }

    /**
     * Neutralise formula-injection payloads in stored change values (#886,
     * CWE-1236) so a later export serves text, not a live formula.
     *
     * @param  array<int, mixed>|null  $changes
     * @return array<int, mixed>|null
     */
    protected function sanitizeChanges(?array $changes): ?array
    {
        if ($changes === null) {
            return null;
        }

        return array_map(
            fn ($entry) => is_array($entry)
                ? array_map(
                    fn ($value) => is_string($value) ? ExcelCell::escape($value) : $value,
                    $entry
                )
                : $entry,
            $changes
        );
    }

    /**
     * Get changed fields with old and new values.
     */
    protected function getChangedFields(Hardware $hardware): array
    {
        $dirty = $hardware->getChanges();
        $original = $hardware->getOriginal();

        $changes = [];

        foreach ($dirty as $field => $newValue) {
            // Ignore auto-managed timestamp fields
            if (in_array($field, ['updated_at', 'created_at'], true)) {
                continue;
            }

            // Use array_key_exists so null→value transitions are captured
            $oldValue = array_key_exists($field, $original) ? $original[$field] : null;

            // Normalize values for comparison
            $normalizedOld = $this->normalizeValue($oldValue);
            $normalizedNew = $this->normalizeValue($newValue);

            if ($normalizedOld !== $normalizedNew) {
                $changes[] = [
                    'field' => $field,
                    'old' => $this->formatValueForDisplay($oldValue),
                    'new' => $this->formatValueForDisplay($newValue),
                ];
            }
        }

        return $changes;
    }

    /**
     * Normalize a value for comparison.
     */
    protected function normalizeValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) $value;
    }

    /**
     * Format a value for display in the changes log.
     *
     * Delegates to {@see HardwareAuditChange} so `created` and the `bulk_delete`
     * snapshot render a value identically (#927).
     */
    protected function formatValueForDisplay(mixed $value): string
    {
        return HardwareAuditChange::formatValueForDisplay($value);
    }
}
