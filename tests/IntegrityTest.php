<?php

declare(strict_types=1);

use App\Core\Storage\ConflictException;
use App\Core\Storage\DuplicateValueException;
use App\Core\Storage\JsonRepository;

// Helpers are in support/helpers.php.

function uniqueRepository(array $unique = ['email']): JsonRepository
{
    return new JsonRepository('items', tempStorage(), $unique);
}

test('a duplicate value cannot be created, ignoring letter case', function (): void {
    $repository = uniqueRepository();
    $repository->create(['email' => 'John@example.com']);

    $e = assertThrows(DuplicateValueException::class, fn () => $repository->create(['email' => 'john@EXAMPLE.com']));
    assertSame(['email'], $e->fields);
    assertSame(1, count($repository->findAll()));
    // A refused create does not use up an id.
    assertSame(2, $repository->create(['email' => 'other@example.com'])['id']);
});

test('null and missing values do not count as duplicates', function (): void {
    $repository = uniqueRepository();
    $repository->create(['email' => null]);
    $repository->create(['email' => null]);
    $repository->create(['name' => 'x']);

    assertSame(3, count($repository->findAll()));
});

test('an update cannot take another record\'s value, but may keep its own', function (): void {
    $repository = uniqueRepository();
    $repository->create(['email' => 'a@example.com']);
    $repository->create(['email' => 'b@example.com']);
    $before = $repository->findAll();

    assertThrows(DuplicateValueException::class, fn () => $repository->update(2, ['email' => 'A@example.com']));
    assertThrows(DuplicateValueException::class, fn () => $repository->updateIfMatches(2, ['email' => 'b@example.com'], ['email' => 'a@example.com']));
    assertSame($before, $repository->findAll());
    assertSame('A@example.com', $repository->update(1, ['email' => 'A@example.com'])['email']);
});

test('fields can be unique in combination', function (): void {
    $repository = uniqueRepository([['departmentId', 'name']]);
    $repository->create(['departmentId' => 1, 'name' => 'Clerk']);
    $repository->create(['departmentId' => 2, 'name' => 'Clerk']);

    $e = assertThrows(DuplicateValueException::class, fn () => $repository->create(['departmentId' => 1, 'name' => 'clerk']));
    assertSame(['departmentId', 'name'], $e->fields);
});

test('a conditional update succeeds when the values match', function (): void {
    $repository = uniqueRepository();
    $repository->create(['status' => 'NEW', 'owner' => null]);

    $record = $repository->updateIfMatches(1, ['status' => 'NEW', 'owner' => null], ['status' => 'DONE']);
    assertSame('DONE', $record['status']);
    assertSame($record, $repository->findById(1));
    assertSame(null, $repository->updateIfMatches(99, ['status' => 'NEW'], ['status' => 'DONE']));
});

test('a conditional update changes nothing when a value differs', function (): void {
    $repository = uniqueRepository();
    $repository->create(['status' => 'DONE', 'count' => 1]);

    foreach ([['status' => 'NEW'], ['status' => 'done'], ['count' => '1'], ['status' => 'DONE', 'count' => 2]] as $expected) {
        assertThrows(ConflictException::class, fn () => $repository->updateIfMatches(1, $expected, ['status' => 'X']));
    }

    assertSame('DONE', $repository->findById(1)['status']);
    assertThrows(InvalidArgumentException::class, fn () => $repository->updateIfMatches(1, [], ['status' => 'X']));
});

test('concurrent creates of the same value: exactly one wins', function (): void {
    $folder = tempStorage();
    mkdir($folder, 0775, true);
    $printed = writeConcurrently($folder, 'unique', 8, 10);

    assertSame(10, substr_count($printed, 'won'));
    assertSame(70, substr_count($printed, 'lost'));
    assertSame(10, count((new JsonRepository('items', $folder))->findAll()));
});

test('concurrent conditional updates: exactly one wins', function (): void {
    $folder = tempStorage();
    $repository = new JsonRepository('items', $folder);
    for ($i = 0; $i < 10; $i++) {
        $repository->create(['status' => 'NEW']);
    }

    $printed = writeConcurrently($folder, 'approve', 8, 10);

    assertSame(10, substr_count($printed, 'won'));
    assertSame(70, substr_count($printed, 'lost'));
});
