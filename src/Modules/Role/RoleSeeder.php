<?php

declare(strict_types=1);

namespace App\Modules\Role;

use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;

/**
 * Creates the predefined roles. A role is identified by its name; its id never
 * changes once created (1, 2, 3 on empty storage).
 */
final class RoleSeeder
{
    private const ROLES = [
        Role::ADMIN => 'HR administrator',
        Role::MANAGER => 'Department head',
        Role::EMPLOYEE => 'Employee',
    ];

    public function __construct(
        private readonly RepositoryInterface $roles,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /**
     * Safe to run any number of times.
     *
     * @return list<string> Names of the roles created by this run
     */
    public function seed(): array
    {
        return $this->integrity->run(function (): array {
            $existing = array_column($this->roles->findAll(), 'name');
            $created = [];

            foreach (self::ROLES as $name => $description) {
                if (!in_array($name, $existing, true)) {
                    $this->roles->create(['name' => $name, 'description' => $description]);
                    $created[] = $name;
                }
            }

            return $created;
        });
    }
}
