<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Auth\AuthenticationException;
use App\Core\Auth\AuthorizationException;
use App\Core\Auth\TooManyAttemptsException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\DuplicateValueException;
use App\Core\Validation\ValidationException;
use ErrorException;
use Throwable;

/** Logs the details of a failure and sends the client a generic JSON error. */
final class ErrorHandler
{
    public static function register(string $logFile): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        // Keeps function arguments, such as passwords, out of logged stack traces.
        ini_set('zend.exception_ignore_args', '1');

        // Git does not keep empty folders, so a fresh clone has no log folder yet.
        if (!is_dir(dirname($logFile))) {
            mkdir(dirname($logFile), 0775, true);
        }
        ini_set('error_log', $logFile);

        // Holds back output, so stray text never ends up in front of the JSON.
        ob_start();

        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    /** Turns warnings and notices into exceptions, so they cannot be ignored. */
    public static function handleError(int $severity, string $message, string $file, int $line): bool
    {
        // False for errors silenced with @ or excluded from error_reporting.
        if (!(error_reporting() & $severity)) {
            return false;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    public static function handleException(Throwable $e): void
    {
        $response = self::toResponse($e);

        // Expected client errors are not logged; everything else is.
        if ($response->status >= 500) {
            error_log((string) $e);
        }

        self::respond($response);
    }

    /** The one place that decides which HTTP status an exception becomes. */
    public static function toResponse(Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof HttpException => JsonResponse::error($e->getMessage(), $e->status, $e->headers),
            $e instanceof AuthenticationException => JsonResponse::error($e->getMessage(), 401, ['WWW-Authenticate' => 'Bearer']),
            $e instanceof AuthorizationException => JsonResponse::error($e->getMessage(), 403),
            $e instanceof TooManyAttemptsException => JsonResponse::error(
                $e->getMessage(),
                429,
                ['Retry-After' => (string) $e->retryAfterSeconds],
            ),
            $e instanceof NotFoundException => JsonResponse::error($e->getMessage(), 404),
            $e instanceof ValidationException => JsonResponse::error($e->getMessage(), 422, fields: $e->errors),
            $e instanceof DuplicateValueException => JsonResponse::error(
                $e->getMessage(),
                409,
                fields: array_fill_keys($e->fields, 'This value is already in use.'),
            ),
            $e instanceof ConflictException => JsonResponse::error($e->getMessage(), 409),
            default => JsonResponse::error('Internal server error.', 500),
        };
    }

    /** Fatal errors (e.g. out of memory) skip the exception handler. PHP has already logged them. */
    public static function handleShutdown(): void
    {
        $error = error_get_last();
        $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

        if ($error !== null && in_array($error['type'], $fatal, true)) {
            self::respond(JsonResponse::error('Internal server error.', 500));
        }
    }

    private static function respond(JsonResponse $response): void
    {
        if (ob_get_level() > 0) {
            ob_clean();
        }

        $response->send();
    }
}
