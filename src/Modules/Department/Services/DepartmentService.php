<?php

declare(strict_types=1);

namespace App\Modules\Department\Services;

use App\Core\NotFoundException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\ValidationException;
use App\Core\Validation\Validator;
use App\Modules\Role\Role;

/** Department business rules. Knows nothing about HTTP or JSON files. */
final class DepartmentService
{
    public const NAME_MAX_LENGTH = 100;

    public function __construct(
        private readonly RepositoryInterface $departments,
        private readonly RepositoryInterface $positions,
        private readonly RepositoryInterface $users,
        private readonly RepositoryInterface $roles,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->departments->findAll();
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return $this->departments->findById($id) ?? throw $this->notFound();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        // A duplicate name or manager is refused by the repository itself.
        // The lock keeps the manager from disappearing between check and write.
        return $this->integrity->run(fn (): array => $this->departments->create($this->validate($input, null)));
    }

    /**
     * Replaces the whole department: a managerId that is left out becomes null.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function replace(int $id, array $input): array
    {
        return $this->integrity->run(function () use ($id, $input): array {
            // A missing department is reported before any problem with the input.
            $this->get($id);

            return $this->departments->update($id, $this->validate($input, $id)) ?? throw $this->notFound();
        });
    }

    public function delete(int $id): void
    {
        $this->integrity->run(function () use ($id): void {
            $this->get($id);

            if ($this->isReferencedIn($this->positions, $id) || $this->isReferencedIn($this->users, $id)) {
                throw new ConflictException('This department still has positions or users.');
            }

            if (!$this->departments->delete($id)) {
                throw $this->notFound();
            }
        });
    }

    private function isReferencedIn(RepositoryInterface $repository, int $departmentId): bool
    {
        foreach ($repository->findAll() as $record) {
            if (($record['departmentId'] ?? null) === $departmentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $input
     * @param int|null $id The department being replaced, or null for a new one
     * @return array{name: string, managerId: int|null}
     */
    private function validate(array $input, ?int $id): array
    {
        // Otherwise " HR " and "HR" would count as different names.
        if (is_string($input['name'] ?? null)) {
            $input['name'] = trim($input['name']);
        }

        $data = Validator::validate($input, [
            'name' => [Rule::required(), Rule::string(), Rule::maxLength(self::NAME_MAX_LENGTH)],
            'managerId' => [Rule::integer()],
        ]);

        $managerId = $data['managerId'] ?? null;

        if ($managerId !== null) {
            $manager = $this->users->findById($managerId);

            if ($manager === null) {
                throw new ValidationException(['managerId' => 'No user with this id exists.']);
            }

            // A new department has no users yet, so it cannot start with a manager.
            if ($id === null || ($manager['departmentId'] ?? null) !== $id) {
                throw new ValidationException(['managerId' => 'The manager must be a user in this department.']);
            }

            $role = $this->roles->findById($manager['roleId'] ?? 0);

            if (($role['name'] ?? null) !== Role::MANAGER) {
                throw new ValidationException(['managerId' => 'The manager must have the MANAGER role.']);
            }

            if (($manager['status'] ?? null) !== 'ACTIVE') {
                throw new ValidationException(['managerId' => 'The manager must be ACTIVE.']);
            }
        }

        return ['name' => $data['name'], 'managerId' => $managerId];
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('Department not found.');
    }
}
