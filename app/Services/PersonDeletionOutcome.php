<?php

namespace App\Services;

/**
 * #2274: result of the locked person-delete write path. Callers own their
 * response language (Persian toast vs JSON) and map each blocker to it, exactly
 * as `UnitDeletionImpact` does for unit deletes.
 */
enum PersonDeletionOutcome
{
    case Deleted;
    case OutOfScope;
    case HardwareExists;
    case UserLinked;
}
