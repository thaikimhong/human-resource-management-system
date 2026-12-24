<?php

declare(strict_types=1);

namespace App\Core;

final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
    ) {
    }

    public static function fromGlobals(): self
    {
        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];

        // Strip the folder the app is served from, e.g. /human-resource-management-system/public
        $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
        if (str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }

        // /index.php/api/health and /api/health are the same route.
        $path = preg_replace('#^/index\.php(?=/|$)#', '', $path);

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            '/' . trim($path, '/'),
        );
    }
}
