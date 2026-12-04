<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\Result;
use App\Library\Restore\RestoreCompletionQueue;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use Override;

/** Queues Finish Restores so notification pacing stays in a task worker. */
final class FinishRestoresLauncher implements RestoreCompletionQueue
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /** @return Result<mixed> */
    #[Override]
    public function queue(int $mediaFileId, string $restoredPath): Result
    {
        return $this->taskHandler->launch([
            'task_key' => $this->taskRegistry->keyFor(FinishRestoresSystemTask::class),
            'media_file_id' => $mediaFileId,
            'options' => ['restored_media_file_id' => $mediaFileId],
            'target_paths' => [$restoredPath],
            'trigger_source' => 'auto',
        ]);
    }
}
