<?php

/** Usage: php writer.php <directory> <start-file> create|update|unique|approve|throttle <writer-number> <times> */

declare(strict_types=1);

use App\Core\Auth\TooManyAttemptsException;
use App\Core\Autoloader;
use App\Core\Storage\ConflictException;
use App\Core\Storage\JsonRepository;
use App\Modules\Auth\Services\LoginThrottle;
use App\Modules\Repositories;

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__, 2) . '/src/Core/Autoloader.php';
Autoloader::register('App\\', dirname(__DIR__, 2) . '/src');

[, $directory, $startFile, $mode, $writer, $times] = $argv;
$repository = new JsonRepository('items', $directory, unique: ['email']);

// Wait, so that all writers begin at the same moment.
while (!file_exists($startFile)) {
    usleep(1000);
    clearstatcache();
}

for ($i = 1; $i <= (int) $times; $i++) {
    if ($mode === 'create') {
        $repository->create(['writer' => (int) $writer, 'n' => $i]);
    } elseif ($mode === 'update') {
        // Each writer changes its own field of the same record.
        $repository->update(1, ["field$writer" => $i]);
    } elseif ($mode === 'throttle') {
        $repositories = new Repositories($directory);
        try {
            (new LoginThrottle($repositories->loginAttempts(), $repositories->integrityLock()))
                ->attempt('a@example.com', '192.0.2.1');
            echo 'won ';
        } catch (TooManyAttemptsException) {
            echo 'lost ';
        }
    } else {
        // Every writer attempts the same thing; only one may succeed.
        try {
            $mode === 'unique'
                ? $repository->create(['email' => "user$i@example.com"])
                : $repository->updateIfMatches($i, ['status' => 'NEW'], ['status' => 'DONE', 'by' => (int) $writer]);
            echo 'won ';
        } catch (ConflictException) {
            echo 'lost ';
        }
    }
}
