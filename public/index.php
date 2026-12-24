<?php

declare(strict_types=1);

// Single entry point of the API.
$router = require dirname(__DIR__) . '/bootstrap/app.php';

$router->dispatch(App\Core\Request::fromGlobals())->send();
