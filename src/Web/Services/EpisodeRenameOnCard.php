<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeRenameStopWords;

/**
 * What Rename Files to Episode Order would do with the series of an Episode Matching card open on
 * the order Tabularr numbers the series by, so the card's Files on Disk panel offers the rename only
 * where the run would rename and says why where it would leave every file as it is. The card plans
 * the series as the panel's button queues the task, through the task's own plan, and only where the
 * panel would otherwise offer the rename, so a card on any other order, a closed card, and a page of
 * cards plan nothing. The plan reads the library, the episode map, and the series' folders, and
 * asks no media server and no media manager.
 */
final readonly class EpisodeRenameOnCard
{
    public function __construct(
        private EpisodeRenamePlanner $planner,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The row with what the rename would do, where the card is open on the order Tabularr numbers
     * the series by and the panel would offer the rename, and the row as it is otherwise, also where
     * the plan cannot be read, so the panel then offers the rename as the task's run decides it.
     *
     * @param string $cardOrder The order the card is open on, as `service|value`, or '' for a closed card.
     */
    public function forCard(EpisodeOrderReviewRow $row, string $cardOrder): EpisodeOrderReviewRow
    {
        $card = $row->lineOf($cardOrder);
        if ($card === null) {
            return $row;
        }
        $line = $row->lines[$card];
        $tabularr = array_find($row->usedBy, static fn(EpisodeOrderUser $user): bool => $user->logo === EpisodeOrderUser::TABULARR);
        if ($line->score === null || $line->fitsOnceChecked() || $row->managedBy !== '' || $tabularr === null || $tabularr->line !== $card || $tabularr->state !== '') {
            return $row;
        }
        $planned = RenameToEpisodeOrder::planAlone($this->planner, $row->titleId)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return $row;
        }
        $plan = $planned->getValue();

        return $row->withRename(EpisodeRenameStopWords::of($plan, $row->whereToChoose()), count($plan->moves));
    }
}
