<?php

declare(strict_types=1);

namespace App\Core\Auth;

use RuntimeException;

/** The caller is identified but not allowed (403). */
final class AuthorizationException extends RuntimeException
{
    public function __construct(string $message = 'You do not have permission to do this.')
    {
        parent::__construct($message);
    }
}
