<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * #2273 (audit #2266 F-02): a unit reparent would point a unit at itself or
 * one of its structural descendants, closing a `parent_id` cycle.
 *
 * Thrown from inside the locked transaction in `UnitReparentService`, so the
 * callers' own pre-flight checks are not the only guard against something
 * that committed in the meantime. Each surface maps this to its existing
 * user-facing message (Web toast / API 422).
 */
final class UnitCycleException extends RuntimeException
{
    public function __construct(
        public readonly int $unitId,
        public readonly int $parentId,
    ) {
        parent::__construct("Unit {$unitId} cannot be moved under descendant unit {$parentId}.");
    }
}
