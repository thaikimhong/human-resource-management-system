<?php

declare(strict_types=1);

// Goes through Apache, to check what the in-process tests cannot: real headers,
// status codes and input. Uses the /api/demo routes.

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

test('HTTP: parameters, query and middleware header', function (): void {
    [$status, $headers, $body] = http('GET', '/api/demo/42?page=2');
    assertSame(200, $status);
    assertSame(['data' => ['params' => ['id' => '42'], 'query' => ['page' => '2']]], $body);
    assertSame('passed', $headers['x-demo-middleware']);
    assertSame('application/json; charset=utf-8', $headers['content-type']);
});

test('HTTP: JSON body is received, status 201', function (): void {
    [$status, , $body] = http('POST', '/api/demo', ['Content-Type: application/json'], '{"name":"John"}');
    assertSame(201, $status);
    assertSame(['data' => ['name' => 'John']], $body);
});

test('HTTP: bad body gives 400 and 415', function (): void {
    assertSame(400, http('POST', '/api/demo', ['Content-Type: application/json'], '{oops')[0]);
    assertSame(415, http('POST', '/api/demo', ['Content-Type: text/plain'], 'hello')[0]);
});

test('HTTP: middleware blocks on a request header', function (): void {
    [$status, , $body] = http('GET', '/api/demo/1', ['X-Demo-Block: 1']);
    assertSame(403, $status);
    assertSame(['error' => ['message' => 'Blocked by demo middleware.']], $body);
});

test('HTTP: 404 and 405 are rendered as JSON', function (): void {
    [$status, , $body] = http('GET', '/api/nope');
    assertSame(404, $status);
    assertSame(['error' => ['message' => 'Route not found.']], $body);


    [$status, $headers] = http('PATCH', '/api/demo/1');
    assertSame(405, $status);
    assertSame('GET', $headers['allow']);
});

test('HTTP: validation gives 422 and a conflict gives 409', function (): void {
    $json = ['Content-Type: application/json'];

    [$status, , $body] = http('POST', '/api/demo/validate', $json, '{"email":"x"}');
    assertSame(422, $status);
    assertSame(['name' => 'This field is required.', 'email' => 'Must be a valid email address.'], $body['error']['fields']);

    [$status, , $body] = http('POST', '/api/demo/conflict');
    assertSame(409, $status);
    assertSame(['error' => ['message' => 'Demo conflict.']], $body);
});
