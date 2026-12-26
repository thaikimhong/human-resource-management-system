<?php

declare(strict_types=1);

test('departments: create and list, manager optional', function (): void {
    [$send] = api();
    assertSame([200, ['data' => []]], [$send('GET', '/api/v1/departments')->status, $send('GET', '/api/v1/departments')->body]);

    $created = $send('POST', '/api/v1/departments', ['name' => '  Human Resources ']);
    assertSame(201, $created->status);
    assertSame(['data' => ['id' => 1, 'name' => 'Human Resources', 'managerId' => null]], $created->body);
    assertSame(201, $send('POST', '/api/v1/departments', ['name' => 'IT', 'managerId' => null])->status);
    assertSame(['Human Resources', 'IT'], array_column($send('GET', '/api/v1/departments')->body['data'], 'name'));
});

test('departments: get, replace and delete by id', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/departments', ['name' => 'IT']);

    assertSame('IT', $send('GET', '/api/v1/departments/1')->body['data']['name']);

    $updated = $send('PUT', '/api/v1/departments/1', ['name' => 'Technology', 'id' => 50]);
    assertSame(200, $updated->status);
    assertSame(['data' => ['id' => 1, 'name' => 'Technology', 'managerId' => null]], $updated->body);
    // Keeping its own name is not a duplicate.
    assertSame(200, $send('PUT', '/api/v1/departments/1', ['name' => 'Technology'])->status);

    assertSame(204, $send('DELETE', '/api/v1/departments/1')->status);
    assertSame(404, $send('GET', '/api/v1/departments/1')->status);
});

test('departments: duplicate names are 409', function (): void {
    [$send] = api();
    $send('POST', '/api/v1/departments', ['name' => 'IT']);
    $send('POST', '/api/v1/departments', ['name' => 'Finance']);

    foreach ([$send('POST', '/api/v1/departments', ['name' => ' it ']), $send('PUT', '/api/v1/departments/2', ['name' => 'IT'])] as $response) {
        assertSame(409, $response->status);
        assertSame(['name'], array_keys($response->body['error']['fields']));
    }
});

test('departments: missing or malformed ids are 404', function (): void {
    [$send] = api();

    foreach (['999', '0', '-1', 'abc', '1abc', '99999999999999999999'] as $id) {
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            // PUT with no body shows that 404 comes before validation.
            assertSame(404, $send($method, "/api/v1/departments/$id")->status);
        }
    }
});

test('departments: invalid names are 422 and nothing is saved', function (): void {
    [$send] = api();

    foreach ([[], ['name' => null], ['name' => '   '], ['name' => 5], ['name' => ['IT']], ['name' => str_repeat('a', 101)]] as $body) {
        $response = $send('POST', '/api/v1/departments', $body);
        assertSame(422, $response->status);
        assertSame(['name'], array_keys($response->body['error']['fields']));
    }

    assertSame([], $send('GET', '/api/v1/departments')->body['data']);
    assertSame(201, $send('POST', '/api/v1/departments', ['name' => str_repeat('ក', 100)])->status);
});

test('departments: a manager must be an existing user', function (): void {
    [$send, $repositories] = api();

    foreach ([1, 0, -5, '1', 1.5] as $managerId) {
        $response = $send('POST', '/api/v1/departments', ['name' => 'IT', 'managerId' => $managerId]);
        assertSame(422, $response->status);
        assertSame(['managerId'], array_keys($response->body['error']['fields']));
    }

    // Temporary storage only: no user is invented in the application.
    seedRoles($repositories);
    $repositories->users()->create(['email' => 'manager@example.com', 'departmentId' => 1, 'roleId' => 2, 'status' => 'ACTIVE']);
    // A new department has no members, so it cannot be created with a manager.
    assertSame(422, $send('POST', '/api/v1/departments', ['name' => 'IT', 'managerId' => 1])->status);
    $send('POST', '/api/v1/departments', ['name' => 'IT']);
    $send('POST', '/api/v1/departments', ['name' => 'HR']);

    assertSame(422, $send('PUT', '/api/v1/departments/2', ['name' => 'HR', 'managerId' => 1])->status);
    assertSame(1, $send('PUT', '/api/v1/departments/1', ['name' => 'IT', 'managerId' => 1])->body['data']['managerId']);

    // PUT replaces the whole resource.
    assertSame(null, $send('PUT', '/api/v1/departments/1', ['name' => 'IT'])->body['data']['managerId']);
});

test('departments: positions or users block deletion, without cascading', function (): void {
    foreach (['positions', 'users'] as $collection) {
        [$send, $repositories] = api();
        $send('POST', '/api/v1/departments', ['name' => 'IT']);
        $send('POST', '/api/v1/departments', ['name' => 'HR']);
        $repositories->$collection()->create(['departmentId' => 1]);

        $response = $send('DELETE', '/api/v1/departments/1');
        assertSame(409, $response->status);
        assertSame(200, $send('GET', '/api/v1/departments/1')->status);
        assertSame(1, count($repositories->$collection()->findAll()));
        // Another department is not affected.
        assertSame(204, $send('DELETE', '/api/v1/departments/2')->status);
    }
});
