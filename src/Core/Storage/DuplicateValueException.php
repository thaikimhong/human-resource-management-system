<?php

declare(strict_types=1);

namespace App\Core\Storage;

/** A write would have broken a unique constraint. */
final class DuplicateValueException extends ConflictException
{
    /** @param list<string> $fields The fields of the broken constraint */
    public function __construct(public readonly array $fields)
    {
        parent::__construct('A record with the same value already exists.');
    }
}
