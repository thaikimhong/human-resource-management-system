<?php

declare(strict_types=1);

use App\Core\JsonResponse;
use App\Core\Request;

function jsonRequest(string $body, string $type = 'application/json'): Request
{
    return new Request('POST', '/', headers: ['Content-Type' => $type], rawBody: $body);
}

test('fromGlobals reads path and query', function (): void {
    [$server, $get] = [$_SERVER, $_GET];
    $_SERVER['REQUEST_METHOD'] = 'get';
    $_SERVER['SCRIPT_NAME'] = '/app/public/index.php';
    $_SERVER['REQUEST_URI'] = '/app/public/api/users?page=2';
    $_GET = ['page' => '2'];
    $request = Request::fromGlobals();
    [$_SERVER, $_GET] = [$server, $get];

    assertSame('GET', $request->method);
    assertSame('/api/users', $request->path);
    assertSame('2', $request->query('page'));
    assertSame(10, $request->query('limit', 10));
});

test('headers are case-insensitive', function (): void {
    $request = jsonRequest('', 'Application/JSON; charset=utf-8');
    assertSame('Application/JSON; charset=utf-8', $request->header('content-type'));
    assertSame('application/json', $request->contentType());
});

test('JSON body is parsed', function (): void {
    $request = jsonRequest('{"name":"John","email":"john@example.com"}', 'application/json; charset=utf-8');
    assertSame(['name' => 'John', 'email' => 'john@example.com'], $request->json());
    assertSame('John', $request->input('name'));
});

test('empty body is an empty array', function (): void {
    assertSame([], (new Request('POST', '/'))->json());
});

test('invalid JSON and non-objects are 400', function (): void {
    foreach (['{"name":', '[1,2]', '"text"', '5', 'null'] as $body) {
        assertHttpError(400, fn () => jsonRequest($body)->json());
    }
});

test('a body that is not declared as JSON is 415', function (): void {
    assertHttpError(415, fn () => jsonRequest('name=John', 'application/x-www-form-urlencoded')->json());
    assertHttpError(415, fn () => (new Request('POST', '/', rawBody: '{}'))->json());
});

test('response keeps status and headers, and withHeader copies', function (): void {
    $original = JsonResponse::success(['id' => 1], 201, ['Location' => '/api/users/1']);
    $copy = $original->withHeader('X-Extra', 'yes');

    assertSame(201, $copy->status);
    assertSame(['Location' => '/api/users/1', 'X-Extra' => 'yes'], $copy->headers);
    assertSame(['Location' => '/api/users/1'], $original->headers);
    assertSame(['data' => ['id' => 1]], $copy->body);
    assertSame(['error' => ['message' => 'No.']], JsonResponse::error('No.', 409)->body);
});
