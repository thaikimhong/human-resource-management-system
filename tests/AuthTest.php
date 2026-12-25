<?php

declare(strict_types=1);

use App\Core\Auth\AuthorizationException;
use App\Core\Auth\AuthenticatedUser;
use App\Modules\Auth\Services\SessionService;
use App\Modules\Repositories;
use App\Modules\User\Services\UserService;

const TEST_PASSWORD = 'correct-horse-1';

/**
 * The real routes with real authentication, on temporary storage.
 * IT (1): admin 1, manager 2 (assigned), employee 3. HR (2): employee 4.
 *
 * @return array{Closure, Repositories}
 */
function secured(): array
{
    [$send, $repositories] = api(realAuthentication: true);
    seedRoles($repositories);
    $repositories->departments()->create(['name' => 'IT', 'managerId' => null]);
    $repositories->departments()->create(['name' => 'HR', 'managerId' => null]);
    $repositories->positions()->create(['name' => 'Developer', 'description' => null, 'departmentId' => 1]);
    $repositories->positions()->create(['name' => 'Recruiter', 'description' => null, 'departmentId' => 2]);

    // A low cost keeps the tests fast; password_verify() reads it from the hash.
    $hash = password_hash(TEST_PASSWORD, PASSWORD_DEFAULT, ['cost' => 4]);
    foreach (['admin' => [1, 1, 1], 'manager' => [2, 1, 1], 'employee' => [3, 1, 1], 'other' => [3, 2, 2]] as $name => [$role, $department, $position]) {
        $repositories->users()->create([
            'name' => ucfirst($name), 'email' => "$name@example.com", 'password' => $hash, 'phone' => null,
            'roleId' => $role, 'departmentId' => $department, 'positionId' => $position,
            'baseSalary' => 1000.0, 'hireDate' => '2026-01-01', 'status' => 'ACTIVE',
        ]);
    }
    $repositories->departments()->update(1, ['managerId' => 2]);

    return [$send, $repositories];
}

function login(Closure $send, string $who): string
{
    $response = $send('POST', '/api/auth/login', ['email' => "$who@example.com", 'password' => TEST_PASSWORD]);
    assertSame(200, $response->status);

    return $response->body['data']['token'];
}

function statusOfMe(Closure $send, ?string $token): int
{
    return $send('GET', '/api/auth/me', token: $token)->status;
}

test('auth: login returns a token and stores only its hash', function (): void {
    [$send, $repositories] = secured();
    $response = $send('POST', '/api/auth/login', ['email' => ' ADMIN@example.com ', 'password' => TEST_PASSWORD]);
    $data = $response->body['data'];

    assertSame(200, $response->status);
    assertSame('no-store', $response->headers['Cache-Control']);
    assertSame(1, preg_match('/^[0-9a-f]{64}$/D', $data['token']));
    assertSame(['Bearer', 'ADMIN', false], [$data['tokenType'], $data['user']['role'], isset($data['user']['password'])]);

    $session = $repositories->sessions()->findById(1);
    assertSame(hash('sha256', $data['token']), $session['tokenHash']);
    assertSame([1, null], [$session['userId'], $session['revokedAt']]);
    assertSame(SessionService::LIFETIME_SECONDS, strtotime($session['expiresAt']) - strtotime($session['createdAt']));
    assertSame($data['expiresAt'], $session['expiresAt']);
    assertSame(false, str_contains(json_encode($repositories->sessions()->findAll()), $data['token']));
});

test('auth: every kind of bad credential gives the same 401', function (): void {
    [$send, $repositories] = secured();
    $repositories->users()->update(3, ['status' => 'TERMINATED']);
    $long = str_repeat('a1', 36);
    $repositories->users()->update(4, ['password' => password_hash($long, PASSWORD_DEFAULT, ['cost' => 4])]);

    $attempts = [
        ['nobody@example.com', TEST_PASSWORD],
        ['admin@example.com', 'wrong-password-1'],
        ['employee@example.com', TEST_PASSWORD], // terminated
        ['other@example.com', $long . 'extra'],  // bcrypt alone would accept this
        ['admin@example.com', "a\0b"],
    ];

    foreach ($attempts as [$email, $password]) {
        $response = $send('POST', '/api/auth/login', ['email' => $email, 'password' => $password]);
        assertSame([401, ['error' => ['message' => 'Invalid email or password.']]], [$response->status, $response->body]);
    }

    assertSame([], $repositories->sessions()->findAll());
    assertSame(422, $send('POST', '/api/auth/login', [])->status);
    assertSame(422, $send('POST', '/api/auth/login', ['email' => 'x', 'password' => 'y'])->status);
});

