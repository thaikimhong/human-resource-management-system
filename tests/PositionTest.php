<?php

declare(strict_types=1);

use App\Core\Storage\FileIntegrityLock;

/** api() with departments 1 "IT" and 2 "HR". */
function positionApi(): array
{
    [$send, $repositories] = api();
    $send('POST', '/api/v1/departments', ['name' => 'IT']);
    $send('POST', '/api/v1/departments', ['name' => 'HR']);

    return [$send, $repositories];
}

test('positions: create, list and get', function (): void {
    [$send] = positionApi();
    assertSame([], $send('GET', '/api/v1/positions')->body['data']);

    $created = $send('POST', '/api/v1/positions', ['name' => ' Developer ', 'departmentId' => 1]);
    assertSame(201, $created->status);
    $record = ['id' => 1, 'name' => 'Developer', 'description' => null, 'departmentId' => 1];
    assertSame(['data' => $record], $created->body);
    assertSame([$record], $send('GET', '/api/v1/positions')->body['data']);
    assertSame(['data' => $record], $send('GET', '/api/v1/positions/1')->body);
});

test('positions: replace, move to another department, delete', function (): void {
    [$send] = positionApi();
    $send('POST', '/api/v1/positions', ['name' => 'Developer', 'departmentId' => 1, 'description' => 'Writes code']);

    $moved = $send('PUT', '/api/v1/positions/1', ['name' => 'Trainer', 'departmentId' => 2]);
    assertSame(200, $moved->status);
    assertSame(['id' => 1, 'name' => 'Trainer', 'description' => null, 'departmentId' => 2], $moved->body['data']);

    assertSame(204, $send('DELETE', '/api/v1/positions/1')->status);
    assertSame(404, $send('GET', '/api/v1/positions/1')->status);
});

test('positions: missing or malformed ids are 404', function (): void {
    [$send] = positionApi();

    foreach (['999', '0', 'abc'] as $id) {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            assertSame(404, $send($method, "/api/v1/positions/$id")->status);
        }
    }
});

test('positions: invalid input is 422 and nothing is saved', function (): void {
    [$send] = positionApi();
    $cases = [
        [[], ['name', 'departmentId']],
        [['name' => '  ', 'departmentId' => null], ['name', 'departmentId']],
        [['name' => str_repeat('a', 101), 'departmentId' => '1'], ['name', 'departmentId']],
        [['name' => 'A', 'departmentId' => 1, 'description' => 5], ['description']],
        [['name' => 'A', 'departmentId' => 1, 'description' => str_repeat('a', 501)], ['description']],
        [['name' => 'A', 'departmentId' => 99], ['departmentId']],
    ];

    foreach ($cases as [$body, $fields]) {
        $response = $send('POST', '/api/v1/positions', $body);
        assertSame(422, $response->status);
        assertSame($fields, array_keys($response->body['error']['fields']));
    }

    assertSame([], $send('GET', '/api/v1/positions')->body['data']);
});

test('positions: names are unique within a department only', function (): void {
    [$send] = positionApi();
    $send('POST', '/api/v1/positions', ['name' => 'Clerk', 'departmentId' => 1]);
    assertSame(201, $send('POST', '/api/v1/positions', ['name' => 'Clerk', 'departmentId' => 2])->status);
    $send('POST', '/api/v1/positions', ['name' => 'Manager', 'departmentId' => 1]);

    $duplicates = [
        $send('POST', '/api/v1/positions', ['name' => 'clerk', 'departmentId' => 1]),
        $send('PUT', '/api/v1/positions/3', ['name' => 'Clerk', 'departmentId' => 1]), // rename
        $send('PUT', '/api/v1/positions/2', ['name' => 'Clerk', 'departmentId' => 1]), // move
    ];

    foreach ($duplicates as $response) {
        assertSame(409, $response->status);
        assertSame(['departmentId', 'name'], array_keys($response->body['error']['fields']));
    }

    assertSame(200, $send('PUT', '/api/v1/positions/1', ['name' => 'Clerk', 'departmentId' => 1])->status);
    assertSame(422, $send('PUT', '/api/v1/positions/1', ['name' => 'Clerk', 'departmentId' => 99])->status);
});

test('positions: users block deleting and moving', function (): void {
    [$send, $repositories] = positionApi();
    $send('POST', '/api/v1/positions', ['name' => 'Clerk', 'departmentId' => 1]);
    $repositories->users()->create(['positionId' => 1, 'departmentId' => 1]);

    assertSame(409, $send('DELETE', '/api/v1/positions/1')->status);
    assertSame(409, $send('PUT', '/api/v1/positions/1', ['name' => 'Clerk', 'departmentId' => 2])->status);
    assertSame(200, $send('PUT', '/api/v1/positions/1', ['name' => 'Senior Clerk', 'departmentId' => 1])->status);
    assertSame(1, $send('GET', '/api/v1/positions/1')->body['data']['departmentId']);
});

test('positions: block deleting their department', function (): void {
    [$send] = positionApi();
    $send('POST', '/api/v1/positions', ['name' => 'Clerk', 'departmentId' => 1]);

    assertSame(409, $send('DELETE', '/api/v1/departments/1')->status);
    assertSame(204, $send('DELETE', '/api/v1/positions/1')->status);
    assertSame(204, $send('DELETE', '/api/v1/departments/1')->status);
});

test('integrity lock returns results, allows nesting and is released after an exception', function (): void {
    $folder = tempStorage();
    $lock = new FileIntegrityLock($folder);

    assertSame(2, $lock->run(fn () => $lock->run(fn () => 2)));
    assertThrows(RuntimeException::class, fn () => $lock->run(fn () => throw new RuntimeException('boom')));

    // A separate handle can take the lock without waiting.
    $handle = fopen("$folder/_integrity.lock", 'c');
    assertSame(true, flock($handle, LOCK_EX | LOCK_NB));
    fclose($handle);
});

test('race: a position created during a department delete is refused', function (): void {
    [$send, $repositories] = api();
    $send('POST', '/api/v1/departments', ['name' => 'IT']);
    $folder = (new ReflectionProperty($repositories, 'directory'))->getValue($repositories);

    assertSame(['delete-department:ok', 'create-position:ValidationException'], race($folder, 'delete-department', 'create-position'));
    assertSame([], $repositories->positions()->findAll());
});

test('race: a department delete during a position create is refused', function (): void {
    [$send, $repositories] = api();
    $send('POST', '/api/v1/departments', ['name' => 'IT']);
    $folder = (new ReflectionProperty($repositories, 'directory'))->getValue($repositories);

    assertSame(['create-position:ok', 'delete-department:ConflictException'], race($folder, 'create-position', 'delete-department'));
    assertSame(1, count($repositories->departments()->findAll()));
});

test('race: a department delete during a position move is refused', function (): void {
    [$send, $repositories] = positionApi();
    $send('POST', '/api/v1/positions', ['name' => 'Clerk', 'departmentId' => 2]);
    $folder = (new ReflectionProperty($repositories, 'directory'))->getValue($repositories);

    assertSame(['move-position:ok', 'delete-department:ConflictException'], race($folder, 'move-position', 'delete-department'));
    assertSame(1, $repositories->positions()->findById(1)['departmentId']);
    assertSame(2, count($repositories->departments()->findAll()));
});
