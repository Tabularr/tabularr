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
 * Order set it, at the times of the owed reads, 1, 5, and 15 minutes after the change, of which Set
 * Episode Order makes the first itself, see {@see readSoon()}. Each read asks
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
    /**
     * When Set Episode Order reads a series again after its change, in seconds, where the server did
     * not show it in the new order yet when the run read it right after the change. A lab Plex,
     * Jellyfin, and Emby showed 17 of 18 changes at that first read and the last at the read 5
     * seconds after it (2026-12-12). The last of these is the first owed read of Finish Media Server
     * Reads, {@see \App\Config\SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS}.
     */
    public const array SOON_READ_SECONDS = [5, 15, 30, 60];

    /** How long past the run's last read the first owed read is held, so Finish Media Server Reads makes it only where the run stopped. */
    private const int HOLD_GRACE_SECONDS = 30;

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
        $read = [];
        foreach ($due as $followUp) {
            if ($followUp->serverId !== $server->id) {
                // Another server answers at the address now, and the change belongs to the first one.
                $this->followUps->forget($followUp->connectionId, $followUp->titleId)->log($this->resultHandler, __METHOD__);
                continue;
            }
            $this->readSeries($server, $followUp);
            $read[] = $followUp;
        }
        $this->syncRead($connection, $read, $changes);

        return [count($due), array_map(static fn(OrderFollowUp $followUp): int => $followUp->titleId, $due)];
    }

    /**
     * Reads the series a run of Set Episode Order set on a connection, whose server did not show their
     * new order yet when the run read them right after the change, again {@see SOON_READ_SECONDS} after
     * each change, every series due at once together, and stops reading a series at the first read
     * that finds the server showing every file where the order's list puts it, which ends its
     * follow-up and has every open page draw its card again. The run's last read is the first owed
     * read of Finish Media Server Reads, so a series the server still does not show then keeps the
     * reads 5 and 15 minutes after the change. Until then the first owed read is held a little past
     * the last of these reads, so Finish Media Server Reads makes it only where the run stopped first.
     * A series already read by Finish Media Server Reads is left to it.
     *
     * @param list<int> $titleIds The series the run set.
     * @param callable(string): void $say Takes the progress line.
     * @param callable(): bool $stop Whether the run has to stop, which leaves the rest to Finish Media Server Reads.
     * @param callable(): float $now The time now, as a Unix time.
     * @param callable(float): void $wait Waits so many seconds.
     * @return list<int> The series whose wait ended with every file shown in the new order.
     */
    public function readSoon(Connection $connection, array $titleIds, callable $say, callable $stop, callable $now, callable $wait): array
    {
        $rowId = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        $owed = $rowId->isFailure() ? null : $this->followUps->owedOf($rowId->getValue(), $titleIds)->log($this->resultHandler, __METHOD__);
        $step = [];
        $setAt = [];
        foreach ($owed !== null && $owed->isSuccess() ? $owed->getValue() : [] as $followUp) {
            if ($followUp->reads === 0) {
                $step[$followUp->titleId] = 0;
                $setAt[$followUp->titleId] = $followUp->setAt;
            }
        }
        if ($step === [] || $rowId->isFailure()) {
            return [];
        }
        $last = count(self::SOON_READ_SECONDS) - 1;
        $this->followUps->holdFirstRead($rowId->getValue(), array_keys($step), (int) $now() + self::SOON_READ_SECONDS[$last] + self::HOLD_GRACE_SECONDS)
            ->log($this->resultHandler, __METHOD__);
        $say('Waiting for ' . LogText::name($connection->name) . ' to show the new order of ' . CountFormatter::withNoun(count($step), 'series', 'series') . '.');
        $done = [];
        while ($step !== []) {
            $dueAt = static fn(int $titleId): int => $setAt[$titleId] + self::SOON_READ_SECONDS[$step[$titleId]];
            $next = min(array_map($dueAt, array_keys($step)));
            while ($now() < $next) {
                if ($stop()) {
                    return $done;
                }
                $wait(min(1.0, $next - $now()));
            }
            $due = array_values(array_filter(array_keys($step), static fn(int $titleId): bool => $dueAt($titleId) <= $now()));
            // A read due as the last of these, or late enough to be, is the first owed read of the series.
            $counted = array_values(array_filter($due, static fn(int $titleId): bool => $step[$titleId] === $last || $setAt[$titleId] + self::SOON_READ_SECONDS[$last] <= $now()));
            $done = [...$done, ...$this->readSoonOnce($connection, $rowId->getValue(), $due, $counted, array_map(static fn(int $titleId): int => max(0, (int) round($now() - $setAt[$titleId])), array_combine($due, $due)))];
            foreach ($due as $titleId) {
                $step[$titleId]++;
                if (in_array($titleId, $done, true) || in_array($titleId, $counted, true)) {
                    unset($step[$titleId]);
                }
            }
        }

        return $done;
    }

    /**
     * One read of {@see readSoon()}: every due series of the connection read together, a series of
     * `$counted` read as Finish Media Server Reads reads it, and every other one ending its follow-up
     * only where the server shows every file that waited.
     *
     * @param list<int> $due
     * @param list<int> $counted
     * @param array<int, int> $after How many seconds after its change each series is read, by title.
     * @return list<int> The series whose wait ended with every file shown in the new order.
     */
    private function readSoonOnce(Connection $connection, int $rowId, array $due, array $counted, array $after): array
    {
        $owed = $this->followUps->owedOf($rowId, $due)->log($this->resultHandler, __METHOD__);
        $created = $this->servers->create($connection);
        $identified = $created === null ? null : $this->servers->identified($created)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure() || $identified === null || $identified->isFailure()) {
            // A server that does not answer now is read again at the next of these reads.
            return [];
        }
        $server = $identified->getValue();
        $done = [];
        $read = [];
        foreach ($owed->getValue() as $followUp) {
            if ($followUp->serverId !== $server->id) {
                continue;
            }
            if (in_array($followUp->titleId, $counted, true)) {
                $read[] = $followUp;
                if ($this->readSeries($server, $followUp)) {
                    $done[] = $followUp->titleId;
                }
                continue;
            }
            $target = $this->targets->targets($server->connection, [$followUp->titleId])->log($this->resultHandler, __METHOD__);
            $first = $target->isSuccess() ? $target->getValue()[0] ?? null : null;
            $still = $first === null ? null : $this->stillWaiting($server, $first, $followUp)->log($this->resultHandler, __METHOD__);
            if ($still !== null && $still->isSuccess() && $still->getValue() === []) {
                $this->followUps->forget($followUp->connectionId, $followUp->titleId)->log($this->resultHandler, __METHOD__);
                $this->note($followUp, '', $followUp->outcomeKind);
                $read[] = $followUp;
                $done[] = $followUp->titleId;
                Result::success(
                    $server->name() . ' shows ' . self::seriesName($first, $followUp) . ' in the new order ' . CountFormatter::withNoun($after[$followUp->titleId] ?? 0, 'second', 'seconds') . ' after the change.',
                    LogLevel::Info,
                )->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            }
        }
        $this->syncRead($connection, $read);
        if ($read !== []) {
            // The card of each series read counts what its server shows now, so every open page draws it again.
            $titleIds = array_values(array_unique(array_map(static fn(OrderFollowUp $followUp): int => $followUp->titleId, $read)));
            $this->publisher->publishEvent(MercureTopics::tasks(), new ProviderMatchesChangedEvent($titleIds, redraw: true))->log($this->resultHandler, __METHOD__);
        }

        return $done;
    }

    /**
     * Has the app read what the server shows of these series into its own tables, as a sync of their
     * folders does, so their cards count the files as the server shows them now.
     *
     * @param list<OrderFollowUp> $read
     * @param ChangedRows|null $changes Takes every row the sync changed.
     */
    private function syncRead(Connection $connection, array $read, ?ChangedRows $changes = null): void
    {
        $service = MediaServerService::tryFrom($connection->type);
        $paths = [];
        foreach ($read as $followUp) {
            $titlePaths = $this->targets->titlePaths($connection, $followUp->guid)->log($this->resultHandler, __METHOD__);
            if ($titlePaths->isSuccess()) {
                $paths = [...$paths, ...$titlePaths->getValue()];
            }
        }
        if ($service === null || $paths === []) {
            return;
        }
        foreach ($this->sync->syncScopedForPaths($service, [], new MediaServerSyncRequest(
            sweep: false,
            fullWalk: false,
            pendingTitlePaths: [$connection->id => array_values(array_unique($paths))],
        )) as $stats) {
            $changes?->absorb($stats->changedRows());
        }
    }

    /** Reads one series once and notes what still waits, or ends its follow-up, and returns whether every file it waited for is shown now. */
    private function readSeries(OrderServer $server, OrderFollowUp $followUp): bool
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

        return $still->getValue() === [];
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
