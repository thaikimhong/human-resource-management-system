<?php

declare(strict_types=1);

use App\Modules\Repositories;

/** api() with roles, departments 1 "IT" and 2 "HR", and position 1 in IT, position 2 in HR. */
function userApi(): array
{
    [$send, $repositories] = api();
    seedRoles($repositories);
    $send('POST', '/api/v1/departments', ['name' => 'IT']);
    $send('POST', '/api/v1/departments', ['name' => 'HR']);
    $send('POST', '/api/v1/positions', ['name' => 'Developer', 'departmentId' => 1]);
    $send('POST', '/api/v1/positions', ['name' => 'Recruiter', 'departmentId' => 2]);

    return [$send, $repositories];
}

test('roles: seeding creates three roles once, with stable ids', function (): void {
    [, $repositories] = api();

    assertSame(['ADMIN', 'MANAGER', 'EMPLOYEE'], seedRoles($repositories));
    $roles = $repositories->roles()->findAll();
    assertSame([], seedRoles($repositories));
    assertSame($roles, $repositories->roles()->findAll());
    assertSame([1, 2, 3], array_column($roles, 'id'));
});

test('roles: seeding restores only what is missing', function (): void {
    [, $repositories] = api();
    seedRoles($repositories);
    $repositories->roles()->delete(2);

    assertSame(['MANAGER'], seedRoles($repositories));
    assertSame(['ADMIN', 'EMPLOYEE', 'MANAGER'], array_column($repositories->roles()->findAll(), 'name'));
});

test('users: create, list and get never expose the password', function (): void {
    [$send, $repositories] = userApi();
    $created = $send('POST', '/api/v1/users', userBody(['name' => '  Sok Dara ']));
    $expected = [
        'id' => 1, 'name' => 'Sok Dara', 'email' => 'dara@example.com', 'phone' => null, 'roleId' => 3,
        'departmentId' => 1, 'positionId' => 1, 'baseSalary' => 500.0, 'hireDate' => '2026-01-15', 'status' => 'ACTIVE',
    ];

    assertSame(201, $created->status);
    foreach ([$created->body['data'], $send('GET', '/api/v1/users/1')->body['data'], $send('GET', '/api/v1/users')->body['data'][0]] as $user) {
        ksort($user);
        ksort($expected);
        assertSame($expected, $user);
    }

    $hash = $repositories->users()->findById(1)['password'];
    assertSame(true, $hash !== 'secret-password1' && password_verify('secret-password1', $hash));
});

test('users: every role can be assigned', function (): void {
    [$send] = userApi();

    foreach ([1, 2, 3] as $roleId) {
        assertSame(201, $send('POST', '/api/v1/users', userBody(['roleId' => $roleId, 'email' => "u$roleId@example.com"]))->status);
    }
});

test('users: PUT replaces the user but keeps the password unless one is sent', function (): void {
    [$send, $repositories] = userApi();
    $send('POST', '/api/v1/users', userBody(['phone' => '012 345 678']));
    $hash = $repositories->users()->findById(1)['password'];

    $body = userBody(['name' => 'Dara Sok']);
    unset($body['password']);
    $updated = $send('PUT', '/api/v1/users/1', $body);
    assertSame(200, $updated->status);
    assertSame(null, $updated->body['data']['phone']);
    assertSame(false, array_key_exists('password', $updated->body['data']));
    assertSame($hash, $repositories->users()->findById(1)['password']);

    $send('PUT', '/api/v1/users/1', userBody(['password' => 'another-password2']));
    assertSame(true, password_verify('another-password2', $repositories->users()->findById(1)['password']));

    // Sending a blank password is a mistake, not a request to keep or erase it.
    foreach ([null, '', '        '] as $blank) {
        assertSame(422, $send('PUT', '/api/v1/users/1', userBody(['password' => $blank]))->status);
    }
});

