<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SentenceEnd;
use App\Library\Identity\ChangedRows;
use App\MediaServer\MediaServerService;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * Reads again each series whose new order a media server did not show yet right after Set Episode
 * Order set it, at the times of the owed reads, 1, 5, and 15 minutes after the change. Each read asks
 * the server for the series' episodes once, and reads what the server says of the series into the
 * app's own tables. The Media Table follows over the change feed of the page, and every open page
 * draws again a view of Metadata Matches that shows a series it read, as it does after the run that
 * set the order, so the series' card counts what the server shows now without a reload. A file the server
 * shows as its list of the order gives it leaves the series' wait, and a series none of whose files
 * waits ends with what the run said besides them. A file the server still shows otherwise after the
 * last read is named in the series' outcome as a warning, because nothing said before the change
 * that it would be.
 */
class OrderFollowUps
{
    public function __construct(
        private readonly OrderFollowUpRepository $followUps,
        private readonly OrderServerFactory $servers,
        private readonly OrderTargetRepository $targets,
        private readonly EpisodeOrderPlanner $planner,
        private readonly OrderChangeRepository $changes,
        private readonly ConnectionRepository $connections,
        private readonly MediaServerSync $sync,
        private readonly ResultHandler $resultHandler,
        private readonly MercurePublisher $publisher,
    ) {}

    /**
     * When the first follow-up falls due, as a Unix time, or null while none waits.
     */
    public function firstDue(): ?int
    {
        $first = $this->followUps->firstDue()->log($this->resultHandler, __METHOD__);

        return $first->isFailure() || $first->getValue() === '' ? null : DbClock::parse($first->getValue());
    }

    /**
     * Reads every series whose follow-up is due, and returns how many it read.
     *
     * @param ChangedRows|null $changes Takes every row the reads changed.
     */
    public function run(?ChangedRows $changes = null): int
    {
        $read = 0;
        $titleIds = [];
        foreach ($this->servers->connections() as $connection) {
            $rowId = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            if ($rowId->isFailure() || $rowId->getValue() === 0) {
                continue;
            }
            $due = $this->followUps->due($rowId->getValue())->log($this->resultHandler, __METHOD__);
            if ($due->isFailure() || $due->getValue() === []) {
                continue;
            }
            [$done, $changed] = $this->readConnection($connection, $due->getValue(), $changes);
            $read += $done;
            $titleIds = [...$titleIds, ...$changed];
        }
        if ($titleIds !== []) {
            // The card of a series counts what its servers show, and this read changed that, so a view
            // showing one of these series is drawn again rather than keep the count of the read before.
            $this->publisher->publishEvent(MercureTopics::tasks(), new ProviderMatchesChangedEvent(array_values(array_unique($titleIds)), redraw: true))
                ->log($this->resultHandler, __METHOD__);
        }

        return $read;
    }

    /**
     * Reads the due series of one connection, and returns how many it read and the series whose card
     * now says something else: each series it read, and each series whose wait ended at its last owed
     * read while the server did not answer, whose card then counts the files again.
     *
     * @param non-empty-list<OrderFollowUp> $due
     * @return array{int, list<int>}
     */
    private function readConnection(Connection $connection, array $due, ?ChangedRows $changes): array
    {
        $created = $this->servers->create($connection);
        $identified = $created === null ? null : $this->servers->identified($created)->log($this->resultHandler, __METHOD__);
        if ($identified === null || $identified->isFailure()) {
            // A server that does not answer is asked at the next read, and its last owed read ends the wait as a failed
            // read of its episodes does, so the card does not say the server is still applying the order for good. A
            // server that has no orders now ends its rows.
            $ended = [];
            foreach ($due as $followUp) {
                if ($created === null) {
                    $this->followUps->forget($followUp->connectionId, $followUp->titleId)->log($this->resultHandler, __METHOD__);
                    continue;
                }
                if ($this->settle($created->name(), $followUp, $followUp->waiting, null)) {
                    $ended[] = $followUp->titleId;
                }
            }

            return [0, $ended];
        }
        $server = $identified->getValue();
        $paths = [];
        foreach ($due as $followUp) {
            if ($followUp->serverId !== $server->id) {
                // Another server answers at the address now, and the change belongs to the first one.
                $this->followUps->forget($followUp->connectionId, $followUp->titleId)->log($this->resultHandler, __METHOD__);
                continue;
            }
            $this->readSeries($server, $followUp);
            $titlePaths = $this->targets->titlePaths($connection, $followUp->guid)->log($this->resultHandler, __METHOD__);
            if ($titlePaths->isSuccess()) {
                $paths = [...$paths, ...$titlePaths->getValue()];
            }
        }
        $service = MediaServerService::tryFrom($connection->type);
        if ($service !== null && $paths !== []) {
            foreach ($this->sync->syncScopedForPaths($service, [], new MediaServerSyncRequest(
                sweep: false,
                fullWalk: false,
                pendingTitlePaths: [$connection->id => array_values(array_unique($paths))],
            )) as $stats) {
                $changes?->absorb($stats->changedRows());
            }
        }

        return [count($due), array_map(static fn(OrderFollowUp $followUp): int => $followUp->titleId, $due)];
    }

