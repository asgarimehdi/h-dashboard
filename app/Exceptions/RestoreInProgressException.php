<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Another restore is already running (issue #2324).
 *
 * The restore holds one global PostgreSQL transaction-scoped advisory lock
 * for its whole transaction, so two restores can never interleave their
 * deletes/inserts (which used to end in a raw primary-key violation or a
 * last-writer-wins replace). The second caller gets this clean, user-facing
 * refusal before a single row is touched.
 */
class RestoreInProgressException extends RuntimeException
{
    public const MESSAGE = 'بازگردانی دیگری در حال اجراست؛ پس از پایان آن دوباره تلاش کنید.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }
}
