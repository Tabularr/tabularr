<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\Result;
use App\Library\EpisodeGuard\EpisodeGuard;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Statistics\FileAddedDatesOwed;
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
        private readonly ShownEpisodeRepository $shown,
        private readonly FileAddedDatesOwed $fileDates,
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
     * Queues a run that merges only the titles waiting for a merge, when any is, or when a media
     * server's files wait for their File Added date. A connection turned on or off owes a merge of
     * the titles it holds and nothing else, so the run leaves every other title alone and merges each
     * waiting one once, and a media server's files are dated again first. A save that left nothing
     * waiting queues nothing.
     *
     * @return Result<mixed> the launch's own result, or a no-op, which the caller logs
     */
    public function launchForTitlesWaiting(): Result
    {
        return $this->launchOwed();
    }

    /**
     * Queues a merge of each series that holds a special a media server shows, because a change of
     * {@see EpisodeGuard::SPECIALS_SETTING} judges their specials again, and the guard judges a
     * series inside its merge. The series owe a merge as titles that only gained values, so the run
     * rebuilds their episode map and judges them, and a library where no server shows a special
     * queues nothing.
     *
     * @return Result<mixed> the launch's own result, or a no-op, which the caller logs
     */
    public function launchForSpecialsJudgedAgain(): Result
    {
        $series = $this->shown->seriesWithSpecialsShown();
        if ($series->isFailure()) {
            return $series;
        }
        if ($series->getValue() === []) {
            return Result::noOp('No media server shows a special.');
        }
        $owed = $this->owed->owe($series->getValue(), false);
        if ($owed->isFailure()) {
            return $owed;
        }

        return $this->launchOwed();
    }

    /**
     * Queues a run of the titles owed a merge, when any is. A person's save, restore, or import
     * left them waiting, so the launch goes through {@see TaskHandler::launchNow()}, which starts at
     * once a merge that {@see \App\Tasks\System\ConnectionUseOwedDuty} queued for after the
     * startup wait, rather than leave the titles waiting until that wait ends.
     *
     * @return Result<mixed>
     */
    private function launchOwed(): Result
    {
        $any = $this->owed->anyOwed();
        if ($any->isFailure()) {
            return $any;
        }
        $files = $any->getValue() ? $any : $this->fileDates->anyOwed();
        if ($files->isFailure()) {
            return $files;
        }
        if (!$files->getValue()) {
            return Result::noOp('No title is waiting for a merge, and no file for its date.');
        }

        return $this->taskHandler->launchNow([
            'task_key'       => $this->taskRegistry->keyFor(RebuildTitleMetadataSystemTask::class),
            'target_paths'   => [],
            'trigger_source' => 'auto',
            'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
        ]);
    }
}
