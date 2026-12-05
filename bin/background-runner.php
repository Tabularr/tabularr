<?php

declare(strict_types=1);

use App\Backup\StoppedBackups;
use App\Core\Background\BackgroundRunner;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\FileNameIndexPause;
use App\Tasks\Execution\TaskPresetBuiltInSync;
use App\Tasks\Jobs\ActiveLibraryScans;

require_once __DIR__ . '/_cli_bootstrap.php';

[, $container] = cli_boot([
    'write-log-file' => true,
    'formatting' => false,  // no terminal in the detached background process
]);

// The built-in task presets follow the tasks that declare them before a schedule launches one.
/** @var TaskPresetBuiltInSync $builtInPresets */
$builtInPresets = $container->get(TaskPresetBuiltInSync::class);
/** @var ResultHandler $resultHandler */
$resultHandler = $container->get(ResultHandler::class);
$builtInPresets->sync()->log($resultHandler, 'background-runner');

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

/** @var BackgroundRunner $runner */
$runner = $container->get(BackgroundRunner::class);

// The app's one always-on background process. It acquires the leader lease and then runs
// both duties in a single loop: firing due schedules through the task engine, and turning
// filesystem events into targeted scans. Neither duty executes work, both enqueue, and
// short-lived task workers do the rest. It spawns a successor and exits on the memory or
// uptime cap.
exit($runner->run());
