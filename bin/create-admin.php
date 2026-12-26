<?php

/**
 * Creates the first ADMIN, asking for every value. There are no defaults.
 * Run in a terminal:
 *   docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/create-admin.php
 */

declare(strict_types=1);

use App\Core\Autoloader;
use App\Core\Storage\ConflictException;
use App\Core\Validation\Rule;
use App\Core\Validation\ValidationException;
use App\Core\Validation\Validator;
use App\Modules\Auth\AdminProvisionerFactory;
use App\Modules\Department\Services\DepartmentService;
use App\Modules\Position\Services\PositionService;
use App\Modules\Repositories;
use App\Modules\User\Services\UserService;

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__) . '/src/Core/Autoloader.php';
Autoloader::register('App\\', dirname(__DIR__) . '/src');

// Keeps the password out of any stack trace printed by an unexpected error.
ini_set('zend.exception_ignore_args', '1');

$config = require dirname(__DIR__) . '/config/app.php';
date_default_timezone_set($config['timezone']);

// A different folder may be given, for tests.
$provisioner = AdminProvisionerFactory::create(new Repositories($argv[1] ?? $config['storage_path']));

if ($provisioner->adminExists()) {
    fwrite(STDERR, "An administrator already exists. Nothing was changed.\n");
    exit(1);
}

$ask = static function (string $label, bool $hidden = false): string {
    echo "$label: ";
    // Stops the terminal showing what is typed. Not needed when input is piped.
    $hide = $hidden && stream_isatty(STDIN);

    if ($hide) {
        shell_exec('stty -echo');
    }

    try {
        $line = fgets(STDIN);
    } finally {
        if ($hide) {
            shell_exec('stty echo');
            echo "\n";
        }
    }

    if ($line === false) {
        fwrite(STDERR, "\nInput ended early. Nothing was changed.\n");
        exit(1);
    }

    return rtrim($line, "\r\n");
};

// A person can try again. Piped input cannot: the next line answers the next question.
$reject = static function (string $problem): void {
    fwrite(STDERR, "$problem\n");

    if (!stream_isatty(STDIN)) {
        fwrite(STDERR, "Nothing was changed.\n");
        exit(1);
    }
};

/** @param list<Rule> $rules Asks until the answer passes them. */
$askValid = static function (string $field, string $label, array $rules, bool $hidden = false) use ($ask, $reject): string|float {
    while (true) {
        $answer = $ask($label, $hidden);
        // Spaces can be part of a password.
        $value = $hidden ? $answer : trim($answer);

        if ($field === 'baseSalary' && is_numeric($value)) {
            $value = (float) $value;
        }

        try {
            return Validator::validate([$field => $value], [$field => $rules])[$field];
        } catch (ValidationException $e) {
            $reject("$field: {$e->errors[$field]}");
        }
    }
};

$rules = UserService::fieldRules();
$profile = [
    'name' => $askValid('name', 'Full name', $rules['name']),
    'email' => $askValid('email', 'Email', $rules['email']),
];

while (true) {
    $profile['password'] = $askValid('password', 'Password (8+ characters, with a letter and a digit)', $rules['password'], hidden: true);

    if ($ask('Repeat password', hidden: true) === $profile['password']) {
        break;
    }

    $reject('The passwords do not match.');
}

$department = $askValid('department', 'Department name (created if new)', [
    Rule::required(), Rule::maxLength(DepartmentService::NAME_MAX_LENGTH),
]);
$position = $askValid('position', 'Position name (created if new)', [
    Rule::required(), Rule::maxLength(PositionService::NAME_MAX_LENGTH),
]);
$profile['baseSalary'] = $askValid('baseSalary', 'Base salary', $rules['baseSalary']);
$profile['hireDate'] = $askValid('hireDate', 'Hire date (YYYY-MM-DD)', $rules['hireDate']);

try {
    $admin = $provisioner->create($profile, $department, $position);
} catch (ValidationException $e) {
    foreach ($e->errors as $field => $problem) {
        fwrite(STDERR, "$field: $problem\n");
    }
    exit(1);
} catch (ConflictException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

echo "Administrator {$admin['email']} created. Sign in with POST /api/v1/auth/login.\n";
