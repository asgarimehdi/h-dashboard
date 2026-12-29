<?php

namespace App\Services;

use App\Models\HardwareAudit;
use App\Support\HardwareAuditChange;
use Illuminate\Support\Collection;

/**
 * Resolves the FINAL state of a deleted hardware record for the #2473 restore
 * and trash paths.
 *
 * The restore endpoint still anchors on the `created` audit id, but the owner,
 * scope and field values must be the state at the moment the record was
 * deleted (or reconstructed from the audit chain for legacy rows without a
 * deletion snapshot). The resolver is shared by the API restore, the Livewire
 * trash list/restore and HardwareAuditScope so all three paths agree.
 *
 * Deleting snapshots (`deleted`, `bulk_delete`, `force_deleted`) store the
 * final value in `old` and `HardwareAuditChange::DELETED_VALUE` in `new`;
 * mutating rows (`created`, `updated`, `rollback`, `bulk_mark`) store the
 * resulting value in `new`. That direction difference is handled explicitly
 * here and never guessed.
 */
final class HardwareRestoreResolver
{
    public const STATUS_OK = 'ok';

    public const STATUS_STALE = 'stale';

    public const STATUS_FORCE_DELETED = 'force_deleted';

    public const STATUS_CORRUPT = 'corrupt';

    public const STALE_MESSAGE = 'This "created" audit is stale: a newer creation exists for this hardware.';

    public const FORCE_DELETED_MESSAGE = 'This hardware was permanently deleted and cannot be restored.';

    public const CORRUPT_MESSAGE = 'The audit history for this hardware is incomplete or corrupted and cannot be restored.';

    /** @var list<string> */
    private const DELETION_ACTIONS = ['deleted', 'bulk_delete', 'force_deleted'];

    /** @var list<string> */
    private const MUTATING_ACTIONS = ['updated', 'rollback', 'bulk_mark'];

    /**
     * Resolve one audit's final hardware state.
     *
     * @return array{status: string, message: ?string, fields: array<string, mixed>, changes: list<array{field: string, old: string, new: string}>, n_code: ?string, latest_created_id: int}
     */
    public function resolve(HardwareAudit $audit): array
    {
        return $this->resolveMany([$audit])[$audit->id] ?? $this->emptyResult($audit);
    }

    /**
     * Batch form used by the trash scan and scope resolution.
     *
     * @param  iterable<HardwareAudit>  $audits
     * @return array<int, array{status: string, message: ?string, fields: array<string, mixed>, changes: list<array{field: string, old: string, new: string}>, n_code: ?string, latest_created_id: int}>
     */
    public function resolveMany(iterable $audits): array
    {
        $inputs = collect($audits)->values();

        if ($inputs->isEmpty()) {
            return [];
        }

        $hardwareIds = $inputs->pluck('hardware_id')->unique()->values()->all();

        /** @var Collection<string|int, Collection<int, HardwareAudit>> $byHardware */
        $byHardware = HardwareAudit::query()
            ->whereIn('hardware_id', $hardwareIds)
            ->orderBy('id')
            ->get(['id', 'hardware_id', 'action', 'changes'])
            ->groupBy('hardware_id');

        $results = [];

        foreach ($inputs as $input) {
            /** @var Collection<int, HardwareAudit> $chain */
            $chain = $byHardware->get($input->hardware_id, collect())->values();

            if (! $chain->contains(fn (HardwareAudit $row): bool => (int) $row->id === (int) $input->id)) {
                $chain = $chain->push($input)->sortBy('id')->values();
            }

            $results[$input->id] = $this->resolveChain($input, $chain);
        }

        return $results;
    }

