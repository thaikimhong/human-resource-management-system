<?php

declare(strict_types=1);

use App\Core\ErrorHandler;
use App\Core\HttpException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\DuplicateValueException;
use App\Core\Storage\StorageException;
use App\Core\Validation\ValidationException;

test('each exception maps to its status and body', function (): void {
    $cases = [
        [new HttpException(401, 'Sign in.'), 401, ['message' => 'Sign in.']],
        [new HttpException(403, 'Not allowed.'), 403, ['message' => 'Not allowed.']],
        [new HttpException(404, 'No such record.'), 404, ['message' => 'No such record.']],
        [new HttpException(415, 'Wrong type.'), 415, ['message' => 'Wrong type.']],
        [new ValidationException(['a' => 'Bad.']), 422, ['message' => 'Validation failed.', 'fields' => ['a' => 'Bad.']]],
        [new ConflictException('Changed.'), 409, ['message' => 'Changed.']],
        [new DuplicateValueException(['email']), 409, [
            'message' => 'A record with the same value already exists.',
            'fields' => ['email' => 'This value is already in use.'],
        ]],
    ];

    foreach ($cases as [$exception, $status, $error]) {
        $response = ErrorHandler::toResponse($exception);
        assertSame($status, $response->status);
        assertSame(['error' => $error], $response->body);
    }
});

test('unexpected exceptions reveal nothing', function (): void {
    foreach ([new StorageException('/secret/path'), new InvalidArgumentException('secret'), new TypeError('secret')] as $e) {
        $response = ErrorHandler::toResponse($e);
        assertSame(500, $response->status);
        assertSame(['error' => ['message' => 'Internal server error.']], $response->body);
    }
});

test('a missing record is 404', function (): void {
    $response = ErrorHandler::toResponse(new App\Core\NotFoundException('Gone.'));
    assertSame([404, ['error' => ['message' => 'Gone.']]], [$response->status, $response->body]);
});
