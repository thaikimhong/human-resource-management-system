<?php

declare(strict_types=1);

use App\Core\Autoloader;
use App\Core\Env;
use App\Core\ErrorHandler;
use App\Core\Router;
use App\Modules\Repositories;

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/src/Core/Autoloader.php';
Autoloader::register('App\\', BASE_PATH . '/src');

// Registered first, so that failures in the steps below are also handled.
ErrorHandler::register(BASE_PATH . '/storage/logs/app.log');

Env::load(BASE_PATH . '/.env');
$config = require BASE_PATH . '/config/app.php';

date_default_timezone_set($config['timezone']);

$router = new Router();
(require BASE_PATH . '/routes/api.php')($router, new Repositories($config['storage_path']), loginLimit: $config['login_limit']);

return $router;
