<?php

declare(strict_types=1);

namespace App\Core\Validation;

use RuntimeException;

/**
 * Input broke one or more rules. Services may also throw it for checks that involve
 * several fields, e.g. ['endDate' => 'Must not be before the start date.'].
 */
final class ValidationException extends RuntimeException
{
    /** @param array<string, string> $errors field => problem, safe to show to API clients */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Validation failed.');
    }
}
