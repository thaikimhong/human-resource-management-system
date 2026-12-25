<?php

declare(strict_types=1);

namespace App\Core\Auth;

use App\Core\Request;

/** Who is making the current request. Read from storage on every request. */
final class AuthenticatedUser
{
    public function __construct(
        public readonly int $id,
        public readonly string $role,
        public readonly int $sessionId,
    ) {
    }

    /** Fails closed: a route that was left without authentication answers 401. */
    public static function of(Request $request): self
    {
        $user = $request->attribute(self::class);

        return $user instanceof self ? $user : throw new AuthenticationException();
    }
}
