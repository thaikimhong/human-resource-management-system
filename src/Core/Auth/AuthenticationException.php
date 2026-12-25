<?php

declare(strict_types=1);

namespace App\Core\Auth;

use RuntimeException;

/** The caller is not identified (401). The message is shown to API clients. */
final class AuthenticationException extends RuntimeException
{
    public function __construct(string $message = 'Authentication is required.')
    {
        parent::__construct($message);
    }
}
