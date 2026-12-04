<?php

declare(strict_types=1);

/**
 * Checks script task files in the data root's `tasks/` folder.
 *
 *     php bin/script-task-probe.php <file name>  checks one file and prints its answer
 *     php bin/script-task-probe.php unanswered   checks each file with no recorded answer
 *     php bin/script-task-probe.php every-file   checks every file, answered or not
 *
 * The first form is the probe's child. It applies the file's shape check, requires the file,
 * reads its `#[Task]` attribute and prints the answer as the last line of its output, one JSON
 * object. Before it looks at the file it prints the line its parent times the file from. A refused file is an answer, so it exits 0, and a file that dies while loading ends
 * the process, which the parent reads as the file's error. The second form runs one such child
 * per file and records the answers in `script_tasks`, and the third does so for every file. See
 * {@see \App\Tasks\Scripts\ScriptTaskProbe}.
 *
 * While `script_tasks_enabled` is off in config.json, every form reads nothing and exits 1.
 *
 * Exit codes: 0 = answered or checked, 1 = the check could not run, 2 = bad arguments.
 */

use App\Config\AppDataRoot;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Utils\ResultHandler;
use App\Tasks\Scripts\ScriptTaskInspector;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Tasks\Scripts\ScriptTaskProbe;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskProbeLauncher;
use App\Tasks\Scripts\ScriptTaskProbeRun;

require_once __DIR__ . '/_cli_bootstrap.php';

// FrankenPHP's php-cli puts its own name before the script in some versions, so the arguments
// are the ones after the script's own path.
$arguments = $GLOBALS['argv'] ?? [];
$arguments = is_array($arguments) ? array_values($arguments) : [];
$scriptAt = 0;
foreach ($arguments as $index => $argument) {
    if (is_string($argument) && basename($argument) === basename(__FILE__)) {
        $scriptAt = $index;
        break;
    }
}
$arguments = array_values(array_filter(array_slice($arguments, $scriptAt + 1), is_string(...)));

$everyFile = $arguments === ScriptTaskProbeLauncher::EVERY_FILE;
$checksFolder = $everyFile || $arguments === ScriptTaskProbeLauncher::UNANSWERED_FILES;
if (!$checksFolder && (count($arguments) !== 1 || $arguments[0] === '')) {
    fwrite(STDERR, "Usage: php bin/script-task-probe.php <file name> | unanswered | every-file\n");
    exit(2);
}

[, $container] = cli_boot();
/** @var ResultHandler $resultHandler */
$resultHandler = $container->get(ResultHandler::class);

/** @var ScriptTaskMasterSwitch $masterSwitch */
$masterSwitch = $container->get(ScriptTaskMasterSwitch::class);
if (!$masterSwitch->isOn()) {
    fwrite(STDERR, ScriptTaskMasterSwitch::OFF_REQUEST . PHP_EOL);
    exit(1);
}

if ($checksFolder) {
    /** @var ScriptTaskProbeRun $run */
    $run = $container->get(ScriptTaskProbeRun::class);
    $checked = $run->run($everyFile)->log($resultHandler, 'script-task-probe');
    fwrite(STDOUT, $checked->getMessage() . PHP_EOL);
    exit($checked->isFailure() ? 1 : 0);
}

$fileName = $arguments[0];
/** @var ScriptTaskInspector $inspector */
$inspector = $container->get(ScriptTaskInspector::class);
$folder = new HandFilledFolder(AppDataRoot::tasksDir());
fwrite(STDOUT, ScriptTaskProbe::STARTED . PHP_EOL);
$inspection = $inspector->inspect($folder, $fileName)->log($resultHandler, 'script-task-probe');
$fingerprint = $folder->fingerprint($fileName);

$answer = $inspection->isSuccess()
    ? ScriptTaskProbeAnswer::accepted($inspection->getValue())
    : ScriptTaskProbeAnswer::refused($fileName, $fingerprint->isSuccess() ? $fingerprint->getValue() : null, $inspection->getMessage());
fwrite(STDOUT, PHP_EOL . $answer->toJson() . PHP_EOL);
exit(0);
