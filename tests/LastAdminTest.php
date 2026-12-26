<?php

declare(strict_types=1);

use App\Modules\Repositories;

const LAST_ADMIN = [409, ['error' => ['message' => 'The last active administrator cannot be demoted, deactivated or deleted.']]];

/** The body that leaves user 1 of secured() as it is, with any field replaced. */
function adminBody(array $changes = []): array
{
    $body = $changes + userBody(['name' => 'Admin', 'email' => 'admin@example.com', 'roleId' => 1]);
    // Sending a password would end the session making the request.
    unset($body['password']);

    return $body;
}

test('last admin: cannot demote, deactivate or delete themselves', function (): void {
    [$send, $repositories] = secured();
    $token = login($send, 'admin');
    $before = $repositories->users()->findById(1);

    foreach ([['roleId' => 2], ['roleId' => 3], ['status' => 'TERMINATED'], ['status' => 'PROBATION']] as $change) {
        $response = $send('PUT', '/api/v1/users/1', adminBody($change), $token);
        assertSame(LAST_ADMIN, [$response->status, $response->body]);
    }
    $response = $send('DELETE', '/api/v1/users/1', token: $token);
    assertSame(LAST_ADMIN, [$response->status, $response->body]);

    assertSame($before, $repositories->users()->findById(1));
    assertSame(200, statusOfMe($send, $token));
});

test('last admin: a PROBATION or TERMINATED admin does not count as a second one', function (): void {
    foreach (['PROBATION', 'TERMINATED'] as $status) {
        [$send, $repositories] = secured();
        $repositories->users()->update(3, ['roleId' => 1, 'status' => $status]);

        assertSame(409, $send('DELETE', '/api/v1/users/1', token: login($send, 'admin'))->status);
    }
});

test('last admin: may still change department and other details', function (): void {
    [$send] = secured();
    $token = login($send, 'admin');

    $response = $send('PUT', '/api/v1/users/1', adminBody(['name' => 'Renamed', 'departmentId' => 2, 'positionId' => 2]), $token);
    assertSame([200, 2], [$response->status, $response->body['data']['departmentId']]);
});

test('last admin: with two active admins, one can be demoted, terminated or deleted', function (): void {
    foreach ([['roleId' => 3], ['status' => 'TERMINATED'], null] as $change) {
        [$send, $repositories] = secured();
        $repositories->users()->update(3, ['roleId' => 1]);
        $token = login($send, 'admin');

        $status = $change === null
            ? $send('DELETE', '/api/v1/users/1', token: $token)->status
            : $send('PUT', '/api/v1/users/1', adminBody($change), $token)->status;
        assertSame($change === null ? 204 : 200, $status);

        // The other one carries on, and is now protected.
        $other = login($send, 'employee');
        assertSame(201, $send('POST', '/api/v1/departments', ['name' => 'Sales'], $other)->status);
        assertSame(409, $send('DELETE', '/api/v1/users/3', token: $other)->status);
    }
});

test('race: two admins cannot remove each other at the same moment', function (): void {
    foreach (['demote', 'terminate', 'delete'] as $first) {
        foreach (['demote', 'terminate', 'delete'] as $second) {
            $folder = tempStorage();
            $repositories = new Repositories($folder);
            seedRoles($repositories);
            $repositories->departments()->create(['name' => 'IT', 'managerId' => null]);
            $repositories->positions()->create(['name' => 'Developer', 'description' => null, 'departmentId' => 1]);
            foreach (['one', 'two'] as $name) {
                $repositories->users()->create([
                    'email' => "$name@example.com", 'roleId' => 1, 'status' => 'ACTIVE',
                    'departmentId' => 1, 'positionId' => 1,
                ]);
            }

            assertSame(
                ["$first-admin-1:ok", "$second-admin-2:ConflictException"],
                race($folder, "$first-admin-1", "$second-admin-2"),
            );
        }
    }
});
