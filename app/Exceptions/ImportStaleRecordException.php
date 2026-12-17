<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Issue #2311: an import confirm was refused because at least one record the
 * preview diff was computed against has changed in the meantime. The whole
 * sheet is rejected before any write so a stale diff can never overwrite a
 * concurrent edit (or write an audit row derived from it).
 */
class ImportStaleRecordException extends RuntimeException {}
