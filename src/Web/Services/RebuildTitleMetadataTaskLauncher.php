<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\Result;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RebuildTitleMetadataSystemTask;

/**
 * Single launch authority for the canonical-metadata re-merge task.
 *
 * The merge cannot run inline. Calling `MetadataMergeService::mergeAll()` from
 * `POST /settings/metadata/save` takes about 7 seconds against the reference library of
 * 14,000 titles and 136,000 entries even when the merge writes nothing, and longer when a
 * changed precedence rewrites canonical rows. PHP's `files` session handler holds an
 * exclusive lock on the session file for the whole request, so those 7 seconds freeze
 * every other page in that browser, which a user reports as switching preferred metadata
 * hanging the whole app. See {@see TaskHandler::launch()}, which releases the session lock
 * first, and going through it is what makes the save return immediately.
 *
 * A running merge reads the precedence once per chunk of titles, so it never applies a newer
 * one to the titles it has passed, and a save during a run queues another. The queue folds a
 * repeat into the run already waiting in it, so nudging three rows queues one.
 */
class RebuildTitleMetadataTaskLauncher
{
    public function __construct(
        private readonly TaskHandler  $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly MediaTitleOwedMergeRepository $owed,
    ) {}

    /**
     * Queues the re-merge.
     *
     * @return Result<mixed> the launch's own result, which the caller logs
     */
    public function launch(): Result
    {
        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(RebuildTitleMetadataSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
        ]);
    }

    /**
     * Queues a run that merges only the titles waiting for a merge, when any is. A connection turned
     * on or off owes a merge of the titles it holds and nothing else, so the run leaves every other
     * title alone and merges each waiting one once. A save that left none waiting queues nothing.
     *
     * @return Result<mixed> the launch's own result, or a no-op, which the caller logs
     */
    public function launchForTitlesWaiting(): Result
    {
        $any = $this->owed->anyOwed();
        if ($any->isFailure()) {
            return $any;
        }
        if (!$any->getValue()) {
            return Result::noOp('No title is waiting for a merge.');
        }

        return $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(RebuildTitleMetadataSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
        ]);
    }
}
