<?php

/** Shared by the tests. */

declare(strict_types=1);

use App\Core\Auth\AuthenticatedUser;
use App\Core\ErrorHandler;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Router;
use App\Modules\Repositories;
use App\Modules\Role\RoleSeeder;

function tempStorage(): string
{
    static $folders = [];

    if ($folders === []) {
        register_shutdown_function(static function () use (&$folders): void {
            foreach ($folders as $folder) {
                array_map(unlink(...), array_filter(glob("$folder/*"), is_file(...)));
                array_map(rmdir(...), glob("$folder/*"));
                if (is_dir($folder)) {
                    rmdir($folder);
                }
            }
        });
    }

    return $folders[] = dirname(__DIR__) . '/storage/test-' . bin2hex(random_bytes(6));
}

/** Runs several writer processes at once and waits for all of them. */
function writeConcurrently(string $folder, string $mode, int $writers, int $times): string
{
    $start = "$folder/start";
    $processes = [];

    for ($writer = 1; $writer <= $writers; $writer++) {
        $command = [PHP_BINARY, __DIR__ . '/writer.php', $folder, $start, $mode, (string) $writer, (string) $times];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes];
    }

    touch($start);

    $errors = '';
    $printed = '';
    foreach ($processes as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $printed .= $output;
        $output .= stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            $errors .= $output;
        }
    }

    assertSame('', $errors);

    return $printed;
}

require_once __DIR__ . '/ActingAs.php';

/**
 * The real routes on temporary storage. Unless $realAuthentication is set, every
 * request is made by an ADMIN, without a token.
 *
 * @return array{Closure(string, string, ?array=, ?string=): JsonResponse, Repositories}
 */
function api(bool $realAuthentication = false): array
{
    $repositories = new Repositories(tempStorage());
    $router = new Router();
    $authentication = $realAuthentication ? null : new ActingAs(new AuthenticatedUser(0, 'ADMIN', 0));
    (require dirname(__DIR__, 2) . '/routes/api.php')($router, $repositories, $authentication);

    $send = static function (string $method, string $path, ?array $body = null, ?string $token = null) use ($router): JsonResponse {
        $request = new Request(
            $method,
            $path,
            headers: ['Content-Type' => 'application/json']
                + ($token === null ? [] : ['Authorization' => "Bearer $token"]),
            rawBody: $body === null ? '' : json_encode((object) $body),
        );

        try {
            return $router->dispatch($request);
        } catch (Throwable $e) {
            // The same mapping the application uses.
            return ErrorHandler::toResponse($e);
        }
    };

    return [$send, $repositories];
}

/** Runs both sides of a race and returns what each one reported. */
function race(string $folder, string $first, string $second): array
{
    $processes = [];
    foreach ([['first', $first], ['second', $second]] as [$order, $action]) {
        $command = [PHP_BINARY, __DIR__ . '/integrity.php', $folder, $order, $action];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes];
    }

    $reports = [];
    foreach ($processes as [$process, $pipes]) {
        $reports[] = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);
        assertSame('', $errors);
    }

    return $reports;
}

function seedRoles(Repositories $repositories): array
{
    return (new RoleSeeder($repositories->roles(), $repositories->integrityLock()))->seed();
}

/** A valid user for position 1 of department 1, with any field replaced. */
function userBody(array $changes = []): array
{
    return $changes + [
        'name' => 'Sok Dara', 'email' => 'dara@example.com', 'password' => 'secret-password1',
        'roleId' => 3, 'departmentId' => 1, 'positionId' => 1,
        'baseSalary' => 500, 'hireDate' => '2026-01-15', 'status' => 'ACTIVE',
    ];
}
