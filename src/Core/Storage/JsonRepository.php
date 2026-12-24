<?php

declare(strict_types=1);

namespace App\Core\Storage;

use Closure;
use InvalidArgumentException;
use JsonException;

/**
 * Keeps one collection in <directory>/<collection>.json:
 *
 *     {"nextId": 3, "records": [{"id": 1, ...}, {"id": 2, ...}]}
 *
 * Concurrency: every operation holds a lock on <collection>.lock (shared to read,
 * exclusive to write, for the whole read-modify-write). New content is written to
 * a temporary file and then renamed over the data file, so the data file is never
 * left half written.
 */
final class JsonRepository implements RepositoryInterface
{
    private const DEFAULT_DIRECTORY = __DIR__ . '/../../../storage/data';

    private const NAME_PATTERN = '/^[a-zA-Z_]\w*$/D';

    private readonly string $file;

    private readonly string $lockFile;

    /** @var list<list<string>> Each entry is the fields of one unique constraint. */
    private readonly array $unique;

    /**
     * @param string $collection A name fixed in code, e.g. "departments". Never pass request input.
     * @param string $directory  Set by application wiring or tests. Never pass request input.
     * @param list<string|list<string>> $unique Unique constraints: a field name, or a list of
     *                                          fields that must be unique in combination
     */
    public function __construct(
        string $collection,
        private readonly string $directory = self::DEFAULT_DIRECTORY,
        array $unique = [],
    ) {
        // Rules out "../", slashes and dots.
        if (!preg_match('/^[a-z][a-z0-9_]*$/D', $collection)) {
            throw new InvalidArgumentException("Invalid collection name: $collection");
        }

        $this->unique = array_map(static fn (string|array $fields): array => (array) $fields, $unique);

        foreach ($this->unique as $fields) {
            if ($fields === []) {
                throw new InvalidArgumentException('A unique constraint needs at least one field.');
            }

            foreach ($fields as $field) {
                if (!is_string($field) || !preg_match(self::NAME_PATTERN, $field)) {
                    throw new InvalidArgumentException('Invalid field name in a unique constraint.');
                }
            }
        }

        $this->file = "$directory/$collection.json";
        $this->lockFile = "$directory/$collection.lock";
    }

    public function findAll(): array
    {
        return $this->locked(LOCK_SH, fn (): array => $this->load()['records']);
    }

    public function findById(int $id): ?array
    {
        $records = $this->findAll();
        $index = $this->indexOf($records, $id);

        return $index === null ? null : $records[$index];
    }

    public function create(array $data): array
    {
        $this->assertValid($data);

        return $this->locked(LOCK_EX, function () use ($data): array {
            $store = $this->load();
            $record = ['id' => $store['nextId']++] + $data;
            $this->assertUnique($record, $store['records']);
            $store['records'][] = $record;
            $this->save($store);

            return $record;
        });
    }

    public function update(int $id, array $data): ?array
    {
        $this->assertValid($data);

        return $this->change($id, [], $data);
    }

    public function updateIfMatches(int $id, array $expected, array $data): ?array
    {
        // Also rejects an empty $expected, which would silently be a plain update.
        $this->assertValid($expected);
        $this->assertValid($data);

        return $this->change($id, $expected, $data);
    }

    /**
     * The read, both checks and the write all happen under one exclusive lock.
     *
     * @param array<string, scalar|null> $expected
     * @param array<string, scalar|null> $data
     * @return array<string, mixed>|null
     */
    private function change(int $id, array $expected, array $data): ?array
    {
        return $this->locked(LOCK_EX, function () use ($id, $expected, $data): ?array {
            $store = $this->load();
            $index = $this->indexOf($store['records'], $id);

            if ($index === null) {
                return null;
            }

            $current = $store['records'][$index];

            foreach ($expected as $field => $value) {
                if (($current[$field] ?? null) !== $value) {
                    throw new ConflictException('The record was changed by another request.');
                }
            }

            $record = array_replace($current, $data);
            $this->assertUnique($record, $store['records']);
            $store['records'][$index] = $record;
            $this->save($store);

            return $record;
        });
    }

    public function delete(int $id): bool
    {
        return $this->locked(LOCK_EX, function () use ($id): bool {
            $store = $this->load();
            $index = $this->indexOf($store['records'], $id);

            if ($index === null) {
                return false;
            }

            array_splice($store['records'], $index, 1);
            $this->save($store);

            return true;
        });
    }

