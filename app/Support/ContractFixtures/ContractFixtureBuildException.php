<?php

namespace App\Support\ContractFixtures;

use RuntimeException;
use Throwable;

/**
 * A construction failure inside one isolated contract-fixture run.
 *
 * The message intentionally carries only the construction stage and the
 * underlying error text. Builders must never put credentials, tokens or raw
 * generated passwords into exceptions or manifests.
 */
class ContractFixtureBuildException extends RuntimeException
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
