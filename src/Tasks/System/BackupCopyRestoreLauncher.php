<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Launches Restore Backup Copy for one `task_trash_copies` row. The target is the path the copy
 * goes to, so the launch passes the library and write checks every launch passes, and the job
 * waits for any other job changing that file.
 */
final class BackupCopyRestoreLauncher
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<mixed> The task engine's launch answer, with `job_id`. */
    public function launch(int $copyId, string $path, string $triggerSource): Result
    {
        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(BackupCopyRestoreSystemTask::class),
            'options'        => ['restore_copy_id' => $copyId],
            'target_paths'   => [$path],
            'trigger_source' => $triggerSource,
        ])->log($this->resultHandler, __METHOD__);
    }

    /**
     * Queues the scan that updates the index for the folder a copy went back to.
     *
     * @return Result<mixed>
     */
    public function scanFolder(string $folder): Result
    {
        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->scanKeyFor('scan'),
            'target_paths'   => [$folder],
            'trigger_source' => 'auto',
        ])->log($this->resultHandler, __METHOD__);
    }
}
