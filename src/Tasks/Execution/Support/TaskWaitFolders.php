<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Utils\PathNormalizer;
use App\Library\Cleanup\TrashLocations;
use App\Library\Scanner\ScanWalkRecord;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;

/**
 * The folders the background runner asks about for a running job whose worker went quiet.
 *
 * They are the folders its targets live in, as {@see TaskTargetWait::foldersToAsk()} names
 * them, and the folders the trash lives in for a task whose definition reads the trash with no
 * target, as Clean Up Tabularr Data and Measure Folder Sizes do. A trash share that goes silent while
 * such a task walks it is then named. A job with no target whose worker is walking a library,
 * as a plain scan does, adds the library path the walk is in, as {@see ScanWalkRecord} holds it,
 * so a share cut while the walk is inside it is named too.
 *
 * The run's list is read a path at a time, see {@see TaskJob::eachTargetPath()}.
 */
final class TaskWaitFolders
{
    public function __construct(
        private readonly TaskTargetWait $targetWait,
        private readonly TaskRegistry   $tasks,
        private readonly TrashLocations $trashLocations,
        private readonly ScanWalkRecord $walks,
    ) {}

    /** @return list<string> */
    public function forJob(TaskJob $job): array
    {
        // The list is handed over a path at a time, because a run's list can be as long as a move of
        // 200,000 files, and the background runner that asks this has far less memory than that list.
        $folders = $this->targetWait->foldersToAskOf(static function (\Closure $each) use ($job): void {
            $job->eachTargetPath($each);
        });
        if ($folders === []) {
            $walking = $this->walks->libraryPathOf($job->workerPid ?? 0, $job->workerStartMark);
            $folders = $walking === null ? [] : [$walking];
        }
        if ($this->tasks->get($job->taskKey)?->readsTrash() !== true) {
            return $folders;
        }

        $unique = [];
        foreach ([...$folders, ...$this->trashLocations->foldersHoldingTrash()] as $folder) {
            $unique[PathNormalizer::onDiskKey($folder)] ??= $folder;
        }

        return array_values($unique);
    }
}
