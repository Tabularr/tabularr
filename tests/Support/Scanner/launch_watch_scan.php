<?php

declare(strict_types=1);

/**
 * Launches a library scan as the watcher does, for
 * {@see \Tests\Integration\Library\Scanner\ScanConvergencePropertyTest}: its folders, the files its
 * events named, the watch trigger, and the plain scan's gates.
 *
 * Usage: launch_watch_scan.php <JSON {"folders": [...], "files": [...]}>
 */

use App\Core\Utils\Json;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

require_once dirname(__DIR__, 3) . '/bin/_cli_bootstrap.php';

$input = Json::decodeArrayOrEmpty((string) ($argv[1] ?? ''));

[, $container] = cli_boot([
    'write-log-file' => true,
    'formatting' => false,
]);

/** @var TaskHandler $handler */
$handler = $container->get(TaskHandler::class);
/** @var TaskRegistry $registry */
$registry = $container->get(TaskRegistry::class);

$launch = $handler->launch([
    'task_key'                       => $registry->scanKeyFor('scan'),
    'target_paths'                   => $input['folders'] ?? [],
    'trigger_source'                 => 'watch',
    'scan_gates'                     => 'scan',
    TaskHandler::WATCHED_FILES_INPUT => $input['files'] ?? [],
]);

fwrite(STDOUT, $launch->getMessage() . "\n");
exit($launch->isFailure() ? 1 : 0);
