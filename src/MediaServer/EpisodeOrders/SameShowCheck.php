<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;

/**
 * Decides, during a sync, whether a new GUID that the sync held back names the same show, and
 * writes it where it does.
 *
 * A Plex item matched to another show takes that show's GUID and title at once but keeps the IDs of
 * the show before, so a sync keeps the GUID, title, and year it held while the title or the year
 * changed with the GUID, and Set Episode Order refuses the series as matched to another show, see
 * {@see MediaServerTitleRepository::identityKeeps()}. Plex also gives the same show a new GUID, and
 * where the year changes with it, the write looks the same, so the series stays refused although it
 * did not move. The list of an order that Plex's metadata service gives for the new GUID tells the
 * two apart: the same show's list holds episode IDs of the series, as
 * {@see EpisodeOrderPlanner::listsSeriesEpisodes()} says, the test by which Set Episode Order refuses
 * a list of another show. Where it does, the row takes the new GUID,
 * title, and year, and the changes Tabularr made and the follow-ups it owes under the old GUID move
 * with them, so Set Episode Order, its runs and follow-up reads, Refresh in Plex, and the .plexmatch
 * tasks all read the series by the new GUID. Where the list holds none of them, Tabularr keeps
 * fewer than three episodes of the series of every provider, or Plex cannot give the list, the row
 * keeps what it held and the series stays refused.
 *
 * Only a sync asks, and only for an item whose GUID the sync held back and whose episode IDs can
 * tell a show, because the list is a read of Plex's metadata service for one series, which a page
 * load or a preview never makes.
 *
 * @phpstan-import-type MediaServerTitleData from MediaServerTitleRepository
 */
class SameShowCheck
{
    public function __construct(
        private readonly MediaServerShowOrdersRegistry $orders,
        private readonly HeldEpisodeRepository $held,
        private readonly MediaServerTitleRepository $titles,
        private readonly OrderChangeRepository $changes,
        private readonly OrderFollowUpRepository $followUps,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Settles the GUID of an item a sync just wrote, `$data` being what it wrote, and answers
     * whether the row took the new GUID. A write that kept no GUID asks the server nothing.
     *
     * @param MediaServerTitleData $data
     */
    public function settle(Connection $connection, int $connectionId, string $baseUrl, int $titleId, array $data, string $now): bool
    {
        $guid = (string) ($data['guid'] ?? '');
        $orders = $this->orders->forType($connection->type);
        if ($guid === '' || $orders === null || $orders->numbersEpisodesByFile()) {
            return false;
        }
        $kept = $this->titles->keptGuid($connectionId, $data['remote_id'], $guid)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure() || $kept->getValue() === '') {
            return false;
        }
        $server = $connection->name !== '' ? $connection->name : $connection->id;
        $series = '"' . LogText::name((string) ($data['title'] ?? '')) . '"';
        $same = $this->listsSeriesEpisodes($orders, $connection, $baseUrl, $titleId, $data['remote_id'], $guid);
        if ($same->isFailure()) {
            // The sync goes on and the next one asks again, so this is no failure of the sync.
            Result::success('Tabularr could not tell whether ' . LogText::name($server) . ' gave ' . $series . ' a new GUID of the same show, so it keeps the GUID it held: ' . ReaderMessage::of($same), LogLevel::Info)
                ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

            return false;
        }
        if (!$same->getValue()) {
            return false;
        }
        $from = $kept->getValue();
        // The changes and follow-ups move first, so a sync stopped between the two leaves the row
        // on the GUID it held, and the next sync settles it again.
        $moved = $this->changes->moveGuid($connectionId, $from, $guid)->log($this->resultHandler, __METHOD__);
        $followed = $this->followUps->moveGuid($connectionId, $titleId, $from, $guid)->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure() || $followed->isFailure()) {
            return false;
        }
        $taken = $this->titles->takeShow($connectionId, $data['remote_id'], $from, $data, $now)->log($this->resultHandler, __METHOD__);
        if ($taken->isFailure() || $taken->getValue() === 0) {
            return false;
        }
        Result::success(LogText::name($server) . ' gave ' . $series . ' a new GUID of the same show, because the list of its order holds episodes of the series, so Tabularr took the new GUID, title, and year.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return true;
    }

    /**
     * Whether the list of the order the server's show follows now holds episodes of the series, read
     * for the item whose GUID is `$guid`. A list that cannot tell answers no.
     *
     * @return Result<bool>
     */
    private function listsSeriesEpisodes(MediaServerShowOrders $orders, Connection $connection, string $baseUrl, int $titleId, string $remoteId, string $guid): Result
    {
        // The series' own IDs are read first, so a series they cannot tell asks Plex nothing.
        $seriesIds = $this->held->seriesIds($titleId);
        if ($seriesIds->isFailure()) {
            return $seriesIds;
        }
        if (!EpisodeOrderPlanner::tellsAShow($seriesIds->getValue())) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $shows = $orders->shows($connection, $baseUrl, [$remoteId]);
        if ($shows->isFailure()) {
            return $shows;
        }
        $show = array_find($shows->getValue(), static fn(ServerShow $show): bool => $show->remoteId === $remoteId);
        // A show that changed again since the sync's read, or that Plex matched to nothing, is left to the next sync.
        if ($show === null || $show->guid !== $guid || !$show->matched()) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $list = $orders->inOrder($connection, $baseUrl, $show, $show->effectiveOrderId());
        if ($list->isFailure()) {
            return $list;
        }

        return Result::successWithBool(EpisodeOrderPlanner::listsSeriesEpisodes($seriesIds->getValue(), $list->getValue()) === true, '', LogLevel::Debug);
    }
}