    /** Reads one series once and notes what still waits, or ends its follow-up. */
    private function readSeries(OrderServer $server, OrderFollowUp $followUp): void
    {
        $target = $this->targets->targets($server->connection, [$followUp->titleId])->log($this->resultHandler, __METHOD__);
        $first = $target->isSuccess() ? ($target->getValue()[0] ?? null) : null;
        $still = match (true) {
            $target->isFailure() => $target,
            $first === null      => Result::successWithArray([], 'The series is gone.', LogLevel::Debug),
            default              => $this->stillWaiting($server, $first, $followUp),
        };
        $still->log($this->resultHandler, __METHOD__);
        if ($still->isFailure()) {
            // A failed read is no answer, so the series waits for the next one, and the last one ends it as it was.
            $still = Result::successWithArray($followUp->waiting, '', LogLevel::Debug);
        }
        $this->settle($server->name(), $followUp, $still->getValue(), $first);
    }

    /**
     * Notes what one read of a follow-up found: the files that still wait are read again at the next
     * owed read, and the last read, or a read that finds none waiting, ends the follow-up, naming the
     * files that still wait as a warning.
     *
     * @param string $label The connection's name, as {@see OrderServer::name()} gives it.
     * @param list<OrderWaitingFile> $waiting
     * @param OrderTarget|null $target The series as Tabularr knows it, or null where it was not read.
     * @return bool Whether the follow-up ended.
     */
    private function settle(string $label, OrderFollowUp $followUp, array $waiting, ?OrderTarget $target): bool
    {
        $last = $followUp->reads + 1 >= OrderFollowUpRepository::readsOwed();
        if ($waiting !== [] && !$last) {
            $this->followUps->read($followUp, $waiting)->log($this->resultHandler, __METHOD__);
            $this->note($followUp, (new OrderShown($label, [], $waiting))->waitingText(), $followUp->outcomeKind);

            return false;
        }
        $this->followUps->forget($followUp->connectionId, $followUp->titleId)->log($this->resultHandler, __METHOD__);
        if ($waiting === []) {
            $this->note($followUp, '', $followUp->outcomeKind);

            return true;
        }
        $this->note($followUp, (new OrderShown($label, [], $waiting))->stillText(), OrderOutcome::WARNING);
        Result::success(
            $label . ' still shows ' . CountFormatter::withNoun(count($waiting), 'file', 'files') . ' of ' . self::seriesName($target, $followUp)
            . SentenceEnd::of(' otherwise than its list of the order Tabularr set: ' . implode(', ', array_map(static fn(OrderWaitingFile $file): string => LogText::name($file->label), $waiting))),
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);

        return true;
    }

    /**
     * The series as the warning names it: by its title and year, as every other line about it does,
     * or by the GUID the server keeps it under where Tabularr could not read which series that is.
     */
    private static function seriesName(?OrderTarget $target, OrderFollowUp $followUp): string
    {
        return $target !== null ? LogText::name($target->name) : 'the series with the GUID ' . LogText::name($followUp->guid);
    }

    /**
     * The files of a follow-up the server does not show as its list gives them in one read of each
     * library that holds the series. A file the server no longer lists leaves the wait.
     *
     * @return Result<list<OrderWaitingFile>>
     */
    private function stillWaiting(OrderServer $server, OrderTarget $target, OrderFollowUp $followUp): Result
    {
        $shows = $this->planner->shows($server, $target);
        if ($shows->isFailure()) {
            return $shows;
        }
        $shown = [];
        foreach ($shows->getValue() as $show) {
            $read = $server->orders->episodes($server->connection, $server->baseUrl, $show);
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $episode) {
                $shown[$episode->remoteId] = $episode;
            }
        }

        return Result::successWithArray(array_values(array_filter(
            $followUp->waiting,
            static fn(OrderWaitingFile $file): bool => isset($shown[$file->remoteId]) && !$file->shownIn($shown[$file->remoteId]),
        )), '', LogLevel::Debug);
    }

    /** Keeps the series' outcome: what the run said besides the files that waited, then what this read found. */
    private function note(OrderFollowUp $followUp, string $found, string $kind): void
    {
        $text = SentenceEnd::joined([$followUp->outcomeRest, $found]);
        $this->changes->recordOutcome($followUp->connectionId, $followUp->serverId, $followUp->guid, new OrderOutcome($text, $kind))->log($this->resultHandler, __METHOD__);
    }
}
