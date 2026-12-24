<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Reads settings from the real environment first, then from the .env file.
 * Supports KEY=value lines, optional quotes around the value, and # comment lines.
 */
final class Env
{
    /** @var array<string, string> */
    private static array $values = [];

    public static function load(string $file): void
    {
        if (!is_file($file)) {
            return;
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = array_map('trim', explode('=', $line, 2));

            if (preg_match('/^(["\'])(.*)\1$/', $value, $matches)) {
                $value = $matches[2];
            }

            self::$values[$key] = $value;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $fromServer = getenv($key);

        if ($fromServer !== false) {
            return $fromServer;
        }

        return self::$values[$key] ?? $default;
    }
}
