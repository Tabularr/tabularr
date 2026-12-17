<?php

declare(strict_types=1);

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\PageCacheCeiling;
use App\Tasks\Execution\TaskWorkerRunner;

require_once __DIR__ . '/_cli_bootstrap.php';

[, $container] = cli_boot([
    'formatting' => false,  // no terminal in background worker
]);

// The worker never draws the folder view the Automatic library cache size is sized for, so while
// the size is Automatic it holds its own cache lower before its run reads the library. A size a
// person set is followed as it is. See SettingsRegistry::TASK_WORKER_CACHE_MB.
/** @var Config $config */
$config = $container->get(Config::class);
if ($config->libraryCacheSizeIsAutomatic()) {
    /** @var PageCacheCeiling $pageCache */
    $pageCache = $container->get(PageCacheCeiling::class);
    $pageCache->holdPageCacheTo(SettingsRegistry::TASK_WORKER_CACHE_MB);
}

// The worker does not bring runtime.tasks up to the registry, because that reads every task
// class. The web server and the background runner, which start every run, do it when they boot,
// and write the task definitions this worker reads, so it loads only the class of each run.

/** @var TaskWorkerRunner $runner */
$runner = $container->get(TaskWorkerRunner::class);

/** @var string[] $argv */
$argv = $GLOBALS['argv'] ?? [];

// Reads the job id from argv[1], runs the job, installs the orphan-finalize shutdown guard
// and logs the outcome.
exit($runner->run($argv));