    /**
     * @param  Collection<int, HardwareAudit>  $chain
     * @return array{status: string, message: ?string, fields: array<string, mixed>, changes: list<array{field: string, old: string, new: string}>, n_code: ?string, latest_created_id: int}
     */
    private function resolveChain(HardwareAudit $input, Collection $chain): array
    {
        $chain = $chain->sortBy('id')->values();

        /** @var Collection<int, HardwareAudit> $createdRows */
        $createdRows = $chain
            ->filter(fn (HardwareAudit $row): bool => $row->action === 'created')
            ->values();

        /** @var HardwareAudit|null $latestCreated */
        $latestCreated = $createdRows->last();
        if (! $latestCreated instanceof HardwareAudit && $input->action === 'created') {
            $latestCreated = $input;
        }

        $latestCreatedId = $latestCreated instanceof HardwareAudit
            ? (int) $latestCreated->id
            : (int) $input->id;

        $effectiveCreated = $latestCreated ?? $input;
        $effectiveBaseId = (int) $effectiveCreated->id;

        // The given `created` audit is stale whenever a newer creation exists
        // for the same hardware (restore + delete cycle). The current cycle is
        // always anchored on the newest creation.
        $stale = $input->action === 'created'
            && (int) $input->id !== $latestCreatedId;

        /** @var HardwareAudit|null $lastDeletion */
        $lastDeletion = $chain
            ->filter(fn (HardwareAudit $row): bool => (int) $row->id > $effectiveBaseId
                && in_array($row->action, self::DELETION_ACTIONS, true))
            ->last();
        if (! $lastDeletion instanceof HardwareAudit) {
            $lastDeletion = null;
        }

        $fields = [];
        $nCode = null;
        $error = null;

        $snapshot = $lastDeletion?->getAttribute('changes');

        if (is_array($snapshot)
            && $snapshot !== []
            && HardwareAuditChange::isDiffList($snapshot)) {
            $this->applyDeletionSnapshot($snapshot, $fields, $nCode, $error);
        } else {
            $this->applyLegacyChain($effectiveCreated, $effectiveBaseId, $lastDeletion, $chain, $fields, $nCode, $error);
        }

        $status = self::STATUS_OK;
        $message = null;

        if ($error !== null) {
            $status = self::STATUS_CORRUPT;
            $message = $error;
        } elseif ($stale) {
            $status = self::STATUS_STALE;
            $message = self::STALE_MESSAGE;
        } elseif ($lastDeletion instanceof HardwareAudit && $lastDeletion->action === 'force_deleted') {
            $status = self::STATUS_FORCE_DELETED;
            $message = self::FORCE_DELETED_MESSAGE;
        }

        return [
            'status' => $status,
            'message' => $message,
            'fields' => $fields,
            'changes' => $this->displayChanges($fields),
            'n_code' => $nCode,
            'latest_created_id' => $latestCreatedId,
        ];
    }

    /**
     * Legacy rows (no deletion snapshot) rebuild the final state from the
     * newest `created` audit plus every mutating audit before the deletion.
     *
     * @param  Collection<int, HardwareAudit>  $chain
     * @param  array<string, mixed>  $fields
     */
    private function applyLegacyChain(
        HardwareAudit $baseAudit,
        int $baseId,
        ?HardwareAudit $lastDeletion,
        Collection $chain,
        array &$fields,
        ?string &$nCode,
        ?string &$error,
    ): void {
        $this->applyChanges($baseAudit, $fields, $nCode, $error);

        foreach ($chain as $row) {
            if ((int) $row->id <= $baseId) {
                continue;
            }

            if ($lastDeletion instanceof HardwareAudit && (int) $row->id >= $lastDeletion->id) {
                break;
            }

            if (! in_array($row->action, self::MUTATING_ACTIONS, true)) {
                continue;
            }

            $this->applyChanges($row, $fields, $nCode, $error);
        }
    }

