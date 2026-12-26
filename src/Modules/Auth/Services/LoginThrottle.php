<?php

declare(strict_types=1);

namespace App\Modules\Auth\Services;

use App\Core\Auth\TooManyAttemptsException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use Closure;
use InvalidArgumentException;

/**
 * Limits password guessing for one email from one IP address.
 *
 * An attempt is counted BEFORE its password is checked, and the count is removed
 * if the password was right. Counting afterwards would let any number of
 * simultaneous requests pass the check before the first failure was stored.
 *
 * One record per email and IP: {key, failures, expiresAt}. Until the limit is
 * reached, expiresAt ends the counting window; after that, it ends the lockout.
 */
final class LoginThrottle
{
    /** Expired records removed per attempt, so that one request never cleans up everything. */
    private const CLEANUP_LIMIT = 20;

    /** @var Closure(): int */
    private readonly Closure $clock;

    public function __construct(
        private readonly RepositoryInterface $attempts,
        private readonly IntegrityLock $integrity,
        private readonly int $maxAttempts = 5,
        private readonly int $windowSeconds = 900,
        private readonly int $lockoutSeconds = 900,
        ?Closure $clock = null,
    ) {
        // A mistyped setting must not silently switch the protection off.
        if ($maxAttempts < 1 || $windowSeconds < 1 || $lockoutSeconds < 1) {
            throw new InvalidArgumentException('Login limit settings must be positive whole numbers.');
        }

        $this->clock = $clock ?? time(...);
    }

    /**
     * Counts one attempt. Unknown emails are counted like real ones.
     *
     * @throws TooManyAttemptsException while locked out; this does not extend the lockout
     */
    public function attempt(string $email, string $ip): void
    {
        $key = $this->key($email, $ip);

        $this->integrity->run(function () use ($key): void {
            $now = ($this->clock)();
            $record = $this->find($key);
            $this->removeExpired($now, $key);

            $active = $record !== null && $record['expiresAt'] > $now;

            if ($active && $record['failures'] >= $this->maxAttempts) {
                throw new TooManyAttemptsException($record['expiresAt'] - $now);
            }

            $failures = $active ? $record['failures'] + 1 : 1;
            $expiresAt = match (true) {
                $failures >= $this->maxAttempts => $now + $this->lockoutSeconds,
                $active => $record['expiresAt'],
                default => $now + $this->windowSeconds,
            };
            $data = ['key' => $key, 'failures' => $failures, 'expiresAt' => $expiresAt];

            $record === null ? $this->attempts->create($data) : $this->attempts->update($record['id'], $data);
        });
    }

    /** Forgets the attempts, after a successful sign-in. */
    public function clear(string $email, string $ip): void
    {
        $this->integrity->run(function () use ($email, $ip): void {
            $record = $this->find($this->key($email, $ip));

            if ($record !== null) {
                $this->attempts->delete($record['id']);
            }
        });
    }

    /** A hash, so that the file does not collect email and IP addresses. */
    private function key(string $email, string $ip): string
    {
        return hash('sha256', mb_strtolower(trim($email), 'UTF-8') . "\0" . $ip);
    }

    /** @return array<string, mixed>|null */
    private function find(string $key): ?array
    {
        foreach ($this->attempts->findAll() as $record) {
            if ($record['key'] === $key) {
                return $record;
            }
        }

        return null;
    }

    private function removeExpired(int $now, string $keep): void
    {
        $removed = 0;

        foreach ($this->attempts->findAll() as $record) {
            if ($record['expiresAt'] <= $now && $record['key'] !== $keep) {
                $this->attempts->delete($record['id']);

                if (++$removed === self::CLEANUP_LIMIT) {
                    return;
                }
            }
        }
    }
}
