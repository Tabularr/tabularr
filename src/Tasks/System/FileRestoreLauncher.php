<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Launches Restore File Version for one ended file version. The target is the version's own path,
 * so the launch passes the library and write checks every launch passes, and the job waits
 * for any other job changing that file.
 */
final class FileRestoreLauncher
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<mixed> The task engine's launch answer, with `job_id`. */
    public function launch(int $mediaFileId, string $path, string $triggerSource): Result
    {
        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(FileRestoreSystemTask::class),
            'media_file_id'  => $mediaFileId,
            'options'        => ['restore_media_file_id' => $mediaFileId],
            'target_paths'   => [$path],
            'trigger_source' => $triggerSource,
        ])->log($this->resultHandler, __METHOD__);
    }
}
