<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Modules\Department\Services\DepartmentService;
use App\Modules\Position\Services\PositionService;
use App\Modules\Role\Role;
use App\Modules\Role\RoleSeeder;
use App\Modules\User\Services\UserService;
use SensitiveParameter;

/** Creates the first ADMIN. Reached only from bin/create-admin.php, never over HTTP. */
final class AdminProvisioner
{
    public function __construct(
        private readonly RepositoryInterface $users,
        private readonly RepositoryInterface $roles,
        private readonly RepositoryInterface $departments,
        private readonly RepositoryInterface $positions,
        private readonly RoleSeeder $roleSeeder,
        private readonly DepartmentService $departmentService,
        private readonly PositionService $positionService,
        private readonly UserService $userService,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /** True if some ADMIN can sign in. A terminated one does not count. */
    public function adminExists(): bool
    {
        $adminRole = $this->roleId(Role::ADMIN);

        foreach ($this->users->findAll() as $user) {
            if ($adminRole !== null && ($user['roleId'] ?? null) === $adminRole && $user['status'] !== 'TERMINATED') {
                return true;
            }
        }

        return false;
    }

    /**
     * The department and position are reused if they exist. The user is checked
     * by the same rules as any other; nothing is rolled back if a rule fails.
     *
     * @param array<string, mixed> $profile name, email, password, baseSalary, hireDate, phone
     * @return array<string, mixed> The new user, without the password
     * @throws ConflictException if there is already an ADMIN
     */
    public function create(#[SensitiveParameter] array $profile, string $department, string $position): array
    {
        return $this->integrity->run(function () use ($profile, $department, $position): array {
            if ($this->adminExists()) {
                throw new ConflictException('An administrator already exists.');
            }

            $this->roleSeeder->seed();

            $departmentId = $this->findByName($this->departments, $department)
                ?? $this->departmentService->create(['name' => $department])['id'];
            $positionId = $this->findByName($this->positions, $position, $departmentId)
                ?? $this->positionService->create(['name' => $position, 'departmentId' => $departmentId])['id'];

            return $this->userService->create([
                'roleId' => $this->roleId(Role::ADMIN),
                'departmentId' => $departmentId,
                'positionId' => $positionId,
                'status' => 'ACTIVE',
            ] + $profile);
        });
    }

    private function roleId(string $name): ?int
    {
        foreach ($this->roles->findAll() as $role) {
            if ($role['name'] === $name) {
                return $role['id'];
            }
        }

        return null;
    }

    private function findByName(RepositoryInterface $repository, string $name, ?int $departmentId = null): ?int
    {
        $name = mb_strtolower(trim($name), 'UTF-8');

        foreach ($repository->findAll() as $record) {
            if (mb_strtolower($record['name'], 'UTF-8') === $name
                && ($departmentId === null || $record['departmentId'] === $departmentId)) {
                return $record['id'];
            }
        }

        return null;
    }
}
