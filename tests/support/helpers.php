<?php

/** Shared by the storage tests. */

declare(strict_types=1);

function tempStorage(): string
{
    static $folders = [];

    if ($folders === []) {
        register_shutdown_function(static function () use (&$folders): void {
            foreach ($folders as $folder) {
                array_map(unlink(...), array_filter(glob("$folder/*"), is_file(...)));
                array_map(rmdir(...), glob("$folder/*"));
                if (is_dir($folder)) {
                    rmdir($folder);
                }
            }
        });
    }

    return $folders[] = dirname(__DIR__) . '/storage/test-' . bin2hex(random_bytes(6));
}

/** Runs several writer processes at once and waits for all of them. */
function writeConcurrently(string $folder, string $mode, int $writers, int $times): string
{
    $start = "$folder/start";
    $processes = [];

    for ($writer = 1; $writer <= $writers; $writer++) {
        $command = [PHP_BINARY, __DIR__ . '/writer.php', $folder, $start, $mode, (string) $writer, (string) $times];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes];
    }

    touch($start);

    $errors = '';
    $printed = '';
    foreach ($processes as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]);
        $printed .= $output;
        $output .= stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            $errors .= $output;
        }
    }

    assertSame('', $errors);

    return $printed;
}
