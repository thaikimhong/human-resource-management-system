<?php

declare(strict_types=1);

namespace App\Core\Validation;

/**
 * Every regular expression used to validate input, in one place.
 *
 * Flags: u reads the text as UTF-8, D makes $ match only the very end
 * (without it, a trailing newline would be accepted).
 */
final class Patterns
{
    /**
     * A person's name in any script, Khmer included.
     * \p{L} letters, \p{M} combining marks (Khmer vowels and subscripts),
     * then space . ' ’ and -. It must start with a letter.
     */
    public const PERSON_NAME = "/^\p{L}[\p{L}\p{M} .'’-]*$/uD";

    /**
     * Optional +, then 6 to 20 digits. Digits may be separated by one space or hyphen.
     * e.g. 012 345 678, +855-12-345-678
     */
    public const PHONE = '/^\+?[0-9](?:[ -]?[0-9]){5,19}$/D';

    /**
     * At least 8 characters with at least one letter and one digit.
     * Each (?=...) looks ahead for one requirement without consuming text.
     */
    public const PASSWORD = '/^(?=.*\p{L})(?=.*[0-9]).{8,}$/usD';

    /** A session token: 32 random bytes written as 64 lower-case hex characters. */
    public const TOKEN = '/^[0-9a-f]{64}$/D';
}
