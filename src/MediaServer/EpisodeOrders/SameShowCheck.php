<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SentenceEnd;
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
 * load or a preview never makes. A sync keeps the answer that the GUID names another show, and that
 * the check failed, with all the answer rests on: the GUID, the item's provider IDs, and the episode
 * IDs Tabularr keeps of the series. A later sync then reads the list again only where one of them
 * changed, or once the answer is {@see SettingsRegistry::SAME_SHOW_ANSWER_DAYS} old, because Plex can
 * change the list itself, so no series is kept out for good by an old answer. A series that really
 * moved to another show stays held until Plex reads that show or a person uses Fix Match, and each
 * sync would otherwise read its list again. A failed check is a warning once while the same answer is
 * kept, and the next sync asks again.
 *
 * The Set Episode Order dialog a person opens asks too, through {@see dialogSentence()}, for a
 * series whose item Plex shows under another GUID than the one Tabularr holds, and says what the
 * same test finds, but it writes nothing of the series, because only a sync takes a GUID. Where it
 * finds the same show it forgets a kept answer that says otherwise, so the next sync takes the GUID
 * as the dialog says.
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
        private readonly SameShowAnswerRepository $answers,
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
        $seriesIds = $this->held->seriesIds($titleId)->log($this->resultHandler, __METHOD__);
        // Episode IDs that can tell no show ask Plex nothing, and neither does a read of them that failed.
        if ($seriesIds->isFailure() || !EpisodeOrderPlanner::tellsAShow($seriesIds->getValue())) {
            return false;
        }
        $ids = self::restsOn($data, $seriesIds->getValue());
        $before = $this->answers->answer($connectionId, $data['remote_id'], $guid, $ids)->log($this->resultHandler, __METHOD__);
        $answered = $before->isSuccess() ? $before->getValue() : '';
        if ($answered === SameShowAnswerRepository::ANOTHER) {
            // An earlier sync read the list of this GUID and found another show, and nothing that answer rests on changed since.
            return false;
        }
        $same = $this->listsSeriesEpisodes($orders, $connection, $baseUrl, $seriesIds->getValue(), $data['remote_id'], $guid);
        if ($same->isFailure()) {
            // The sync goes on and the next one asks again, so this is no failure of the sync. It is
            // a warning the first time, because the Set Episode Order dialog refuses the series meanwhile.
            Result::success(
                'Tabularr could not tell whether ' . LogText::name($server) . ' gave ' . $series . ' a new GUID of the same show, so it keeps the GUID it held and asks again at the next sync: ' . ReaderMessage::of($same),
                $answered === SameShowAnswerRepository::FAILED ? LogLevel::Info : LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            $this->answers->keep($connectionId, $data['remote_id'], $guid, $ids, SameShowAnswerRepository::FAILED)->log($this->resultHandler, __METHOD__);

            return false;
        }
        if ($same->getValue() !== true) {
            if ($same->getValue() === false) {
                $this->answers->keep($connectionId, $data['remote_id'], $guid, $ids, SameShowAnswerRepository::ANOTHER)->log($this->resultHandler, __METHOD__);
            }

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
        $this->answers->forget($connectionId, $data['remote_id'])->log($this->resultHandler, __METHOD__);
        Result::success(LogText::name($server) . ' gave ' . $series . ' a new GUID of the same show, because the list of its order holds episodes of the series, so Tabularr took the new GUID, title, and year.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return true;
    }

    /**
     * What the Set Episode Order dialog says of a series whose item the server shows under another
     * GUID than the one Tabularr holds, by the test a sync takes a new GUID by: that the server now
     * matches the series to another show, with the server's control that matches it again, that the
     * GUID names the same show and the next sync of the server takes it, or that Tabularr could not
     * check, with why. It reads the list of the order the item follows from the server, as the
     * dialog a person opened may, and writes nothing of the series. Null where no item of the series
     * moved to another GUID of the same agent, so the dialog says what it said before.
     *
     * @param int $connectionId The server's row in `connections`, which a kept answer is found by.
     * @param list<ServerShow> $shows The series' items as the server shows them now.
     */
    public function dialogSentence(int $connectionId, OrderServer $server, OrderTarget $target, array $shows): ?string
    {
        $show = array_find($shows, static fn(ServerShow $show): bool => $target->heldBack($show));
        if ($show === null) {
            return null;
        }
        $label = $server->name();
        $same = $this->sameAs($server->orders, $server->connection, $server->baseUrl, $target->titleId, $show);
        if ($same->isSuccess() && $same->getValue() === true) {
            $this->answers->forget($connectionId, $show->remoteId)->log($this->resultHandler, __METHOD__);
        }

        return match (true) {
            $same->isFailure()          => $label . ' shows this series under a new ID, and Tabularr could not check whether it is still the same show: ' . SentenceEnd::of(ReaderMessage::of($same)),
            $same->getValue() === true  => $label . ' gave this series a new ID of the same show. The next sync of ' . $label . ' takes the new ID, and then the order can be set.',
            $same->getValue() === false => EpisodeOrderPlanner::movedAway($label, $server->connection->type),
            default                     => $label . ' shows this series under a new ID, and Tabularr could not check whether it is still the same show, because it knows the episode IDs of too few episodes of the series.',
        };
    }

    /**
     * What a card says of a series whose item the server shows under another GUID than the one Tabularr
     * holds, which asks the server nothing: null where a sync found that the GUID names another show, so
     * the refusal with the server's control that matches the series again stands, and otherwise only
     * that the ID is new and that the next sync checks it, because nothing checked it yet.
     *
     * @param list<ServerShow> $shows The series' items as the last read of the server showed them.
     */
    public function cardSentence(int $connectionId, OrderServer $server, OrderTarget $target, array $shows): ?string
    {
        $show = array_find($shows, static fn(ServerShow $show): bool => $target->heldBack($show));
        if ($show === null) {
            return null;
        }
        $another = $this->answers->namesAnother($connectionId, $show->remoteId, $show->guid)->log($this->resultHandler, __METHOD__);
        if ($another->isSuccess() && $another->getValue()) {
            return null;
        }

        return $server->name() . ' shows this series under a new ID. The next sync of ' . $server->name() . ' checks whether it is still the same show.';
    }

    /**
     * What a kept answer rests on beside the GUID, which it is found by: the item's provider IDs as a
     * sync read them, which Plex changes once it reads the new show's metadata, and a digest of the
     * episode IDs Tabularr keeps of the series, which change when a person matches the series to another
     * show at a provider.
     *
     * @param MediaServerTitleData $data
     * @param array<string, list<string>> $seriesIds
     */
    private static function restsOn(array $data, array $seriesIds): string
    {
        ksort($seriesIds);
        foreach ($seriesIds as $scheme => $ids) {
            sort($ids, SORT_STRING);
            $seriesIds[$scheme] = $ids;
        }

        return 'tmdb:' . ($data['tmdb_id'] ?? '') . ' tvdb:' . ($data['tvdb_id'] ?? '') . ' imdb:' . ($data['imdb_id'] ?? '') . ' episodes:' . hash('xxh128', serialize($seriesIds));
    }

    /**
     * Whether the list of the order the server's show follows now holds episodes of the series, read
     * for the item whose GUID is `$guid`: true for the same show, false for another, and null where
     * Tabularr asked no list because nothing could tell, as a show that changed again since the sync's
     * read or that Plex matched to nothing, or where the list holds none of the IDs that could tell.
     *
     * @param array<string, list<string>> $seriesIds
     * @return Result<bool|null>
     */
    private function listsSeriesEpisodes(MediaServerShowOrders $orders, Connection $connection, string $baseUrl, array $seriesIds, string $remoteId, string $guid): Result
    {
        $shows = $orders->shows($connection, $baseUrl, [$remoteId]);
        if ($shows->isFailure()) {
            return $shows;
        }
        $show = array_find($shows->getValue(), static fn(ServerShow $show): bool => $show->remoteId === $remoteId);
        // A show that changed again since the sync's read, or that Plex matched to nothing, is left to the next sync.
        if ($show === null || $show->guid !== $guid || !$show->matched()) {
            return Result::success('', LogLevel::Debug);
        }

        return self::listed($orders, $connection, $baseUrl, $seriesIds, $show);
    }

    /**
     * Whether the list of the order a show follows holds episodes of the series, by
     * {@see EpisodeOrderPlanner::listsSeriesEpisodes()}: true for the same show, false for another,
     * and null where nothing can tell. The series' own IDs are read first, so a series they cannot
     * tell asks the server nothing.
     *
     * @return Result<bool|null>
     */
    private function sameAs(MediaServerShowOrders $orders, Connection $connection, string $baseUrl, int $titleId, ServerShow $show): Result
    {
        $seriesIds = $this->held->seriesIds($titleId);
        if ($seriesIds->isFailure()) {
            return $seriesIds;
        }
        if (!EpisodeOrderPlanner::tellsAShow($seriesIds->getValue())) {
            return Result::success('', LogLevel::Debug);
        }

        return self::listed($orders, $connection, $baseUrl, $seriesIds->getValue(), $show);
    }

    /**
     * Reads the list of the order a show follows and tells by it whether the show is the series'.
     *
     * @param array<string, list<string>> $seriesIds
     * @return Result<bool|null>
     */
    private static function listed(MediaServerShowOrders $orders, Connection $connection, string $baseUrl, array $seriesIds, ServerShow $show): Result
    {
        $list = $orders->inOrder($connection, $baseUrl, $show, $show->effectiveOrderId());
        if ($list->isFailure()) {
            return $list;
        }
        $same = EpisodeOrderPlanner::listsSeriesEpisodes($seriesIds, $list->getValue());

        return $same === null ? Result::success('', LogLevel::Debug) : Result::successWithBool($same, '', LogLevel::Debug);
    }
}
