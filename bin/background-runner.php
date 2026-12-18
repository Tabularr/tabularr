<?php

declare(strict_types=1);

use App\Backup\StoppedBackups;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundRunner;
use App\Core\Database\PageCacheCeiling;
use App\Core\Files\EndedOutputTemps;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\FileNameIndexPause;
use App\Tasks\Execution\TaskCatalogTable;
use App\Tasks\Execution\TaskPresetBuiltInSync;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Naming\GeneratedNameSync;

require_once __DIR__ . '/_cli_bootstrap.php';

[, $container] = cli_boot([
    'write-log-file' => true,
    'formatting' => false,  // no terminal in the detached background process
]);

// The runner never draws the folder view its library cache setting is sized for, and SQLite keeps
// every page it read until the ceiling is reached, so the runner holds its own cache low before its
// start-up work reads the library. See SettingsRegistry::BACKGROUND_RUNNER_CACHE_MB.
/** @var PageCacheCeiling $pageCache */
$pageCache = $container->get(PageCacheCeiling::class);
$pageCache->holdPageCacheTo(SettingsRegistry::BACKGROUND_RUNNER_CACHE_MB);

// The built-in task presets follow the tasks that declare them before a schedule launches one.
/** @var TaskPresetBuiltInSync $builtInPresets */
$builtInPresets = $container->get(TaskPresetBuiltInSync::class);
/** @var ResultHandler $resultHandler */
$resultHandler = $container->get(ResultHandler::class);
$builtInPresets->sync()->log($resultHandler, 'background-runner');

// Every name Tabularr made from a task's label follows the label before a schedule names one.
/** @var GeneratedNameSync $generatedNames */
$generatedNames = $container->get(GeneratedNameSync::class);
$generatedNames->sync()->log($resultHandler, 'background-runner');

// runtime.tasks follows the registry, so a query over jobs can read task labels, and the task
// definitions file follows the task classes, so a worker this runner starts reads only the class
// of its run. The web server does the same when it boots.
/** @var TaskCatalogTable $taskCatalog */
$taskCatalog = $container->get(TaskCatalogTable::class);
$taskCatalog->sync()->log($resultHandler, 'background-runner');

// The start settled the rows stopped backups left, all but those whose whole file needs the
// integrity check, which reads every page. This process checks them, off the web's start.
/** @var StoppedBackups $stoppedBackups */
$stoppedBackups = $container->get(StoppedBackups::class);
$stoppedBackups->settle()->log($resultHandler, 'background-runner');

// A library scan whose process died while it had the index of the file names set aside left the
// index out of step, so this start builds it while no scan runs. The search finds every file
// meanwhile, through their names. See FileNameIndexPause.
/** @var ActiveLibraryScans $activeScans */
$activeScans = $container->get(ActiveLibraryScans::class);
$scanning = $activeScans->any()->log($resultHandler, 'background-runner');
if ($scanning->isSuccess() && $scanning->getValue() === false) {
    /** @var FileNameIndexPause $fileNameIndex */
    $fileNameIndex = $container->get(FileNameIndexPause::class);
    $fileNameIndex->rebuildIfSetAside()->log($resultHandler, 'background-runner');
}

// A worker that a signal, a crash, or a stop of Tabularr ended left the output it was writing in
// the hidden .tmp folder beside the file, as large as the file. This start removes every such
// output the ledger recorded for a process that has ended. See EndedOutputTemps.
/** @var EndedOutputTemps $endedOutputs */
$endedOutputs = $container->get(EndedOutputTemps::class);
$removedOutputs = $endedOutputs->removeOutputsOfEndedProcesses();
if ($removedOutputs > 0) {
    /** @var LoggerInterface $logger */
    $logger = $container->get(LoggerInterface::class);
    $logger->info(sprintf('Removed %s that stopped task runs left unfinished.', CountFormatter::withNoun($removedOutputs, 'output file', 'output files')), LogCategory::forClass(EndedOutputTemps::class));
}

/** @var BackgroundRunner $runner */
$runner = $container->get(BackgroundRunner::class);

// The app's one always-on background process. It acquires the leader lease and then runs
// both duties in a single loop: firing due schedules through the task engine, and turning
// filesystem events into targeted scans. Neither duty executes work, both enqueue, and
// short-lived task workers do the rest. It spawns a successor and exits on the memory or
// uptime cap.
exit($runner->run());
