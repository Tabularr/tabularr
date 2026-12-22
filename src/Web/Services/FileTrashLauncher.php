<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\MoveToTrash;

/**
 * Launches Move to Trash for files named by their `media_files` ids, for the media page's
 * trash actions and for `POST /api/v1/files/{id}/trash`.
 *
 * Each push option is sent to the task even when false. An omitted master option lets a
 * lower tier answer a question the user was just asked, so an empty box still pushes.
 */
final class FileTrashLauncher
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<int> $mediaFileIds
     * @return Result<mixed> The task engine's launch answer, with `job_id`.
     */
    public function launch(
        array $mediaFileIds,
        bool $askConnections,
        bool $unmonitorInMediaManager,
        string $triggerSource,
        bool $dryRun = false,
    ): Result {
        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(MoveToTrash::class),
            'media_file_ids' => $mediaFileIds,
            'trigger_source' => $triggerSource,
            'options'        => [
                'ask_connections_to_rescan'  => $askConnections,
                'unmonitor_in_media_manager' => $unmonitorInMediaManager,
                'dry_run'                    => $dryRun,
            ],
        ])->log($this->resultHandler, __METHOD__);
    }
}
