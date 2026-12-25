<?php

declare(strict_types=1);

use App\Core\Storage\RepositoryInterface;

final class PausingRepository implements RepositoryInterface
{
    public function __construct(
        private readonly RepositoryInterface $inner,
        private readonly string $signalFile,
        private readonly string $pauseAfter,
    ) {
    }

    /** Tells the other process to start, then gives it time to interfere. */
    private function pause(string $method): void
    {
        if ($method === $this->pauseAfter) {
            touch($this->signalFile);
            usleep(500_000);
        }
    }

    public function findAll(): array
    {
        $result = $this->inner->findAll();
        $this->pause('findAll');

        return $result;
    }

    public function findById(int $id): ?array
    {
        $result = $this->inner->findById($id);
        $this->pause('findById');

        return $result;
    }

    public function create(array $data): array
    {
        return $this->inner->create($data);
    }

    public function update(int $id, array $data): ?array
    {
        return $this->inner->update($id, $data);
    }

    public function updateIfMatches(int $id, array $expected, array $data): ?array
    {
        return $this->inner->updateIfMatches($id, $expected, $data);
    }

    public function delete(int $id): bool
    {
        return $this->inner->delete($id);
    }
}
