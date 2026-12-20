<?php

namespace App\Services;

/**
 * #2400: result of the locked person-update write path. Callers own their
 * response language (Persian toast vs JSON) and map each refusal to the same
 * response the pre-lock snapshot check already returns.
 */
enum PersonUpdateOutcome
{
    case Updated;
    case Deleted;
    case OutOfScope;
    case DestinationOutOfScope;
    case NCodeChanged;
}
