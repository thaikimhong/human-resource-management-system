<?php

declare(strict_types=1);

namespace App\Core\Validation;

use Closure;
use DateTimeImmutable;

/**
 * One rule for one field. Types are strict, as in a JSON body: "5" is not an integer.
 * A rule never sees null or a blank string; only required() cares about those.
 */
final class Rule
{
    /** @param Closure(mixed): ?string $check Returns the problem, or null if the value passes */
    private function __construct(
        private readonly Closure $check,
        public readonly bool $isRequired = false,
    ) {
    }

    public function check(mixed $value): ?string
    {
        return ($this->check)($value);
    }

    public static function required(): self
    {
        return new self(static fn (): ?string => null, true);
    }

    public static function string(): self
    {
        return self::that(is_string(...), 'Must be a string.');
    }

    public static function integer(): self
    {
        return self::that(is_int(...), 'Must be an integer.');
    }

    public static function numeric(): self
    {
        return self::that(
            static fn (mixed $v): bool => is_int($v) || (is_float($v) && is_finite($v)),
            'Must be a number.',
        );
    }

    public static function boolean(): self
    {
        return self::that(is_bool(...), 'Must be true or false.');
    }

    public static function email(): self
    {
        return self::that(
            static fn (mixed $v): bool => is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL) !== false,
            'Must be a valid email address.',
        );
    }

    /** A real calendar date written as YYYY-MM-DD. */
    public static function date(): self
    {
        return self::that(
            static function (mixed $v): bool {
                if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v)) {
                    return false;
                }

                // Impossible dates such as 02-30 roll over, so they do not format back the same.
                return DateTimeImmutable::createFromFormat('!Y-m-d', $v)->format('Y-m-d') === $v;
            },
            'Must be a date in YYYY-MM-DD format.',
        );
    }

    /** @param list<scalar> $allowed */
    public static function in(array $allowed): self
    {
        return self::that(
            static fn (mixed $v): bool => in_array($v, $allowed, true),
            'Must be one of: ' . implode(', ', $allowed) . '.',
        );
    }

    /** Length in characters, not bytes, so Khmer text counts correctly. */
    public static function minLength(int $length): self
    {
        return self::that(
            static fn (mixed $v): bool => is_string($v) && mb_strlen($v, 'UTF-8') >= $length,
            "Must be text of at least $length characters.",
        );
    }

    public static function maxLength(int $length): self
    {
        return self::that(
            static fn (mixed $v): bool => is_string($v) && mb_strlen($v, 'UTF-8') <= $length,
            "Must be text of at most $length characters.",
        );
    }

    public static function min(int|float $minimum): self
    {
        return self::that(
            static fn (mixed $v): bool => (is_int($v) || is_float($v)) && $v >= $minimum,
            "Must be at least $minimum.",
        );
    }

    /** @param string $pattern One of the Patterns constants */
    public static function regex(string $pattern, string $problem): self
    {
        return self::that(
            // preg_match() returns 1 on a match, 0 on none and false on invalid UTF-8.
            static fn (mixed $v): bool => is_string($v) && preg_match($pattern, $v) === 1,
            $problem,
        );
    }

    /**
     * A new password. The regex checks its complexity. The byte checks are not a
     * pattern: bcrypt ignores everything after 72 bytes and refuses null bytes.
     */
    public static function password(): self
    {
        return self::that(
            static fn (mixed $v): bool => is_string($v) && preg_match(Patterns::PASSWORD, $v) === 1
                && strlen($v) <= 72 && !str_contains($v, "\0"),
            'Must be at least 8 characters with a letter and a digit, and at most 72 bytes.',
        );
    }

    /** @param Closure(mixed): bool $passes */
    private static function that(Closure $passes, string $problem): self
    {
        return new self(static fn (mixed $value): ?string => $passes($value) ? null : $problem);
    }
}
