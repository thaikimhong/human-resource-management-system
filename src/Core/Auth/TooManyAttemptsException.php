<?php

declare(strict_types=1);

namespace App\Core\Auth;

use RuntimeException;

/** Sign-in is locked for a while (429). The message is shown to API clients. */
final class TooManyAttemptsException extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('Too many failed login attempts. Try again later.');
    }
}