test('users: invalid input is 422, never echoes the password, and saves nothing', function (): void {
    [$send] = userApi();

    $empty = $send('POST', '/api/v1/users', []);
    assertSame(
        ['name', 'email', 'roleId', 'departmentId', 'positionId', 'baseSalary', 'hireDate', 'status', 'password'],
        array_keys($empty->body['error']['fields']),
    );

    $cases = [
        'name' => [str_repeat('a', 101), 5, 'R2D2', '<script>'],
        'email' => ['not-an-email', null],
        'password' => ['short1', 'no-digits-here', '123456789', str_repeat('a1', 37), str_repeat('ក', 25), "has\0null-byte", 12345678],
        'phone' => [12, str_repeat('1', 31), '12345', 'call me', '012  345 678'],
        'baseSalary' => [-1, -0.01, '500', null],
        'hireDate' => ['2026-02-30', 'today'],
        'status' => ['active', 'RETIRED'],
        'roleId' => [99, '1'],
        'departmentId' => [99],
        'positionId' => [99, 2], // 2 exists, but belongs to HR
    ];

    foreach ($cases as $field => $values) {
        foreach ($values as $value) {
            $response = $send('POST', '/api/v1/users', userBody([$field => $value]));
            assertSame(422, $response->status);
            assertSame([$field], array_keys($response->body['error']['fields']));
        }
    }

    assertSame([], $send('GET', '/api/v1/users')->body['data']);
    assertSame(201, $send('POST', '/api/v1/users', userBody(['baseSalary' => 0, 'password' => str_repeat('a1', 36)]))->status);
});

test('users: email is unique ignoring letter case', function (): void {
    [$send] = userApi();
    $send('POST', '/api/v1/users', userBody());
    $send('POST', '/api/v1/users', userBody(['email' => 'other@example.com']));

    foreach ([
        $send('POST', '/api/v1/users', userBody(['email' => ' DARA@Example.com '])),
        $send('PUT', '/api/v1/users/2', userBody(['email' => 'dara@example.com'])),
    ] as $response) {
        assertSame(409, $response->status);
        assertSame(['email'], array_keys($response->body['error']['fields']));
    }

    assertSame(200, $send('PUT', '/api/v1/users/1', userBody(['email' => 'Dara@example.com']))->status);
});

test('users: missing ids are 404, and delete removes', function (): void {
    [$send] = userApi();

    foreach (['GET', 'PUT', 'DELETE'] as $method) {
        assertSame(404, $send($method, '/api/v1/users/9')->status);
    }

    $send('POST', '/api/v1/users', userBody());
    assertSame(204, $send('DELETE', '/api/v1/users/1')->status);
    assertSame(404, $send('GET', '/api/v1/users/1')->status);
});

test('users: moving between departments needs a matching position', function (): void {
    [$send] = userApi();
    $send('POST', '/api/v1/users', userBody());

    assertSame(422, $send('PUT', '/api/v1/users/1', userBody(['departmentId' => 2]))->status);
    $moved = $send('PUT', '/api/v1/users/1', userBody(['departmentId' => 2, 'positionId' => 2]));
    assertSame([200, 2, 2], [$moved->status, $moved->body['data']['departmentId'], $moved->body['data']['positionId']]);
});

test('managers: must belong to the department, and block delete and move', function (): void {
    [$send] = userApi();
    $send('POST', '/api/v1/users', userBody(['roleId' => 2]));

    // The user is in IT, so cannot manage HR.
    assertSame(422, $send('PUT', '/api/v1/departments/2', ['name' => 'HR', 'managerId' => 1])->status);
    assertSame(200, $send('PUT', '/api/v1/departments/1', ['name' => 'IT', 'managerId' => 1])->status);

    assertSame(409, $send('DELETE', '/api/v1/users/1')->status);
    assertSame(409, $send('PUT', '/api/v1/users/1', userBody(['roleId' => 2, 'departmentId' => 2, 'positionId' => 2]))->status);
    assertSame(200, $send('PUT', '/api/v1/users/1', userBody(['roleId' => 2, 'name' => 'Still IT']))->status);
    assertSame(409, $send('DELETE', '/api/v1/departments/1')->status);
    assertSame(409, $send('DELETE', '/api/v1/positions/1')->status);

    // Clearing the manager releases the user.
    $send('PUT', '/api/v1/departments/1', ['name' => 'IT']);
    assertSame(204, $send('DELETE', '/api/v1/users/1')->status);
});

