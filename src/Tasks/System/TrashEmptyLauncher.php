<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Files\TrashLedgerSource;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Launches Empty Trash for a Delete on Settings, Trash, and the directory measurement that
 * follows it. The delete runs as a job, because a copy on a share that went silent holds the
 * call that opens it for the mount's timeout.
 */
final class TrashEmptyLauncher
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<string>|null $selectedKeys Null names no selection, so the filters decide.
     * @return Result<mixed> The task engine's launch answer, with `job_id`.
     */
    public function launch(string $search, TrashLedgerSource $source, string $taskKey, ?array $selectedKeys): Result
    {
        $selection = $selectedKeys === null ? '' : (Json::encodeValue($selectedKeys) ?? '[]');

        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(TrashEmptySystemTask::class),
            'options'        => [
                'trash_search'    => $search,
                'trash_source'    => $source->value,
                'trash_task'      => $taskKey,
                'trash_selection' => $selection,
            ],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
    }

    /**
     * Queues the measurement of the trash directories, so the sizes the page shows follow the
     * delete.
     *
     * @return Result<mixed>
     */
    public function measure(): Result
    {
        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(MeasureFolderSizesSystemTask::class),
            'trigger_source' => 'auto',
        ])->log($this->resultHandler, __METHOD__);
    }
}
