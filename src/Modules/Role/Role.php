<?php

declare(strict_types=1);

namespace App\Modules\Role;

/** The predefined role names. Code refers to roles by name, never by id. */
final class Role
{
    public const ADMIN = 'ADMIN';

    public const MANAGER = 'MANAGER';

    public const EMPLOYEE = 'EMPLOYEE';
}