test('auth: PROBATION users can sign in', function (): void {
    [$send, $repositories] = secured();
    $repositories->users()->update(3, ['status' => 'PROBATION']);

    assertSame(200, statusOfMe($send, login($send, 'employee')));
});

test('auth: me returns the caller without the password', function (): void {
    [$send] = secured();
    $user = $send('GET', '/api/auth/me', token: login($send, 'employee'))->body['data'];

    assertSame([3, 'EMPLOYEE', false], [$user['id'], $user['role'], array_key_exists('password', $user)]);
});

test('auth: missing, malformed and unknown tokens are 401', function (): void {
    [$send] = secured();
    $token = login($send, 'admin');

    foreach ([null, '', 'abc', str_repeat('a', 64), strtoupper($token), "$token x"] as $bad) {
        $response = $send('GET', '/api/auth/me', token: $bad);
        assertSame([401, 'Bearer'], [$response->status, $response->headers['WWW-Authenticate']]);
    }
});

test('auth: expired and revoked sessions are rejected', function (): void {
    [$send, $repositories] = secured();
    $expired = login($send, 'admin');
    $revoked = login($send, 'admin');
    $repositories->sessions()->update(1, ['expiresAt' => date(DATE_ATOM, time() - 1)]);
    $repositories->sessions()->update(2, ['revokedAt' => date(DATE_ATOM)]);

    assertSame([401, 401], [statusOfMe($send, $expired), statusOfMe($send, $revoked)]);

    // The next login clears out expired sessions.
    login($send, 'admin');
    assertSame(null, $repositories->sessions()->findById(1));
});

test('auth: sessions are independent and logout ends only one', function (): void {
    [$send] = secured();
    [$first, $second] = [login($send, 'employee'), login($send, 'employee')];

    assertSame(false, $first === $second);
    assertSame([200, 200], [statusOfMe($send, $first), statusOfMe($send, $second)]);
    assertSame(204, $send('POST', '/api/auth/logout', token: $first)->status);
    assertSame([401, 200], [statusOfMe($send, $first), statusOfMe($send, $second)]);
    assertSame(401, $send('POST', '/api/auth/logout', token: $first)->status);
});

test('auth: termination ends every session, and reactivation does not revive them', function (): void {
    [$send] = secured();
    [$admin, $employee] = [login($send, 'admin'), login($send, 'employee')];
    $body = userBody(['name' => 'Employee', 'email' => 'employee@example.com', 'password' => 'new-password-2']);
    unset($body['password']);

    assertSame(200, $send('PUT', '/api/users/3', ['status' => 'TERMINATED'] + $body, $admin)->status);
    assertSame(401, statusOfMe($send, $employee));
    assertSame(200, $send('PUT', '/api/users/3', $body, $admin)->status);
    assertSame([401, 200], [statusOfMe($send, $employee), statusOfMe($send, $admin)]);
});

test('auth: a password change or a deletion ends the user\'s sessions', function (): void {
    [$send] = secured();
    [$admin, $employee, $other] = [login($send, 'admin'), login($send, 'employee'), login($send, 'other')];
    $body = userBody(['name' => 'Employee', 'email' => 'employee@example.com', 'password' => 'new-password-2']);

    $send('PUT', '/api/users/3', $body, $admin);
    assertSame([401, 200], [statusOfMe($send, $employee), statusOfMe($send, $other)]);
    $send('DELETE', '/api/users/4', token: $admin);
    assertSame(401, statusOfMe($send, $other));
});

test('auth: every route except the public ones needs a token', function (): void {
    [$send] = secured();
    $protected = [['POST', '/api/auth/logout'], ['GET', '/api/auth/me']];
    foreach (['departments', 'positions', 'users'] as $resource) {
        array_push($protected, ['GET', "/api/$resource"], ['POST', "/api/$resource"],
            ['GET', "/api/$resource/1"], ['PUT', "/api/$resource/1"], ['DELETE', "/api/$resource/1"]);
    }

    foreach ($protected as [$method, $path]) {
        assertSame([$method, $path, 401], [$method, $path, $send($method, $path)->status]);
    }

    assertSame([200, 200], [$send('GET', '/')->status, $send('GET', '/api/health')->status]);
});

