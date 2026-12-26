<?php

declare(strict_types=1);

namespace App\Modules\User\Services;

use App\Core\Auth\AuthenticatedUser;
use App\Core\Auth\AuthorizationException;
use App\Core\NotFoundException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Patterns;
use App\Core\Validation\Rule;
use App\Core\Validation\ValidationException;
use App\Core\Validation\Validator;
use App\Modules\Auth\Services\SessionService;
use App\Modules\Role\Role;

/**
 * User business rules. Knows nothing about HTTP or JSON files.
 * Every user record returned by this class has the password hash removed.
 */
final class UserService
{
    public const STATUSES = ['ACTIVE', 'PROBATION', 'TERMINATED'];

    /** What a manager may see about the members of their department. */
    private const BASIC_FIELDS = ['id', 'name', 'email', 'phone', 'roleId', 'departmentId', 'positionId', 'status'];

    public function __construct(
        private readonly RepositoryInterface $users,
        private readonly RepositoryInterface $roles,
        private readonly RepositoryInterface $departments,
        private readonly RepositoryInterface $positions,
        private readonly SessionService $sessions,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /**
     * ADMIN: everyone. MANAGER: themselves, and the department they manage.
     *
     * @return list<array<string, mixed>>
     */
    public function list(AuthenticatedUser $actor): array
    {
        if ($actor->role === Role::ADMIN) {
            return array_map($this->withoutPassword(...), $this->users->findAll());
        }

        if ($actor->role !== Role::MANAGER) {
            throw new AuthorizationException();
        }

        $departmentId = $this->managedDepartmentId($actor->id);
        $visible = [];

        foreach ($this->users->findAll() as $user) {
            if ($user['id'] === $actor->id) {
                $visible[] = $this->withoutPassword($user);
            } elseif ($departmentId !== null && ($user['departmentId'] ?? null) === $departmentId) {
                $visible[] = $this->basic($user);
            }
        }

        return $visible;
    }

    /**
     * Everyone may read themselves. A refusal does not say whether the user exists.
     *
     * @return array<string, mixed>
     */
    public function get(AuthenticatedUser $actor, int $id): array
    {
        if ($actor->role === Role::ADMIN || $actor->id === $id) {
            return $this->withoutPassword($this->find($id));
        }

        $departmentId = $actor->role === Role::MANAGER ? $this->managedDepartmentId($actor->id) : null;
        $user = $departmentId === null ? null : $this->users->findById($id);

        if ($user === null || ($user['departmentId'] ?? null) !== $departmentId) {
            throw new AuthorizationException();
        }

        return $this->basic($user);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        // Hashing is slow on purpose, so it happens before other writers are made to wait.
        $data = $this->hashPassword($this->validate($input, passwordRequired: true));

        return $this->integrity->run(function () use ($data): array {
            $this->checkReferences($data);

            // A duplicate email is refused by the repository itself.
            return $this->withoutPassword($this->users->create($data));
        });
    }

    /**
     * Replaces the whole user: a phone that is left out becomes null. The one
     * exception is the password, which is kept unless a new one is sent.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function replace(int $id, array $input): array
    {
        // A missing user is reported before any problem with the input.
        $this->find($id);
        $data = $this->hashPassword($this->validate($input, array_key_exists('password', $input)));

        return $this->integrity->run(function () use ($id, $data): array {
            $current = $this->find($id);
            $this->checkReferences($data);

            // A manager must stay what DepartmentService required when assigning one.
            if ($this->managesDepartment($id)) {
                $stillEligible = ($current['departmentId'] ?? null) === $data['departmentId']
                    && $this->roles->findById($data['roleId'])['name'] === Role::MANAGER
                    && $data['status'] === 'ACTIVE';

                if (!$stillEligible) {
                    throw new ConflictException('This user manages a department. Clear or reassign that manager first.');
                }
            }

            if ($this->isLastActiveAdmin($current) && !$this->isActiveAdmin($data)) {
                throw $this->lastAdminConflict();
            }

            $updated = $this->users->update($id, $data) ?? throw $this->notFound();

            if (isset($data['password']) || $data['status'] === 'TERMINATED') {
                $this->sessions->revokeAllFor($id);
            }

            return $this->withoutPassword($updated);
        });
    }

    public function delete(int $id): void
    {
        $this->integrity->run(function () use ($id): void {
            $user = $this->find($id);

            if ($this->isLastActiveAdmin($user)) {
                throw $this->lastAdminConflict();
            }

            if ($this->managesDepartment($id)) {
                throw new ConflictException('This user manages a department. Clear or reassign that manager first.');
            }

            if (!$this->users->delete($id)) {
                throw $this->notFound();
            }

            $this->sessions->revokeAllFor($id);
        });
    }

    /** True if an ADMIN other than $exceptId is ACTIVE. */
    public function hasActiveAdmin(?int $exceptId = null): bool
    {
        foreach ($this->users->findAll() as $user) {
            if ($user['id'] !== $exceptId && $this->isActiveAdmin($user)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $user */
    private function isActiveAdmin(array $user): bool
    {
        return ($user['status'] ?? null) === 'ACTIVE'
            && ($this->roles->findById($user['roleId'] ?? 0)['name'] ?? null) === Role::ADMIN;
    }

    /**
     * Removing this one would leave nobody able to administer. Call inside the
     * integrity lock, or two admins could remove each other at the same moment.
     *
     * @param array<string, mixed> $user
     */
    private function isLastActiveAdmin(array $user): bool
    {
        return $this->isActiveAdmin($user) && !$this->hasActiveAdmin($user['id']);
    }

    private function lastAdminConflict(): ConflictException
    {
        return new ConflictException('The last active administrator cannot be demoted, deactivated or deleted.');
    }

    /** @return array<string, mixed> The stored record, including the password hash. */
    private function find(int $id): array
    {
        return $this->users->findById($id) ?? throw $this->notFound();
    }

    /** @param array<string, mixed> $user */
    private function withoutPassword(array $user): array
    {
        unset($user['password']);

        return $user;
    }

    private function managesDepartment(int $userId): bool
    {
        return $this->managedDepartmentId($userId) !== null;
    }

    private function managedDepartmentId(int $userId): ?int
    {
        foreach ($this->departments->findAll() as $department) {
            if (($department['managerId'] ?? null) === $userId) {
                return $department['id'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $user */
    private function basic(array $user): array
    {
        return array_intersect_key($user, array_flip(self::BASIC_FIELDS));
    }

    /**
     * Checks the fields themselves, not what they refer to.
     *
     * @param array<string, mixed> $input
     * @return array<string, scalar|null> Includes "password" only if one was sent
     */
    private function validate(array $input, bool $passwordRequired): array
    {
        foreach (['name', 'email', 'phone'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]);
            }
        }

        $rules = self::fieldRules();

        if (!$passwordRequired) {
            unset($rules['password']);
        }

        $data = Validator::validate($input, $rules);
        $data['phone'] ??= null;
        $data['baseSalary'] = (float) $data['baseSalary'];

        return $data;
    }

    /**
     * The rules of every user field. Public so that bin/create-admin.php can check
     * each answer as it is typed; create() still checks everything again.
     *
     * @return array<string, list<Rule>>
     */
    public static function fieldRules(): array
    {
        return [
            'name' => [
                Rule::required(),
                Rule::string(),
                Rule::maxLength(100),
                Rule::regex(Patterns::PERSON_NAME, 'May contain only letters, spaces, apostrophes, periods and hyphens.'),
            ],
            'email' => [Rule::required(), Rule::email()],
            'phone' => [
                Rule::string(),
                Rule::maxLength(30),
                Rule::regex(Patterns::PHONE, 'Must be 6 to 20 digits, optionally with a leading + and single spaces or hyphens.'),
            ],
            'roleId' => [Rule::required(), Rule::integer()],
            'departmentId' => [Rule::required(), Rule::integer()],
            'positionId' => [Rule::required(), Rule::integer()],
            'baseSalary' => [Rule::required(), Rule::numeric(), Rule::min(0)],
            'hireDate' => [Rule::required(), Rule::date()],
            'status' => [Rule::required(), Rule::in(self::STATUSES)],
            'password' => [Rule::required(), Rule::password()],
        ];
    }

    /**
     * @param array<string, scalar|null> $data
     * @return array<string, scalar|null>
     */
    private function hashPassword(array $data): array
    {
        if (isset($data['password'])) {
            $data['password'] = password_hash($data['password'], PASSWORD_DEFAULT);
        }

        return $data;
    }

    /**
     * Must run inside the integrity lock, so that nothing referred to can
     * disappear between this check and the write.
     *
     * @param array<string, scalar|null> $data
     */
    private function checkReferences(array $data): void
    {
        $errors = [];

        if ($this->roles->findById($data['roleId']) === null) {
            $errors['roleId'] = 'No role with this id exists.';
        }

        if ($this->departments->findById($data['departmentId']) === null) {
            $errors['departmentId'] = 'No department with this id exists.';
        }

        $position = $this->positions->findById($data['positionId']);

        if ($position === null) {
            $errors['positionId'] = 'No position with this id exists.';
        } elseif (!isset($errors['departmentId']) && $position['departmentId'] !== $data['departmentId']) {
            $errors['positionId'] = 'This position belongs to another department.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('User not found.');
    }
}