    /**
     * Deletion snapshots keep the final value in `old`; `new` is the
     * DELETED_VALUE sentinel. Never read `new` here.
     *
     * @param  array<int|string, mixed>  $snapshot
     * @param  array<string, mixed>  $fields
     */
    private function applyDeletionSnapshot(array $snapshot, array &$fields, ?string &$nCode, ?string &$error): void
    {
        foreach ($snapshot as $entry) {
            if (! is_array($entry)
                || ! isset($entry['field'])
                || ! is_string($entry['field'])
                || $entry['field'] === ''
                || ! array_key_exists('old', $entry)
                || ! array_key_exists('new', $entry)
                || $entry['new'] !== HardwareAuditChange::DELETED_VALUE) {
                $error ??= self::CORRUPT_MESSAGE;

                continue;
            }

            $field = $entry['field'];

            if (! in_array($field, HardwareAuditChange::AUDITED_FIELDS, true)) {
                continue;
            }

            $raw = $entry['old'];
            $parsed = HardwareAuditChange::parseStoredValue($raw, $field);

            if (! HardwareAuditChange::valueFitsField($field, $parsed)) {
                $error ??= "The stored value for field '{$field}' cannot be restored.";

                continue;
            }

            $fields[$field] = $parsed;

            if ($field === 'n_code') {
                $nCode = self::provenNCode($raw, $parsed);
            }
        }
    }

    /**
     * Legacy rows (no deletion snapshot) apply each audit's `new` values in id
     * order with the field-aware parser (#2380).
     *
     * @param  array<string, mixed>  $fields
     */
    private function applyChanges(HardwareAudit $audit, array &$fields, ?string &$nCode, ?string &$error): void
    {
        $changes = $audit->getAttribute('changes');

        if ($changes === null || $changes === []) {
            return;
        }

        if (! is_array($changes) || ! HardwareAuditChange::isDiffList($changes)) {
            $error ??= self::CORRUPT_MESSAGE;

            return;
        }

        foreach ($changes as $entry) {
            if (! is_array($entry)
                || ! isset($entry['field'])
                || ! is_string($entry['field'])
                || $entry['field'] === ''
                || ! array_key_exists('new', $entry)) {
                $error ??= self::CORRUPT_MESSAGE;

                continue;
            }

            $field = $entry['field'];

            if (! in_array($field, HardwareAuditChange::AUDITED_FIELDS, true)) {
                continue;
            }

            $raw = $entry['new'];
            $parsed = HardwareAuditChange::parseStoredValue($raw, $field);

            if (! HardwareAuditChange::valueFitsField($field, $parsed)) {
                $error ??= "The stored value for field '{$field}' cannot be restored.";

                continue;
            }

            $fields[$field] = $parsed;

            if ($field === 'n_code') {
                $nCode = self::provenNCode($raw, $parsed);
            }
        }
    }

    /**
     * Deny by default: only a non-empty string n_code proves ownership.
     */
    private static function provenNCode(mixed $raw, mixed $parsed): ?string
    {
        if (! is_string($raw) || ! is_string($parsed)) {
            return null;
        }

        if ($parsed === '' || $parsed === HardwareAuditChange::NO_VALUE || $parsed === HardwareAuditChange::DELETED_VALUE) {
            return null;
        }

        return $parsed;
    }

    /**
     * Display shape used by the trash modal: final values in `new`, mirroring
     * the created-audit snapshot shape the modal already renders.
     *
     * @param  array<string, mixed>  $fields
     * @return list<array{field: string, old: string, new: string}>
     */
    private function displayChanges(array $fields): array
    {
        $changes = [];

        foreach (HardwareAuditChange::AUDITED_FIELDS as $field) {
            if (! array_key_exists($field, $fields)) {
                continue;
            }

            $value = $fields[$field];

            if ($value === null || $value === '') {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'old' => HardwareAuditChange::NO_VALUE,
                'new' => HardwareAuditChange::formatValueForDisplay($value),
            ];
        }

        return $changes;
    }

    /**
     * @return array{status: string, message: ?string, fields: array<string, mixed>, changes: list<array{field: string, old: string, new: string}>, n_code: ?string, latest_created_id: int}
     */
    private function emptyResult(HardwareAudit $audit): array
    {
        return [
            'status' => self::STATUS_CORRUPT,
            'message' => self::CORRUPT_MESSAGE,
            'fields' => [],
            'changes' => [],
            'n_code' => null,
            'latest_created_id' => (int) $audit->id,
        ];
    }
}
