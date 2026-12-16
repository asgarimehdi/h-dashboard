<?php

namespace App\Support\ContractFixtures;

use RuntimeException;
use Throwable;

/**
 * A cleanup failure scoped to one Run. Messages never include credentials or
 * raw manifest values that could leak secrets.
 */
final class ContractFixtureCleanupException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $runId,
        public readonly string $stage,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
