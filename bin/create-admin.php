<?php

/**
 * Creates the first ADMIN, asking for every value. There are no defaults.
 * Run in a terminal:
 *   docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/create-admin.php
 */

declare(strict_types=1);

use App\Core\Autoloader;
use App\Core\Storage\ConflictException;
use App\Core\Validation\ValidationException;
use App\Modules\Auth\AdminProvisionerFactory;
use App\Modules\Repositories;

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

$profile = [
    'name' => $ask('Full name'),
    'email' => $ask('Email'),
    'password' => $ask('Password (8+ characters, with a letter and a digit)', hidden: true),
];

if ($ask('Repeat password', hidden: true) !== $profile['password']) {
    fwrite(STDERR, "The passwords do not match. Nothing was changed.\n");
    exit(1);
}

$department = $ask('Department name (created if new)');
$position = $ask('Position name (created if new)');
$salary = $ask('Base salary');
$profile['baseSalary'] = is_numeric($salary) ? (float) $salary : $salary;
$profile['hireDate'] = $ask('Hire date (YYYY-MM-DD)');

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

echo "Administrator {$admin['email']} created.\n";
