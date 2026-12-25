<?php

declare(strict_types=1);

namespace App\Modules\Auth\Services;

use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Patterns;
use SensitiveParameter;

/**
 * Opaque tokens. The client holds 32 random bytes; storage holds only their
 * SHA-256 hash, so a leaked sessions file cannot be used to sign in.
 */
final class SessionService
{
    public const LIFETIME_SECONDS = 86400;

    public function __construct(private readonly RepositoryInterface $sessions)
    {
    }

    /** @return array{token: string, expiresAt: string} The only time the raw token exists here */
    public function issue(int $userId): array
    {
        $this->removeExpired();

        $token = bin2hex(random_bytes(32));
        $now = time();
        $expiresAt = date(DATE_ATOM, $now + self::LIFETIME_SECONDS);

        $this->sessions->create([
            'tokenHash' => hash('sha256', $token),
            'userId' => $userId,
            'createdAt' => date(DATE_ATOM, $now),
            'expiresAt' => $expiresAt,
            'revokedAt' => null,
        ]);

        return ['token' => $token, 'expiresAt' => $expiresAt];
    }

    /** @return array<string, mixed>|null The session, unless unknown, expired or revoked */
    public function findActive(#[SensitiveParameter] string $token): ?array
    {
        if (preg_match(Patterns::TOKEN, $token) !== 1) {
            return null;
        }

        $hash = hash('sha256', $token);

        foreach ($this->sessions->findAll() as $session) {
            if (hash_equals($session['tokenHash'], $hash)) {
                return $session['revokedAt'] === null && !$this->isExpired($session) ? $session : null;
            }
        }

        return null;
    }

    public function revoke(int $sessionId): void
    {
        $this->sessions->update($sessionId, ['revokedAt' => date(DATE_ATOM)]);
    }

    public function revokeAllFor(int $userId): void
    {
        foreach ($this->sessions->findAll() as $session) {
            if ($session['userId'] === $userId && $session['revokedAt'] === null) {
                $this->revoke($session['id']);
            }
        }
    }

    /** Keeps the file from growing forever; an expired session can never be used again. */
    private function removeExpired(): void
    {
        foreach ($this->sessions->findAll() as $session) {
            if ($this->isExpired($session)) {
                $this->sessions->delete($session['id']);
            }
        }
    }

    /** @param array<string, mixed> $session */
    private function isExpired(array $session): bool
    {
        return strtotime($session['expiresAt']) <= time();
    }
}
