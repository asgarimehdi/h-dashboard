<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * #2345: a reparent named a parent unit that was deleted between the
 * caller's pre-flight validation and the locked transaction in
 * `UnitReparentService`. Thrown from inside the lock so the write fails with
 * a clean 422/toast instead of an unhandled foreign-key 500.
 */
final class UnitParentMissingException extends RuntimeException
{
    public function __construct(
        public readonly ?int $unitId,
        public readonly int $parentId,
    ) {
        $subject = $unitId === null ? 'New unit' : "Unit {$unitId}";

        parent::__construct("{$subject} cannot be moved under missing parent unit {$parentId}.");
    }
}
