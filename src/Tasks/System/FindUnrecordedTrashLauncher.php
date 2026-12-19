<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Launches Find Unrecorded Trash Files for the Find Unrecorded Files button on Settings, Trash,
 * with the Found Files choice the page names. The walk runs as a job, because a trash folder on
 * a share that went silent holds the call that lists it for the mount's timeout.
 */
final class FindUnrecordedTrashLauncher
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /** @return Result<mixed> The task engine's launch answer, with `job_id`, which the caller logs. */
    public function launch(string $choice): Result
    {
        if (!in_array($choice, [FindUnrecordedTrashSystemTask::LIST, FindUnrecordedTrashSystemTask::RECORD, FindUnrecordedTrashSystemTask::DELETE], true)) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Found Files* is *List Only*, *Record in Trash*, or *Delete*.'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(FindUnrecordedTrashSystemTask::class),
            'options'        => [FindUnrecordedTrashSystemTask::OPTION_FOUND_FILES => $choice],
            'trigger_source' => 'manual',
        ]);
    }
}
