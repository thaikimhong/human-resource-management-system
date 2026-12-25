<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\Auth\Services\SessionService;
use App\Modules\Department\Services\DepartmentService;
use App\Modules\Position\Services\PositionService;
use App\Modules\Repositories;
use App\Modules\Role\RoleSeeder;
use App\Modules\User\Services\UserService;

final class AdminProvisionerFactory
{
    public static function create(Repositories $repositories): AdminProvisioner
    {
        $lock = $repositories->integrityLock();
        $users = $repositories->users();
        $roles = $repositories->roles();
        $departments = $repositories->departments();
        $positions = $repositories->positions();

        return new AdminProvisioner(
            $users,
            $roles,
            $departments,
            $positions,
            new RoleSeeder($roles, $lock),
            new DepartmentService($departments, $positions, $users, $roles, $lock),
            new PositionService($positions, $departments, $users, $lock),
            new UserService($users, $roles, $departments, $positions, new SessionService($repositories->sessions()), $lock),
            $lock,
        );
    }
}
