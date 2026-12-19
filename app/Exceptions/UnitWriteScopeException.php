<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * #2384: a unit write passed the request-scoped pre-flight gates and then,
 * inside the locked transaction, lost the fresh database scope it needs.
 *
 * The scope is resolved under the hierarchy advisory lock, so a membership
 * change or an ancestor move that committed while this request waited is
 * seen before the write. Each surface maps the reason to the same refusal it
 * already returns on the pre-flight path (API 403 / Livewire toast); the
 * write never fails open with an empty scope.
 */
final class UnitWriteScopeException extends RuntimeException
{
    public const string TARGET = 'target';

    public const string PARENT = 'parent';

    public const string REGION = 'region';

    public const string ROOT = 'root';

    private function __construct(
        public readonly string $reason,
        public readonly ?int $subjectId,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function unit(int $unitId): self
    {
        return new self(self::TARGET, $unitId, "Unit {$unitId} is outside the caller's fresh scope.");
    }

    public static function parentUnit(int $parentId): self
    {
        return new self(self::PARENT, $parentId, "Parent unit {$parentId} is outside the caller's fresh scope.");
    }

    public static function region(?int $regionId): self
    {
        return new self(self::REGION, $regionId, 'Region '.($regionId ?? 'null').' is outside the caller\'s fresh scope.');
    }

    public static function root(): self
    {
        return new self(self::ROOT, null, 'Only an administrator can create or move a unit to the hierarchy root.');
    }

    public function apiMessage(): string
    {
        return match ($this->reason) {
            self::TARGET => 'Unit not accessible.',
            self::PARENT => 'Parent unit not accessible.',
            self::REGION => 'Region not accessible.',
            self::ROOT => 'Only an administrator can create or move a unit to the hierarchy root.',
            default => throw new \LogicException('Unknown unit write scope reason.'),
        };
    }
}
