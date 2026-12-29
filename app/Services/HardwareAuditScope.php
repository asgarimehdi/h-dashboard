<?php

namespace App\Services;

use App\Models\HardwareAudit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Organizational scope resolution for the hardware audit trail.
 *
 * Shared by the API (HardwareAuditController) and the Livewire
 * hardware.index component (HardwareIndexHelpers) so both paths resolve
 * scope — and deny — through exactly one implementation:
 *
 *   live hardware n_code → FINAL n_code resolved from the audit chain → persons.u_id
 *
 * #2473: for a deleted hardware row the owning n_code is the FINAL owner at
 * deletion time (or reconstructed from the legacy audit chain), not the
 * creation snapshot. The final state comes from HardwareRestoreResolver so
 * restore, trash and scope cannot drift.
 *
 * Deny by default: when the owning unit cannot be proven (no n_code, or a
 * person that no longer exists) the audit is reported as out of scope.
 */
class HardwareAuditScope
{
    /**
     * Unit that owns the hardware an audit refers to, null when unprovable.
     */
    public function unitIdForAudit(HardwareAudit $audit): ?int
    {
        return $this->unitIdsForAudits([$audit])[$audit->id] ?? null;
    }

    /**
     * Is this audit's hardware inside the caller's accessible units?
     *
     * @param  array<int>  $accessibleIds
     */
    public function isAccessible(HardwareAudit $audit, array $accessibleIds): bool
    {
        $unitId = $this->unitIdForAudit($audit);

        return $unitId !== null && in_array($unitId, $accessibleIds, true);
    }

    /**
     * Batch variant — audit id => owning unit id (null when unprovable).
     *
     * Resolves every audit in at most one live-hardware query, one audit-chain
     * query (only when a hardware row is gone) and one persons query, so a
     * long trash list never falls into a per-row N+1.
     *
     * @param  iterable<HardwareAudit>  $audits
     * @return array<int, int|null>
     */
    public function unitIdsForAudits(iterable $audits): array
    {
        $audits = collect($audits)->values();

        if ($audits->isEmpty()) {
            return [];
        }

        // 1. n_code: the live row when it still exists, otherwise the FINAL
        //    state resolved from the audit chain (deletion snapshot or legacy
        //    reconstruction).
        $hardwareIds = $audits->pluck('hardware_id')->unique()->values()->all();
        /** @var Collection<int, string|null> $liveNCodes */
        $liveNCodes = DB::table('hardwares')->whereIn('id', $hardwareIds)->pluck('n_code', 'id');

        // A live row always wins, even with a null n_code — existence is
        // checked by key presence, not by a null value fallback.
        /** @var Collection<int, HardwareAudit> $deletedAudits */
        $deletedAudits = $audits
            ->filter(fn (HardwareAudit $audit): bool => ! $liveNCodes->has($audit->hardware_id))
            ->values();

        $resolutions = $deletedAudits->isEmpty()
            ? []
            : app(HardwareRestoreResolver::class)->resolveMany($deletedAudits);

        $nCodes = [];
        foreach ($audits as $audit) {
            $nCodes[$audit->id] = $liveNCodes->has($audit->hardware_id)
                ? $liveNCodes->get($audit->hardware_id)
                : ($resolutions[$audit->id]['n_code'] ?? null);
        }

        return $this->unitIdsForResolvedNCodes($nCodes);
    }

    /**
     * Map already-resolved final n_codes to their persons' CURRENT unit.
     *
     * @param  array<int, string|null>  $nCodesByAuditId
     * @return array<int, int|null>
     */
    public function unitIdsForResolvedNCodes(array $nCodesByAuditId): array
    {
        // 2. n_code → person's unit. A missing person means unprovable.
        $distinct = collect($nCodesByAuditId)
            ->filter(fn ($nCode): bool => is_string($nCode)
                && $nCode !== ''
                && $nCode !== '—')
            ->unique()
            ->values()
            ->all();

        /** @var Collection<string, int|string|null> $unitByNCode */
        $unitByNCode = $distinct === []
            ? collect()
            : DB::table('persons')->whereIn('n_code', $distinct)->pluck('u_id', 'n_code');

        $result = [];
        foreach ($nCodesByAuditId as $auditId => $nCode) {
            $unitId = $nCode === null ? null : $unitByNCode->get($nCode);
            $result[$auditId] = $unitId === null ? null : (int) $unitId;
        }

        return $result;
    }

    /**
     * Unit for a single FINAL n_code (restore path), resolved live from
     * `persons.u_id`. Deny by default.
     */
    public function unitIdForFinalNCode(?string $nCode): ?int
    {
        if ($nCode === null || $nCode === '' || $nCode === '—') {
            return null;
        }

        $unitId = DB::table('persons')->where('n_code', $nCode)->value('u_id');

        return $unitId === null ? null : (int) $unitId;
    }
}
