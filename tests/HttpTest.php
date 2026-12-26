<?php

declare(strict_types=1);

// Goes through Apache, to check what the in-process tests cannot: real headers,
// status codes and input. Apache uses the real data folder, so these requests
// write nothing.

const BASE_URL = 'http://localhost/human-resource-management-system/public';

/**
 * @param list<string> $headers
 * @return array{int, array<string, string>, mixed}
 */
function http(string $method, string $path, array $headers = [], ?string $body = null): array
{
    $received = [];
    $curl = curl_init(BASE_URL . $path);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$received): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower($name)] = trim($value);
            }

            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }

    $text = curl_exec($curl);
    if ($text === false) {
        throw new RuntimeException(curl_error($curl));
    }

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $received, json_decode($text, true)];
}

test('HTTP: public routes answer without a token', function (): void {
    assertSame(200, http('GET', '/')[0]);

    [$status, $headers] = http('GET', '/api/v1/health');
    assertSame([200, 'application/json; charset=utf-8'], [$status, $headers['content-type']]);
});

test('HTTP: protected routes are 401 without a valid token', function (): void {
    foreach (['/api/v1/auth/me', '/api/v1/departments', '/api/v1/positions/1', '/api/v1/users'] as $path) {
        foreach ([[], ['Authorization: Bearer ' . str_repeat('0', 64)]] as $headers) {
            [$status, $received, $body] = http('GET', $path, $headers);
            assertSame([401, 'Bearer'], [$status, $received['www-authenticate']]);
            assertSame(true, isset($body['error']['message']));
        }
    }
});

test('HTTP: login rejects bad input and unknown accounts', function (): void {
    $json = ['Content-Type: application/json'];

    assertSame(400, http('POST', '/api/v1/auth/login', $json, '{oops')[0]);
    assertSame(415, http('POST', '/api/v1/auth/login', ['Content-Type: text/plain'], 'hello')[0]);
    assertSame(422, http('POST', '/api/v1/auth/login', $json, '{}')[0]);

});

// Apache uses the real data folder: this leaves a temporary login_attempts record,
// under a new made-up email each run, so that runs cannot lock each other out.
test('HTTP: repeated wrong passwords are locked out with 429', function (): void {
    $body = json_encode(['email' => bin2hex(random_bytes(8)) . '@invalid.example', 'password' => 'x']);
    $attempt = static fn (): array => http('POST', '/api/v1/auth/login', ['Content-Type: application/json'], $body);

    [$status, , $error] = $attempt();
    assertSame([401, 'Invalid email or password.'], [$status, $error['error']['message']]);
    foreach (range(2, 5) as $ignored) {
        assertSame(401, $attempt()[0]);
    }

    [$status, $headers] = $attempt();
    assertSame([429, true], [$status, (int) $headers['retry-after'] > 0]);
});

test('HTTP: responses are not cached, and nothing outside public/ is served', function (): void {
    assertSame('no-store', http('GET', '/api/v1/health')[1]['cache-control']);

    // BASE_URL ends in public/, so these go one level up.
    foreach (['storage/data/roles.json', 'storage/logs/app.log', '.env.example', 'README.md', 'config/app.php', 'tests/run.php'] as $file) {
        assertSame([$file, 403], [$file, http('GET', "/../$file")[0]]);
    }
});

test('HTTP: paths without a version are 404', function (): void {
    foreach (['/api/health', '/api/departments', '/api/auth/me'] as $path) {
        assertSame(404, http('GET', $path)[0]);
    }
});

test('HTTP: 404 and 405 are rendered as JSON', function (): void {
    [$status, , $body] = http('GET', '/api/v1/nope');
    assertSame([404, ['error' => ['message' => 'Route not found.']]], [$status, $body]);

    [$status, $headers] = http('PATCH', '/api/v1/users/1');
    assertSame([405, 'GET, PUT, DELETE'], [$status, $headers['allow']]);
});
