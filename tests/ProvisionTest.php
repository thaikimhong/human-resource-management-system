<?php

declare(strict_types=1);

use App\Core\Storage\ConflictException;
use App\Core\Validation\ValidationException;
use App\Modules\Auth\AdminProvisionerFactory;
use App\Modules\Repositories;

const ADMIN_PROFILE = [
    'name' => 'First Admin', 'email' => 'first@example.com', 'password' => 'provision-pass-1',
    'baseSalary' => 900, 'hireDate' => '2026-01-01',
];

/** @return array{int, string} Exit code and everything printed */
function runCreateAdmin(string $folder, array $lines): array
{
    $command = [PHP_BINARY, dirname(__DIR__) . '/bin/create-admin.php', $folder];
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], implode("\n", $lines) . "\n");
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    return [proc_close($process), $output];
}

const ADMIN_ANSWERS = [
    'First Admin', 'first@example.com', 'provision-pass-1', 'provision-pass-1',
    'Human Resources', 'HR Administrator', '900', '2026-01-01',
];

test('provisioning: the command creates one ADMIN and refuses a second', function (): void {
    $folder = tempStorage();
    [$code, $output] = runCreateAdmin($folder, ADMIN_ANSWERS);
    assertSame([0, false], [$code, str_contains($output, 'provision-pass-1')]);

    $repositories = new Repositories($folder);
    $admin = $repositories->users()->findById(1);
    assertSame(['ADMIN', 'ACTIVE'], [$repositories->roles()->findById($admin['roleId'])['name'], $admin['status']]);
    assertSame(true, password_verify('provision-pass-1', $admin['password']));
    assertSame('Human Resources', $repositories->departments()->findById($admin['departmentId'])['name']);

    [$code, $output] = runCreateAdmin($folder, ADMIN_ANSWERS);
    assertSame([1, true], [$code, str_contains($output, 'already exists')]);
    assertSame(1, count($repositories->users()->findAll()));
});

test('provisioning: bad answers create no user, and a retry reuses what was made', function (): void {
    $folder = tempStorage();
    $weak = array_replace(ADMIN_ANSWERS, [2 => 'weak', 3 => 'weak']);
    [$code, $output] = runCreateAdmin($folder, $weak);
    assertSame([1, true], [$code, str_contains($output, 'password:')]);
    assertSame([1, true], [runCreateAdmin($folder, array_replace(ADMIN_ANSWERS, [3 => 'different-1']))[0], true]);

    $repositories = new Repositories($folder);
    assertSame([], $repositories->users()->findAll());

    assertSame(0, runCreateAdmin($folder, ADMIN_ANSWERS)[0]);
    assertSame([1, 1], [count($repositories->departments()->findAll()), count($repositories->positions()->findAll())]);
});

test('provisioning: a terminated ADMIN does not block a new one', function (): void {
    $repositories = new Repositories(tempStorage());
    $provisioner = AdminProvisionerFactory::create($repositories);
    $provisioner->create(ADMIN_PROFILE, 'HR', 'Admin');

    assertThrows(ConflictException::class, fn () => $provisioner->create(['email' => 'b@example.com'] + ADMIN_PROFILE, 'HR', 'Admin'));
    $repositories->users()->update(1, ['status' => 'TERMINATED']);
    assertSame(2, $provisioner->create(['email' => 'b@example.com'] + ADMIN_PROFILE, 'HR', 'Admin')['id']);
    assertThrows(ValidationException::class, function () use ($provisioner, $repositories): void {
        $repositories->users()->update(2, ['status' => 'TERMINATED']);
        $provisioner->create(['email' => 'c@example.com', 'name' => 'R2D2'] + ADMIN_PROFILE, 'HR', 'Admin');
    });
});

test('provisioning: two simultaneous runs create one ADMIN', function (): void {
    $folder = tempStorage();
    $processes = [];

    foreach (['one@example.com', 'two@example.com'] as $email) {
        $command = [PHP_BINARY, dirname(__DIR__) . '/bin/create-admin.php', $folder];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes, array_replace(ADMIN_ANSWERS, [1 => $email])];
    }

    foreach ($processes as [, $pipes, $answers]) {
        fwrite($pipes[0], implode("\n", $answers) . "\n");
        fclose($pipes[0]);
    }

    $codes = [];
    foreach ($processes as [$process, $pipes]) {
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        $codes[] = proc_close($process);
    }

    sort($codes);
    assertSame([0, 1], $codes);
    assertSame(1, count((new Repositories($folder))->users()->findAll()));
});
