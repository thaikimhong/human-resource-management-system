<?php

declare(strict_types=1);

namespace App\Core\Storage;

use Closure;

/**
 * One exclusive lock shared by all collections in a storage folder.
 *
 * Lock order, to rule out deadlocks: this lock first, then a repository's own
 * lock. Repositories never take this one.
 */
final class FileIntegrityLock implements IntegrityLock
{
    /** @var array<string, true> Lock files this process holds. */
    private static array $held = [];

    private readonly string $lockFile;

    public function __construct(private readonly string $directory)
    {
        // Collection names start with a letter, so this cannot clash with one.
        $this->lockFile = "$directory/_integrity.lock";
    }

    public function run(Closure $operation): mixed
    {
        // Locking the same file twice from one process would wait for itself forever.
        if (isset(self::$held[$this->lockFile])) {
            return $operation();
        }

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new StorageException("Cannot create storage folder {$this->directory}");
        }

        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            throw new StorageException("Cannot open lock file {$this->lockFile}");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new StorageException("Cannot lock {$this->lockFile}");
            }

            self::$held[$this->lockFile] = true;

            return $operation();
        } finally {
            unset(self::$held[$this->lockFile]);
            // Closing the file also releases the lock.
            fclose($handle);
        }
    }
}