test('managers: an EMPLOYEE, ADMIN, outsider or non-active user cannot be assigned', function (): void {
    [$send] = userApi();
    $send('POST', '/api/v1/users', userBody(['roleId' => 3, 'email' => 'employee@example.com']));
    $send('POST', '/api/v1/users', userBody(['roleId' => 1, 'email' => 'admin@example.com']));
    $send('POST', '/api/v1/users', userBody(['roleId' => 2, 'email' => 'other@example.com', 'departmentId' => 2, 'positionId' => 2]));
    $send('POST', '/api/v1/users', userBody(['roleId' => 2, 'email' => 'gone@example.com', 'status' => 'TERMINATED']));
    $send('POST', '/api/v1/users', userBody(['roleId' => 2, 'email' => 'new@example.com', 'status' => 'PROBATION']));

    foreach ([1, 2, 3, 4, 5] as $managerId) {
        $response = $send('PUT', '/api/v1/departments/1', ['name' => 'IT', 'managerId' => $managerId]);
        assertSame([422, ['managerId']], [$response->status, array_keys($response->body['error']['fields'])]);
    }
});

test('managers: termination and demotion wait until the assignment is moved or cleared', function (): void {
    foreach (['reassign', 'clear'] as $release) {
        [$send] = userApi();
        $send('POST', '/api/v1/users', userBody(['roleId' => 2]));
        $send('POST', '/api/v1/users', userBody(['roleId' => 2, 'email' => 'second@example.com']));
        $send('PUT', '/api/v1/departments/1', ['name' => 'IT', 'managerId' => 1]);

        $changes = [['status' => 'TERMINATED'], ['status' => 'PROBATION'], ['roleId' => 3], ['roleId' => 1]];
        foreach ($changes as $change) {
            assertSame(409, $send('PUT', '/api/v1/users/1', userBody($change + ['roleId' => 2]))->status);
        }

        $send('PUT', '/api/v1/departments/1', ['name' => 'IT', 'managerId' => $release === 'reassign' ? 2 : null]);

        assertSame(200, $send('PUT', '/api/v1/users/1', userBody(['roleId' => 3, 'status' => 'TERMINATED']))->status);
    }
});

test('users: the error log does not record arguments such as passwords', function (): void {
    $code = 'require $argv[1]; App\Core\Autoloader::register("App\\\\", dirname($argv[1], 2));'
        . ' App\Core\ErrorHandler::register($argv[2]);'
        . ' (function (string $password) { throw new RuntimeException("boom"); })("top-secret");';
    $folder = tempStorage();
    $command = [PHP_BINARY, '-r', $code, '--', dirname(__DIR__) . '/src/Core/Autoloader.php', "$folder/app.log"];
    proc_close(proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes));

    $log = file_get_contents("$folder/app.log");
    assertSame(true, str_contains($log, 'boom'));
    assertSame(false, str_contains($log, 'top-secret'));
});

/** userApi() plus the folder its data is in. */
function userRace(): array
{
    [$send, $repositories] = userApi();
    $folder = (new ReflectionProperty($repositories, 'directory'))->getValue($repositories);

    return [$send, $repositories, $folder];
}

/** Every reference in storage must point at something that exists and matches. */
function assertNoBrokenReferences(Repositories $repositories): void
{
    foreach ($repositories->users()->findAll() as $user) {
        assertSame(true, $repositories->departments()->findById($user['departmentId']) !== null);
        assertSame($user['departmentId'], $repositories->positions()->findById($user['positionId'])['departmentId'] ?? null);
    }

    foreach ($repositories->departments()->findAll() as $department) {
        if ($department['managerId'] !== null) {
            assertSame($department['id'], $repositories->users()->findById($department['managerId'])['departmentId'] ?? null);
        }
    }
}