    /**
     * @param array<string, mixed>       $record  The record about to be written
     * @param list<array<string, mixed>> $records The records currently stored
     */
    private function assertUnique(array $record, array $records): void
    {
        foreach ($this->unique as $fields) {
            $key = $this->uniqueKey($record, $fields);

            if ($key === null) {
                continue;
            }

            foreach ($records as $other) {
                if ($other['id'] !== $record['id'] && $this->uniqueKey($other, $fields) === $key) {
                    throw new DuplicateValueException($fields);
                }
            }
        }
    }

    /**
     * The values of a constraint in comparable form, or null if any of them is null.
     *
     * @param array<string, mixed> $record
     * @param list<string>         $fields
     * @return list<scalar>|null
     */
    private function uniqueKey(array $record, array $fields): ?array
    {
        $key = [];

        foreach ($fields as $field) {
            $value = $record[$field] ?? null;

            if ($value === null) {
                return null;
            }

            $key[] = is_string($value) ? mb_strtolower($value, 'UTF-8') : $value;
        }

        return $key;
    }

    /** @param list<array<string, mixed>> $records */
    private function indexOf(array $records, int $id): ?int
    {
        foreach ($records as $index => $record) {
            if ($record['id'] === $id) {
                return $index;
            }
        }

        return null;
    }

    private function locked(int $mode, Closure $operation): mixed
    {
        // The second is_dir() covers another process creating the folder first.
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new StorageException("Cannot create storage folder {$this->directory}");
        }

        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            throw new StorageException("Cannot open lock file {$this->lockFile}");
        }

        try {
            if (!flock($handle, $mode)) {
                throw new StorageException("Cannot lock {$this->lockFile}");
            }

            return $operation();
        } finally {
            // Closing the file also releases the lock.
            fclose($handle);
        }
    }

    /**
     * Reads and checks the whole file. Anything unexpected throws, so a damaged file
     * is never treated as empty and then overwritten.
     *
     * @return array{nextId: int, records: list<array<string, mixed>>}
     */
    private function load(): array
    {
        // A collection that was never written is empty.
        if (!file_exists($this->file)) {
            return ['nextId' => 1, 'records' => []];
        }

        $json = is_file($this->file) ? @file_get_contents($this->file) : false;
        if ($json === false) {
            throw new StorageException("Cannot read {$this->file}");
        }

        try {
            $store = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new StorageException("Invalid JSON in {$this->file}", 0, $e);
        }

        $nextId = $store['nextId'] ?? null;
        $records = $store['records'] ?? null;

        if (!is_int($nextId) || $nextId < 1 || !is_array($records) || !array_is_list($records)) {
            throw new StorageException("Unexpected structure in {$this->file}");
        }

        $seen = [];

        foreach ($records as $record) {
            $id = is_array($record) ? ($record['id'] ?? null) : null;

            if (!is_int($id) || $id < 1 || $id >= $nextId || isset($seen[$id])) {
                throw new StorageException("Missing, duplicate or out of range id in {$this->file}");
            }

            $seen[$id] = true;
        }

        return ['nextId' => $nextId, 'records' => $records];
    }

    /** @param array{nextId: int, records: list<array<string, mixed>>} $store */
    private function save(array $store): void
    {
        $json = json_encode(
            $store,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );

        // Same folder as the target: rename is only atomic within one filesystem.
        $temporary = $this->file . '.' . bin2hex(random_bytes(6)) . '.tmp';

        try {
            $handle = @fopen($temporary, 'x');
            if ($handle === false) {
                throw new StorageException("Cannot create a file in {$this->directory}");
            }

            // fsync makes sure the content is on disk before it replaces the old file.
            $written = @fwrite($handle, $json) === strlen($json) && fflush($handle) && fsync($handle);
            fclose($handle);

            if (!$written || !@rename($temporary, $this->file)) {
                throw new StorageException("Cannot write {$this->file}");
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * Allows only what a database row could hold.
     *
     * @param array<mixed> $data
     */
    private function assertValid(array $data): void
    {
        if ($data === []) {
            throw new InvalidArgumentException('A record needs at least one field.');
        }

        foreach ($data as $field => $value) {
            if (!is_string($field) || !preg_match(self::NAME_PATTERN, $field)) {
                throw new InvalidArgumentException("Invalid field name: $field");
            }

            if (strtolower($field) === 'id') {
                throw new InvalidArgumentException('The repository assigns ids; "id" cannot be set.');
            }

            $valid = match (true) {
                $value === null, is_bool($value), is_int($value) => true,
                is_float($value) => is_finite($value),
                is_string($value) => preg_match('//u', $value) === 1, // valid UTF-8
                default => false,
            };

            if (!$valid) {
                throw new InvalidArgumentException("Invalid value for field: $field");
            }
        }
    }
}
