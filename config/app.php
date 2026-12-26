<?php

declare(strict_types=1);

use App\Core\Env;

// Anything but a whole number becomes 0, which LoginThrottle refuses.
$number = static fn (string $key, int $default): int => (int) filter_var(Env::get($key, (string) $default), FILTER_VALIDATE_INT);

return [
    'name' => 'HRMS API',
    'timezone' => Env::get('APP_TIMEZONE', 'Asia/Phnom_Penh'),
    'storage_path' => dirname(__DIR__) . '/storage/data',
    'login_limit' => [
        'maxAttempts' => $number('LOGIN_MAX_ATTEMPTS', 5),
        'windowSeconds' => $number('LOGIN_WINDOW_SECONDS', 900),
        'lockoutSeconds' => $number('LOGIN_LOCKOUT_SECONDS', 900),
    ],
];
