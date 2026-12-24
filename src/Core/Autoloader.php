<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Minimal PSR-4 style autoloader: App\Core\Router is loaded from src/Core/Router.php.
 * File and folder names must match the class and namespace, including letter case.
 */
final class Autoloader
{
    public static function register(string $prefix, string $baseDir): void
    {
        spl_autoload_register(static function (string $class) use ($prefix, $baseDir): void {
            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $relative = substr($class, strlen($prefix));
            $file = $baseDir . '/' . str_replace('\\', '/', $relative) . '.php';

            if (is_file($file)) {
                require $file;
            }
        });
    }
}