test('race: user creation and department deletion', function (): void {
    foreach ([['create-user', 'delete-department'], ['delete-department', 'create-user']] as [$first, $second]) {
        [, $repositories, $folder] = userRace();
        $reports = race($folder, $first, $second);

        // The department has a position, so it is protected either way.
        assertSame(true, in_array('delete-department:ConflictException', $reports, true));
        assertSame(true, in_array('create-user:ok', $reports, true));
        assertNoBrokenReferences($repositories);
    }
});

test('race: a position deleted during a user creation is refused', function (): void {
    [, $repositories, $folder] = userRace();

    assertSame(['create-user:ok', 'delete-position:ConflictException'], race($folder, 'create-user', 'delete-position'));
    assertNoBrokenReferences($repositories);
});

test('race: a user created during a position deletion is refused', function (): void {
    [, $repositories, $folder] = userRace();

    assertSame(['delete-position:ok', 'create-user:ValidationException'], race($folder, 'delete-position', 'create-user'));
    assertNoBrokenReferences($repositories);
});

test('race: a position deleted while a user moves into it is refused', function (): void {
    [$send, $repositories, $folder] = userRace();
    // User 1 starts in IT and moves to position 2 in HR.
    $send('POST', '/api/v1/users', userBody());
    // delete-position always deletes position 1, so move towards it from HR.
    $send('PUT', '/api/v1/users/1', userBody(['departmentId' => 2, 'positionId' => 2]));

    assertSame(['move-back:ok', 'delete-position:ConflictException'], race($folder, 'move-back', 'delete-position'));
    assertNoBrokenReferences($repositories);
});

test('race: a user moved into a position during its deletion is refused', function (): void {
    [$send, $repositories, $folder] = userRace();
    $send('POST', '/api/v1/users', userBody(['departmentId' => 2, 'positionId' => 2]));

    assertSame(['delete-position:ok', 'move-back:ValidationException'], race($folder, 'delete-position', 'move-back'));
    assertNoBrokenReferences($repositories);
});

test('race: a user deleted during a manager assignment is refused', function (): void {
    [$send, $repositories, $folder] = userRace();
    $send('POST', '/api/v1/users', userBody(['roleId' => 2]));

    assertSame(['assign-manager:ok', 'delete-user:ConflictException'], race($folder, 'assign-manager', 'delete-user'));
    assertNoBrokenReferences($repositories);
});

test('race: a manager assigned during a user deletion is refused', function (): void {
    [$send, $repositories, $folder] = userRace();
    $send('POST', '/api/v1/users', userBody(['roleId' => 2]));

    assertSame(['delete-user:ok', 'assign-manager:ValidationException'], race($folder, 'delete-user', 'assign-manager'));
    assertNoBrokenReferences($repositories);
});

test('race: a user moved during a manager assignment is refused', function (): void {
    [$send, $repositories, $folder] = userRace();
    $send('POST', '/api/v1/users', userBody(['roleId' => 2]));

    assertSame(['assign-manager:ok', 'move-user:ConflictException'], race($folder, 'assign-manager', 'move-user'));
    assertNoBrokenReferences($repositories);
});

test('race: termination or demotion during a manager assignment is refused', function (): void {
    foreach (['terminate-manager', 'demote-manager'] as $change) {
        [$send, $repositories, $folder] = userRace();
        $send('POST', '/api/v1/users', userBody(['roleId' => 2]));

        assertSame(['assign-manager:ok', "$change:ConflictException"], race($folder, 'assign-manager', $change));
        assertNoBrokenReferences($repositories);
    }
});

test('race: a manager assigned during a termination or demotion is refused', function (): void {
    foreach (['terminate-manager', 'demote-manager'] as $change) {
        [$send, $repositories, $folder] = userRace();
        $send('POST', '/api/v1/users', userBody(['roleId' => 2]));

        assertSame(["$change:ok", 'assign-manager:ValidationException'], race($folder, $change, 'assign-manager'));
        assertNoBrokenReferences($repositories);
    }
});
