<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\EpisodeRename\OwedReorder;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Rename\RenameToEpisodeOrder;

/**
 * Keeps what a person chose in Reorder Files where Choose Episodes keeps it and queues Rename Files to
 * Episode Order on the series, for {@see ReorderFiles} and for {@see ReorderRenameDuty}, which does it
 * for a request that was killed in between. Keeping the same choices a second time changes nothing.
 */
class ReorderRename
{
    public function __construct(
        private readonly EpisodeOrderReview $orders,
        private readonly EpisodeRenameRepository $titles,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The request for the folder the series is in now, because the folder may have been renamed or moved
     * since the person asked, and for the title it was merged into where the new folder's name made it
     * another one, or null when the library no longer has a file of the series.
     *
     * @return Result<OwedReorder|null>
     */
    public function inItsFolderNow(OwedReorder $reorder): Result
    {
        $where = $this->titles->whereNow($reorder->titleId);
        if ($where->isFailure()) {
            return $where;
        }
        ['titleId' => $titleId, 'titlePath' => $folder] = $where->getValue() + ['titleId' => 0, 'titlePath' => ''];
        if ($folder === '') {
            return Result::success('The library no longer has the series.', LogLevel::Debug);
        }
        $now = $reorder->inFolder($folder);
        if ($titleId !== $reorder->titleId) {
            $entries = $this->titles->entriesAt($titleId, array_keys($reorder->answers));
            if ($entries->isFailure()) {
                return $entries;
            }
            $now = $now->ofTitle($titleId, $entries->getValue());
        }

        return Result::successWithObject($now, 'The series is read.', LogLevel::Debug);
    }

    /** @return Result<mixed> The launch's answer, or why nothing was queued, with the choices taken back. */
    public function carryOut(OwedReorder $reorder): Result
    {
        return $this->orders->answerTogether($reorder->titleId, $reorder->service, $reorder->answers, fn(): Result => $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(RenameToEpisodeOrder::class),
            'target_paths'   => [$reorder->titlePath],
            'trigger_source' => 'manual',
            'options'        => [RenameToEpisodeOrder::CHOSEN_PARTS => $reorder->chosenParts],
        ])->log($this->resultHandler, __METHOD__));
    }
}
