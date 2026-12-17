<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * #2274: the person row a hardware write depends on was missing, deleted, or
 * moved out of the caller's organizational scope while the write waited on the
 * row lock. Callers translate the reason into their surface's error response.
 */
final class HardwareWriteException extends RuntimeException
{
    public const HARDWARE_MISSING = 'hardware_missing';

    public const PERSON_MISSING = 'person_missing';

    public const PERSON_OUT_OF_SCOPE = 'person_out_of_scope';

    public function __construct(
        public readonly string $reason,
        public readonly bool $forCurrentPerson = false,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $reason);
    }

    public static function hardwareMissing(): self
    {
        return new self(self::HARDWARE_MISSING, false, 'Hardware record no longer exists.');
    }

    public static function personMissing(bool $forCurrentPerson = false): self
    {
        return new self(self::PERSON_MISSING, $forCurrentPerson, 'Person no longer exists.');
    }

    public static function personOutOfScope(bool $forCurrentPerson = false): self
    {
        return new self(self::PERSON_OUT_OF_SCOPE, $forCurrentPerson, 'Person is outside the accessible scope.');
    }
}
