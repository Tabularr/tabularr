<?php

declare(strict_types=1);

/*
 * One process of ConcurrencyStressTest, on the data root TABULARR_DATA_DIR names.
 *
 *   seed <files> <jobs>     registers half the files in the library and queues <jobs> jobs on them
 *   work <seconds> <rounds> runs <rounds> jobs of its own, then claims queued jobs until none is left
 *   die                     takes a job, its lock, and a file, and ends without letting them go
 *
 * Tests\Support\Tasks\ConcurrencyStressWorker does the work.
 */

use App\Core\Database\MainDatabase;
use App\Library\Services\LibraryConfigSyncService;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveAssTagsFromSrtFiles;
use Tests\Support\Tasks\ConcurrencyStressWorker;

$arguments = array_values(array_filter(array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1), is_string(...)));
$GLOBALS['argv'] = ['concurrency-stress-child'];
require dirname(__DIR__, 3) . '/bin/_cli_bootstrap.php';
[, $container] = cli_boot(['write-log-file' => false, 'formatting' => false]);

$registry = $container->get(TaskRegistry::class);
$queue = $container->get(TaskQueueRepository::class);
$lifecycle = $container->get(TaskJobLifecycleRepository::class);
$gate = $container->get(QueuedJobGate::class);
$main = $container->get(MainDatabase::class);
$sync = $container->get(LibraryConfigSyncService::class);
if (!$registry instanceof TaskRegistry || !$queue instanceof TaskQueueRepository || !$lifecycle instanceof TaskJobLifecycleRepository
    || !$gate instanceof QueuedJobGate || !$main instanceof MainDatabase || !$sync instanceof LibraryConfigSyncService) {
    fwrite(STDERR, "A service did not resolve\n");
    exit(2);
}

// Three tasks that change files, so queued jobs of different tasks run at once.
$taskKeys = [];
$snapshots = [];
foreach ([FixSubtitleFiles::class, CleanSubtitleFiles::class, RemoveAssTagsFromSrtFiles::class] as $class) {
    $key = $registry->keyFor($class);
    $definition = $registry->get($key);
    if ($definition === null) {
        fwrite(STDERR, "A task is not registered\n");
        exit(2);
    }
    $taskKeys[] = $key;
    $snapshots[$key] = $definition->getResultSnapshot();
}

$worker = new ConcurrencyStressWorker((string) getenv('TABULARR_DATA_DIR'), $main->getDb(), $queue, $lifecycle, $gate, $taskKeys, $snapshots);

if (($arguments[0] ?? '') === 'seed') {
    $seeded = $sync->syncFromConfigIfNeeded()->isFailure() ? null : $worker->seed((int) ($arguments[1] ?? 0), (int) ($arguments[2] ?? 0));
    if ($seeded === null || $seeded->isFailure()) {
        fwrite(STDERR, 'The seed failed: ' . ($seeded?->getMessage() ?? 'the libraries did not sync') . PHP_EOL);
        exit(1);
    }
    exit($seeded->getValue());
}

exit(match ($arguments[0] ?? '') {
    'die' => $worker->holdAndDie(),
    'work' => $worker->work((int) ($arguments[1] ?? 0), (int) ($arguments[2] ?? 0)),
    default => 2,
});
