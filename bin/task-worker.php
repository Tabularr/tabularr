<?php

declare(strict_types=1);

use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskCatalogTable;
use App\Tasks\Execution\TaskWorkerRunner;

require_once __DIR__ . '/_cli_bootstrap.php';

[, $container] = cli_boot([
    'write-log-file' => true,   // a worker with no log file is a worker you cannot debug
    'formatting' => false,  // no terminal in background worker
]);

// runtime.tasks follows the registry, so a query over jobs can read task labels.
/** @var TaskCatalogTable $taskCatalogTable */
$taskCatalogTable = $container->get(TaskCatalogTable::class);
/** @var ResultHandler $resultHandler */
$resultHandler = $container->get(ResultHandler::class);
$taskCatalogTable->sync()->log($resultHandler, 'task-worker');

/** @var TaskWorkerRunner $runner */
$runner = $container->get(TaskWorkerRunner::class);

/** @var string[] $argv */
$argv = $GLOBALS['argv'] ?? [];

// Reads the job id from argv[1], runs the job, installs the orphan-finalize shutdown guard
// and logs the outcome.
exit($runner->run($argv));
