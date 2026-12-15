<?php

namespace App\Support\ContractFixtures;

use RuntimeException;

/**
 * Cleanup stopped before any DELETE because out-of-run rows reference fixture
 * resources or deletion would harm data outside this Run.
 */
final class ContractFixtureCleanupBlockedException extends RuntimeException {}
