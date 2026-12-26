<?php

/**
 * Creates the data the application needs. Safe to run again.
 * Run: docker compose exec -u www-data web php /var/www/html/human-resource-management-system/bin/seed.php
 */

declare(strict_types=1);

use App\Core\Autoloader;
use App\Modules\Auth\AdminProvisionerFactory;
use App\Modules\Repositories;
use App\Modules\Role\RoleSeeder;

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__) . '/src/Core/Autoloader.php';
Autoloader::register('App\\', dirname(__DIR__) . '/src');

$config = require dirname(__DIR__) . '/config/app.php';
// A different folder may be given, for tests.
$repositories = new Repositories($argv[1] ?? $config['storage_path']);
$created = (new RoleSeeder($repositories->roles(), $repositories->integrityLock()))->seed();

echo $created === [] ? "Roles already exist.\n" : 'Created roles: ' . implode(', ', $created) . "\n";

if (!AdminProvisionerFactory::create($repositories)->adminExists()) {
    echo "There is no administrator yet. Next, run bin/create-admin.php.\n";
}
