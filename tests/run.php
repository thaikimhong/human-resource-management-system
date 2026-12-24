<?php

/**
 * Test runner without dependencies.
 * Run: docker compose exec web php /var/www/html/human-resource-management-system/tests/run.php
 */

declare(strict_types=1);

use App\Core\Autoloader;
use App\Core\HttpException;

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__) . '/src/Core/Autoloader.php';
Autoloader::register('App\\', dirname(__DIR__) . '/src');

// A warning or notice fails the test that caused it. Errors silenced with @ do not.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }


    throw new ErrorException($message, 0, $severity, $file, $line);
});

$passed = 0;
$failed = 0;

function test(string $name, Closure $body): void
{
    global $passed, $failed;

    try {
        $body();
        $passed++;
        echo "  ok    $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  FAIL  $name\n        {$e->getMessage()}\n";
    }
}

function assertSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertThrows(string $class, Closure $body): Throwable
{
    try {
        $body();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }

        throw $e;
    }

    throw new RuntimeException("Expected $class to be thrown.");
}

function assertHttpError(int $status, Closure $body): HttpException
{
    $e = assertThrows(HttpException::class, $body);
    assertSame($status, $e->status);

    return $e;
}

require __DIR__ . '/support/helpers.php';

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    echo basename($file) . "\n";
    require $file;
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