test('authorization: ADMIN sees and manages everything', function (): void {
    [$send] = secured();
    $admin = login($send, 'admin');

    $users = $send('GET', '/api/users', token: $admin)->body['data'];
    assertSame([1, 2, 3, 4], array_column($users, 'id'));
    assertSame(4, count(array_column($users, 'baseSalary')));
    assertSame(201, $send('POST', '/api/departments', ['name' => 'Sales'], $admin)->status);
    assertSame(201, $send('POST', '/api/positions', ['name' => 'Agent', 'departmentId' => 3], $admin)->status);
    assertSame(201, $send('POST', '/api/users', userBody(), $admin)->status);
    assertSame(204, $send('DELETE', '/api/users/5', token: $admin)->status);
});

test('authorization: a MANAGER reads basic details of their own department only', function (): void {
    [$send] = secured();
    $manager = login($send, 'manager');

    $users = $send('GET', '/api/users', token: $manager)->body['data'];
    assertSame([1, 2, 3], array_column($users, 'id'));
    foreach ($users as $user) {
        assertSame($user['id'] === 2, array_key_exists('baseSalary', $user));
        assertSame($user['id'] === 2, array_key_exists('hireDate', $user));
        assertSame(false, array_key_exists('password', $user));
    }

    assertSame(false, array_key_exists('baseSalary', $send('GET', '/api/users/3', token: $manager)->body['data']));
    assertSame(true, array_key_exists('baseSalary', $send('GET', '/api/users/2', token: $manager)->body['data']));
    // Another department, and an id that does not exist, look the same.
    assertSame(403, $send('GET', '/api/users/4', token: $manager)->status);
    assertSame(403, $send('GET', '/api/users/99', token: $manager)->status);
});

test('authorization: a MANAGER with no department to manage sees only themselves', function (): void {
    [$send, $repositories] = secured();
    $repositories->departments()->update(1, ['managerId' => null]);
    $manager = login($send, 'manager');

    assertSame([2], array_column($send('GET', '/api/users', token: $manager)->body['data'], 'id'));
    assertSame(403, $send('GET', '/api/users/3', token: $manager)->status);
});

test('authorization: an EMPLOYEE reads only their own profile', function (): void {
    [$send] = secured();
    $employee = login($send, 'employee');

    assertSame(200, $send('GET', '/api/users/3', token: $employee)->status);
    foreach (['/api/users', '/api/users/1', '/api/users/2', '/api/users/4', '/api/users/99'] as $path) {
        assertSame(403, $send('GET', $path, token: $employee)->status);
    }
});

test('authorization: only ADMIN writes; everyone signed in reads departments and positions', function (): void {
    [$send, $repositories] = secured();
    $before = [$repositories->users()->findAll(), $repositories->departments()->findAll(), $repositories->positions()->findAll()];

    foreach (['manager', 'employee'] as $who) {
        $token = login($send, $who);

        foreach (['departments', 'positions', 'users'] as $resource) {
            foreach ([['POST', "/api/$resource"], ['PUT', "/api/$resource/1"], ['DELETE', "/api/$resource/1"]] as [$method, $path]) {
                assertSame([$who, $path, 403], [$who, $path, $send($method, $path, userBody(['roleId' => 1]), $token)->status]);
            }
        }

        assertSame(200, $send('GET', '/api/departments', token: $token)->status);
        assertSame(200, $send('GET', '/api/positions/1', token: $token)->status);
    }

    assertSame($before, [$repositories->users()->findAll(), $repositories->departments()->findAll(), $repositories->positions()->findAll()]);
});

test('authorization: a role change applies to the next request', function (): void {
    [$send, $repositories] = secured();
    $token = login($send, 'admin');
    $repositories->users()->update(1, ['roleId' => 3]);

    assertSame(403, $send('GET', '/api/users', token: $token)->status);
});

test('authorization: UserService checks ownership itself, without any middleware', function (): void {
    [, $repositories] = secured();
    $service = new UserService(
        $repositories->users(),
        $repositories->roles(),
        $repositories->departments(),
        $repositories->positions(),
        new SessionService($repositories->sessions()),
        $repositories->integrityLock(),
    );
    $employee = new AuthenticatedUser(3, 'EMPLOYEE', 1);

    assertSame(3, $service->get($employee, 3)['id']);
    assertThrows(AuthorizationException::class, fn () => $service->get($employee, 4));
    assertThrows(AuthorizationException::class, fn () => $service->list($employee));
});
