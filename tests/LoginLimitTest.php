<?php

declare(strict_types=1);

use App\Core\Auth\TooManyAttemptsException;
use App\Modules\Auth\Services\LoginThrottle;
use App\Modules\Repositories;

/** Signs in through the real routes. Returns the status. */
function attemptLogin(Closure $send, string $email, string $password, string $ip = '192.0.2.1'): int
{
    return $send('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $password], ip: $ip)->status;
}

/** @return list<int> Statuses of that many wrong passwords */
function failLogins(Closure $send, int $times, string $email = 'admin@example.com', string $ip = '192.0.2.1'): array
{
    $statuses = [];
    for ($i = 0; $i < $times; $i++) {
        $statuses[] = attemptLogin($send, $email, 'wrong-password-1', $ip);
    }

    return $statuses;
}

/**
 * A throttle with a clock the test can move.
 *
 * @return array{LoginThrottle, Repositories, stdClass}
 */
function throttle(int $max = 3, int $window = 100, int $lockout = 200): array
{
    $repositories = new Repositories(tempStorage());
    $time = (object) ['now' => 1000];
    $throttle = new LoginThrottle(
        $repositories->loginAttempts(),
        $repositories->integrityLock(),
        $max,
        $window,
        $lockout,
        static fn (): int => $time->now,
    );

    return [$throttle, $repositories, $time];
}

function lockedFor(LoginThrottle $throttle, string $email = 'a@example.com', string $ip = '192.0.2.1'): ?int
{
    try {
        $throttle->attempt($email, $ip);

        return null;
    } catch (TooManyAttemptsException $e) {
        return $e->retryAfterSeconds;
    }
}

test('login limit: five wrong passwords, then 429 even with the right one', function (): void {
    [$send, $repositories] = secured();

    assertSame([401, 401, 401, 401, 401, 429], failLogins($send, 6));

    $response = $send('POST', '/api/v1/auth/login', ['email' => 'admin@example.com', 'password' => TEST_PASSWORD]);
    assertSame(429, $response->status);
    assertSame(['error' => ['message' => 'Too many failed login attempts. Try again later.']], $response->body);
    $retry = (int) $response->headers['Retry-After'];
    assertSame(true, $retry > 890 && $retry <= 900);
    assertSame([], $repositories->sessions()->findAll());
});

test('login limit: the stored record holds no email, address or password', function (): void {
    [$send, $repositories] = secured();
    failLogins($send, 2);

    $records = $repositories->loginAttempts()->findAll();
    assertSame([['id', 'key', 'failures', 'expiresAt'], 2], [array_keys($records[0]), $records[0]['failures']]);
    assertSame(1, preg_match('/^[0-9a-f]{64}$/D', $records[0]['key']));
});

test('login limit: signing in works again once the lockout ends', function (): void {
    [$send, $repositories] = secured();
    failLogins($send, 5);
    $repositories->loginAttempts()->update(1, ['expiresAt' => time()]);

    assertSame(200, attemptLogin($send, 'admin@example.com', TEST_PASSWORD));
});

test('login limit: a successful login forgets earlier failures', function (): void {
    [$send, $repositories] = secured();
    failLogins($send, 4);

    assertSame(200, attemptLogin($send, 'admin@example.com', TEST_PASSWORD));
    assertSame([], $repositories->loginAttempts()->findAll());
    assertSame([401, 401, 401, 401, 401, 429], failLogins($send, 6));
});

test('login limit: each email and each address is counted on its own', function (): void {
    [$send] = secured();
    failLogins($send, 5);

    assertSame(200, attemptLogin($send, 'admin@example.com', TEST_PASSWORD, ip: '192.0.2.2'));
    assertSame(200, attemptLogin($send, 'manager@example.com', TEST_PASSWORD));
    // Another spelling of the same email is not a way around the limit.
    assertSame(429, attemptLogin($send, '  ADMIN@Example.com ', TEST_PASSWORD));
});

test('login limit: an unknown email is treated exactly like a real one', function (): void {
    [$send] = secured();

    assertSame(failLogins($send, 6), failLogins($send, 6, 'nobody@example.com'));
});

test('login limit: input that fails validation is not counted', function (): void {
    [$send, $repositories] = secured();
    foreach (range(1, 8) as $ignored) {
        assertSame(422, attemptLogin($send, 'not-an-email', 'x'));
    }

    assertSame([], $repositories->loginAttempts()->findAll());
});

test('login limit: the window and the lockout expire on time', function (): void {
    [$throttle, , $time] = throttle(max: 3, window: 100, lockout: 200);

    // Two failures, then the window passes: counting starts again.
    assertSame([null, null], [lockedFor($throttle), lockedFor($throttle)]);
    $time->now = 1100;
    assertSame([null, null, null], [lockedFor($throttle), lockedFor($throttle), lockedFor($throttle)]);

    assertSame(200, lockedFor($throttle));
    // Trying while locked does not push the end further away.
    $time->now = 1299;
    assertSame(1, lockedFor($throttle));
    $time->now = 1300;
    assertSame(null, lockedFor($throttle));
});

test('login limit: expired records are cleaned up, a few at a time', function (): void {
    [$throttle, $repositories, $time] = throttle();
    foreach (range(1, 25) as $i) {
        $throttle->attempt("user$i@example.com", '192.0.2.1');
    }

    $time->now = 2000;
    $throttle->attempt('new@example.com', '192.0.2.1');
    assertSame(6, count($repositories->loginAttempts()->findAll()));
    $throttle->attempt('new@example.com', '192.0.2.1');
    assertSame(1, count($repositories->loginAttempts()->findAll()));
});

test('login limit: simultaneous attempts cannot get past the limit', function (): void {
    $folder = tempStorage();
    mkdir($folder, 0775, true);

    $results = writeConcurrently($folder, 'throttle', writers: 8, times: 3);

    assertSame([5, 19], [substr_count($results, 'won'), substr_count($results, 'lost')]);
    assertSame(5, (new Repositories($folder))->loginAttempts()->findAll()[0]['failures']);
});

test('login limit: a damaged attempts file blocks sign-in instead of allowing it', function (): void {
    [$send, $repositories] = secured();
    failLogins($send, 1);
    $folder = (new ReflectionProperty($repositories, 'directory'))->getValue($repositories);
    file_put_contents("$folder/login_attempts.json", '{broken');

    assertSame(500, attemptLogin($send, 'admin@example.com', TEST_PASSWORD));
    assertSame([], $repositories->sessions()->findAll());
});

test('login limit: settings that would switch it off are refused', function (): void {
    foreach ([[0, 900, 900], [5, 0, 900], [5, 900, -1]] as [$max, $window, $lockout]) {
        assertThrows(InvalidArgumentException::class, fn () => throttle($max, $window, $lockout));
    }
});

test('request: a body over the size limit is 413', function (): void {
    [$send] = secured();

    assertSame(413, attemptLogin($send, 'admin@example.com', str_repeat('a', 70000)));
});
