<?php

declare(strict_types=1);

namespace App\Core\Storage;

/**
 * A collection of records, independent of where they are kept.
 *
 * A record is a flat array, like a table row: field name => scalar or null.
 * Every record has a positive integer "id" that the repository assigns.
 *
 * An implementation may be configured with unique constraints (like UNIQUE indexes).
 * They are enforced by every write, atomically with that write. Text is compared
 * ignoring letter case, and a constraint with a null value is not checked.
 */
interface RepositoryInterface
{
    /** @return list<array<string, mixed>> */
    public function findAll(): array;

    /** @return array<string, mixed>|null Null if there is no such record. */
    public function findById(int $id): ?array;

    /**
     * @param array<string, scalar|null> $data Fields without "id"
     * @return array<string, mixed> The stored record, including its new id
     * @throws \InvalidArgumentException if the data is not a valid record
     * @throws DuplicateValueException if it breaks a unique constraint
     */
    public function create(array $data): array;

    /**
     * Changes only the fields given; the others keep their values.
     *
     * @param array<string, scalar|null> $data Fields without "id"
     * @return array<string, mixed>|null The updated record, or null if there is no such record
     * @throws \InvalidArgumentException if the data is not a valid record
     * @throws DuplicateValueException if it breaks a unique constraint
     */
    public function update(int $id, array $data): ?array;

    /**
     * Like update(), but only if the record still has the expected values. The check and
     * the write are one atomic step. Expected values are compared strictly (type and case).
     *
     * @param array<string, scalar|null> $expected e.g. ['status' => 'DRAFT']
     * @param array<string, scalar|null> $data     Fields without "id"
     * @return array<string, mixed>|null The updated record, or null if there is no such record
     * @throws ConflictException if a current value differs from the expected one
     * @throws \InvalidArgumentException if either array is not valid
     * @throws DuplicateValueException if the change breaks a unique constraint
     */
    public function updateIfMatches(int $id, array $expected, array $data): ?array;

    /** @return bool False if there was no such record. */
    public function delete(int $id): bool;
}
