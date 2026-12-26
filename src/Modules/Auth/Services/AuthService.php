<?php

declare(strict_types=1);

namespace App\Modules\Auth\Services;

use App\Core\Auth\AuthenticatedUser;
use App\Core\Auth\AuthenticationException;
use App\Core\Storage\IntegrityLock;
use App\Core\Storage\RepositoryInterface;
use App\Core\Validation\Rule;
use App\Core\Validation\Validator;
use SensitiveParameter;

/** Signing in and out. TERMINATED users cannot do either; ACTIVE and PROBATION can. */
final class AuthService
{
    public function __construct(
        private readonly RepositoryInterface $users,
        private readonly RepositoryInterface $roles,
        private readonly SessionService $sessions,
        private readonly IntegrityLock $integrity,
        private readonly LoginThrottle $throttle,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @param string               $ip    The caller's address
     * @return array{token: string, tokenType: string, expiresAt: string, user: array<string, mixed>}
     */
    public function login(#[SensitiveParameter] array $input, string $ip): array
    {
        if (is_string($input['email'] ?? null)) {
            $input['email'] = trim($input['email']);
        }

        // No complexity rules here: they apply when a password is chosen.
        $data = Validator::validate($input, [
            'email' => [Rule::required(), Rule::email()],
            'password' => [Rule::required(), Rule::string()],
        ]);

        // Refuses a locked-out caller before the password is looked at.
        $this->throttle->attempt($data['email'], $ip);

        $user = $this->findByEmail($data['email']);

        if (!$this->passwordMatches($data['password'], $user) || !$this->mayUseAccount($user)) {
            throw $this->invalidCredentials();
        }

        // Inside the lock, so that a termination or password change cannot slip in
        // between checking the account and creating the session.
        $signedIn = $this->integrity->run(function () use ($user): array {
            $current = $this->users->findById($user['id']);

            if (!$this->mayUseAccount($current) || $current['password'] !== $user['password']) {
                throw $this->invalidCredentials();
            }

            $session = $this->sessions->issue($current['id']);

            return [
                'token' => $session['token'],
                'tokenType' => 'Bearer',
                'expiresAt' => $session['expiresAt'],
                'user' => $this->profile($current),
            ];
        });

        $this->throttle->clear($data['email'], $ip);

        return $signedIn;
    }

    /** @param string|null $header The Authorization header */
    public function authenticate(#[SensitiveParameter] ?string $header): AuthenticatedUser
    {
        if (!preg_match('/^Bearer +(\S+)$/iD', $header ?? '', $found)) {
            throw new AuthenticationException();
        }

        $session = $this->sessions->findActive($found[1]);
        $user = $session === null ? null : $this->users->findById($session['userId']);
        $role = $this->mayUseAccount($user) ? $this->roles->findById($user['roleId'] ?? 0) : null;

        if ($role === null) {
            throw new AuthenticationException('The token is invalid or has expired.');
        }

        return new AuthenticatedUser($user['id'], $role['name'], $session['id']);
    }

    public function logout(AuthenticatedUser $actor): void
    {
        $this->sessions->revoke($actor->sessionId);
    }

    /** @return array<string, mixed> */
    public function currentUser(AuthenticatedUser $actor): array
    {
        $user = $this->users->findById($actor->id) ?? throw new AuthenticationException();

        return $this->profile($user);
    }

    /** @return array<string, mixed>|null */
    private function findByEmail(string $email): ?array
    {
        $email = mb_strtolower($email, 'UTF-8');

        foreach ($this->users->findAll() as $user) {
            if (mb_strtolower($user['email'], 'UTF-8') === $email) {
                return $user;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $user */
    private function passwordMatches(#[SensitiveParameter] string $password, ?array $user): bool
    {
        // bcrypt would ignore the extra bytes and accept a longer password.
        if (strlen($password) > 72 || str_contains($password, "\0")) {
            return false;
        }

        if ($user === null) {
            // Costs about as much as verifying, so the response time does not reveal
            // whether the email exists.
            password_hash($password, PASSWORD_DEFAULT);

            return false;
        }

        return password_verify($password, $user['password'] ?? '');
    }

    /** @param array<string, mixed>|null $user */
    private function mayUseAccount(?array $user): bool
    {
        return $user !== null && in_array($user['status'] ?? null, ['ACTIVE', 'PROBATION'], true);
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed> The user without the password hash, plus the role name
     */
    private function profile(array $user): array
    {
        unset($user['password']);
        $user['role'] = $this->roles->findById($user['roleId'] ?? 0)['name'] ?? null;

        return $user;
    }

    private function invalidCredentials(): AuthenticationException
    {
        return new AuthenticationException('Invalid email or password.');
    }
}
