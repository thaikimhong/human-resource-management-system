<?php

declare(strict_types=1);

use App\Core\Storage\JsonRepository;
use App\Core\Storage\RepositoryInterface;
use App\Core\Storage\StorageException;

// The temporary folders are inside storage/, the same filesystem as real data, so
// locking and renaming are tested where they will actually run.

/** A repository whose data file already has the given content. */
function seeded(string $content): array
{
    $folder = tempStorage();
    mkdir($folder, 0775, true);
    file_put_contents("$folder/items.json", $content);

    return [new JsonRepository('items', $folder), "$folder/items.json", $folder];
}

const TWO_RECORDS = '{"nextId":3,"records":[{"id":1,"name":"HR"},{"id":2,"name":"IT"}]}';

test('a missing file or folder reads as an empty collection', function (): void {
    $repository = new JsonRepository('items', tempStorage());

    assertSame([], $repository->findAll());
    assertSame(null, $repository->findById(1));
    assertSame(false, $repository->delete(1));
});

test('existing records are read and found by id', function (): void {
    [$repository] = seeded(TWO_RECORDS);

    assertSame([['id' => 1, 'name' => 'HR'], ['id' => 2, 'name' => 'IT']], $repository->findAll());
    assertSame(['id' => 2, 'name' => 'IT'], $repository->findById(2));
    assertSame(null, $repository->findById(99));
});

test('create assigns ids, persists and keeps value types', function (): void {
    $folder = tempStorage();
    $data = ['name' => 'សុខ', 'salary' => 500.0, 'paid' => true, 'managerId' => null];
    $created = (new JsonRepository('items', $folder))->create($data);

    assertSame(['id' => 1] + $data, $created);
    assertSame([$created], (new JsonRepository('items', $folder))->findAll());
});

test('ids are not reused after a delete', function (): void {
    [$repository] = seeded(TWO_RECORDS);
    $repository->delete(2);

    assertSame(3, $repository->create(['name' => 'Sales'])['id']);
});

test('update changes only the given fields of one record', function (): void {
    [$repository] = seeded('{"nextId":3,"records":[{"id":1,"name":"HR","floor":2},{"id":2,"name":"IT","floor":3}]}');

    assertSame(['id' => 1, 'name' => 'People', 'floor' => 2], $repository->update(1, ['name' => 'People']));
    assertSame(['id' => 2, 'name' => 'IT', 'floor' => 3], $repository->findById(2));
    assertSame(null, $repository->update(99, ['name' => 'x']));
});

test('delete removes one record', function (): void {
    [$repository] = seeded(TWO_RECORDS);

    assertSame(true, $repository->delete(1));
    assertSame([['id' => 2, 'name' => 'IT']], $repository->findAll());
});

test('corrupted files throw and are left exactly as they were', function (): void {
    $broken = [
        '',
        '{"nextId":3,"records":[{"id":1',
        'null',
        '[]',
        '{"records":[]}',
        '{"nextId":2,"records":{"a":1}}',
        '{"nextId":2,"records":["text"]}',
        '{"nextId":2,"records":[{"name":"no id"}]}',
        '{"nextId":2,"records":[{"id":"1"}]}',
        '{"nextId":2,"records":[{"id":5}]}',
        '{"nextId":3,"records":[{"id":1},{"id":1}]}', // duplicate id
    ];

    foreach ($broken as $content) {
        [$repository, $file] = seeded($content);
        $operations = [
            fn () => $repository->findAll(),
            fn () => $repository->findById(1),
            fn () => $repository->create(['name' => 'x']),
            fn () => $repository->update(1, ['name' => 'x']),
            fn () => $repository->delete(1),
        ];

        foreach ($operations as $operation) {
            assertThrows(StorageException::class, $operation);
        }

        assertSame($content, file_get_contents($file));
    }
});

test('invalid data is rejected before anything is written', function (): void {
    [$repository, $file] = seeded(TWO_RECORDS);
    $invalid = [
        [],
        ['id' => 9],
        ['ID' => 9],
        ['list value'],
        ['bad name' => 1],
        ['nested' => ['a']],
        ['object' => new stdClass()],
        ['number' => NAN],
        ['text' => "\xB1"],
    ];

    foreach ($invalid as $data) {
        assertThrows(InvalidArgumentException::class, fn () => $repository->create($data));
        assertThrows(InvalidArgumentException::class, fn () => $repository->update(1, $data));
    }

    assertSame(TWO_RECORDS, file_get_contents($file));
});

test('collection names cannot escape the storage folder', function (): void {
    foreach (['../users', 'a/b', 'users.json', '', 'Users', "users\n"] as $name) {
        assertThrows(InvalidArgumentException::class, fn () => new JsonRepository($name));
    }
});

test('filesystem failures throw StorageException', function (): void {
    // Permissions cannot be tested as root, so block each path in another way.
    [, $file] = seeded(TWO_RECORDS);
    assertThrows(StorageException::class, fn () => (new JsonRepository('items', "$file/sub"))->findAll());

    $folder = tempStorage();
    mkdir("$folder/items.json", 0775, true); // a folder where the data file should be
    assertThrows(StorageException::class, fn () => (new JsonRepository('items', $folder))->findAll());

    $folder = tempStorage();
    mkdir("$folder/items.lock", 0775, true); // the lock file cannot be opened
    assertThrows(StorageException::class, fn () => (new JsonRepository('items', $folder))->create(['a' => 1]));
});

test('no temporary files are left behind', function (): void {
    [$repository, , $folder] = seeded(TWO_RECORDS);
    $repository->create(['name' => 'x']);
    $repository->update(1, ['name' => 'y']);

    assertSame([], glob("$folder/*.tmp"));
});

test('concurrent creates lose no records and repeat no ids', function (): void {
    [$repository, , $folder] = seeded('{"nextId":1,"records":[]}');
    writeConcurrently($folder, 'create', 8, 25);

    $ids = array_column($repository->findAll(), 'id');
    sort($ids);
    assertSame(range(1, 200), $ids);
});

test('concurrent updates of one record do not undo each other', function (): void {
    [$repository, , $folder] = seeded('{"nextId":2,"records":[{"id":1,"name":"HR"}]}');
    writeConcurrently($folder, 'update', 8, 25);

    $record = $repository->findById(1);
    assertSame('HR', $record['name']);
    for ($writer = 1; $writer <= 8; $writer++) {
        assertSame(25, $record["field$writer"] ?? null);
    }
});

test('repository is usable through the interface alone', function (): void {
    $rename = fn (RepositoryInterface $departments, int $id): ?array => $departments->update($id, ['name' => 'Finance']);
    [$repository] = seeded(TWO_RECORDS);

    assertSame('Finance', $rename($repository, 1)['name']);
});
