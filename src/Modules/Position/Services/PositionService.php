<?php

declare(strict_types=1);

namespace App\Modules\Position\Services;

use App\Core\NotFoundException;
use App\Core\Storage\ConflictException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\ValidationException;
use App\Core\Validation\Validator;

/** Position business rules. Knows nothing about HTTP or JSON files. */
final class PositionService
{
    public const NAME_MAX_LENGTH = 100;

    public const DESCRIPTION_MAX_LENGTH = 500;

    public function __construct(
        private readonly RepositoryInterface $positions,
        private readonly RepositoryInterface $departments,
        private readonly RepositoryInterface $users,
        private readonly IntegrityLock $integrity,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return $this->positions->findAll();
    }

    /** @return array<string, mixed> */
    public function get(int $id): array
    {
        return $this->positions->findById($id) ?? throw $this->notFound();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        // A name already used in the department is refused by the repository itself.
        return $this->integrity->run(fn (): array => $this->positions->create($this->validate($input)));
    }

    /**
     * Replaces the whole position: a description that is left out becomes null.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function replace(int $id, array $input): array
    {
        return $this->integrity->run(function () use ($id, $input): array {
            $current = $this->get($id);
            $data = $this->validate($input);

            // Otherwise those users would hold a position from another department.
            if ($data['departmentId'] !== $current['departmentId'] && $this->hasUsers($id)) {
                throw new ConflictException('A position with users cannot move to another department.');
            }

            return $this->positions->update($id, $data) ?? throw $this->notFound();
        });
    }

    public function delete(int $id): void
    {
        $this->integrity->run(function () use ($id): void {
            $this->get($id);

            if ($this->hasUsers($id)) {
                throw new ConflictException('This position still has users.');
            }

            if (!$this->positions->delete($id)) {
                throw $this->notFound();
            }
        });
    }

    private function hasUsers(int $positionId): bool
    {
        foreach ($this->users->findAll() as $user) {
            if (($user['positionId'] ?? null) === $positionId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Must run inside the integrity lock, so that the department cannot disappear
     * between this check and the write.
     *
     * @param array<string, mixed> $input
     * @return array{name: string, description: string|null, departmentId: int}
     */
    private function validate(array $input): array
    {
        if (is_string($input['name'] ?? null)) {
            $input['name'] = trim($input['name']);
        }

        $data = Validator::validate($input, [
            'name' => [Rule::required(), Rule::string(), Rule::maxLength(self::NAME_MAX_LENGTH)],
            'description' => [Rule::string(), Rule::maxLength(self::DESCRIPTION_MAX_LENGTH)],
            'departmentId' => [Rule::required(), Rule::integer()],
        ]);

        if ($this->departments->findById($data['departmentId']) === null) {
            throw new ValidationException(['departmentId' => 'No department with this id exists.']);
        }

        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'departmentId' => $data['departmentId'],
        ];
    }

    private function notFound(): NotFoundException
    {
        return new NotFoundException('Position not found.');
    }
}
