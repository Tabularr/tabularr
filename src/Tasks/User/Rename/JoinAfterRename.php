<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\User\Manage\JoinVideoParts;

/**
 * Join into One File in Reorder Files, for a series no media manager manages: Rename Files to
 * Episode Order queues Join Video Parts on part 1 of each group of parts once it has named them,
 * so the join starts only after the parts have their names.
 *
 * The join cannot be queued beside the rename, because the rename works on the series' folder and
 * the join on one file in it, and the queue keeps apart only tasks on one path, so the join would
 * start at once, find no parts yet, and join nothing. The dialog asks whether the join's tools are
 * there before the rename is queued, so a missing tool is said while the person still looks.
 */
class JoinAfterRename
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskToolPreflight $tools,
    ) {}

    /** Why Join Video Parts cannot run on this machine, such as a missing tool, or null when it can. */
    public function refusal(): ?string
    {
        $definition = $this->taskRegistry->get($this->taskRegistry->keyFor(JoinVideoParts::class));

        return $definition === null ? NameMark::fromStars('*Join Video Parts* is not available.') : $this->tools->refusal($definition);
    }

    /**
     * Queues Join Video Parts on these files, part 1 of each group, by library id, which the queue
     * reads where they are now.
     *
     * @param list<int> $partOneIds
     * @return Result<mixed>
     */
    public function queue(array $partOneIds): Result
    {
        if ($partOneIds === []) {
            return Result::success('No parts to join.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(JoinVideoParts::class),
            'media_file_ids' => $partOneIds,
            'trigger_source' => 'manual',
        ]);
    }
}
