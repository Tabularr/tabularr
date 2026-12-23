<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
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
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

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
