<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\NameMark;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SentenceEnd;
use App\MediaServer\MediaServerService;
use App\MediaServer\Plexmatch\PlexmatchOrderChange;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedger;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\RunWatchAccounts;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchHistoryRestorer;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistorySaver;
use App\MediaServer\WatchHistory\WatchRestoreRequest;

/**
 * Sets the order of series on a media server, one after another.
 *
 * Each series is read again right before its change, and only an order the server offers then is
 * sent, because Plex takes any other text and unmatches the show, Jellyfin keeps any text, and Emby
 * drops one it does not know. The run makes every change first and waits on no series before the
 * next: what the server will show is known from its own list of the order before the change, so the
 * series is read once right after it, and a file the server does not show as its list gives it yet is
 * read again by the task 5, 15, 30, and 60 seconds after the change, see
 * {@see OrderFollowUps::readSoon()}, and by Finish Media Server Reads 5 and 15 minutes after it. Jellyfin and Emby list no order, so for
 * them the provider's order is fetched again right before the change and stands in for that list.
 * Each series' line goes to the run's log as well as to its progress line, because the closing line
 * names only the first series of each kind. The order from before is kept
 * before anything else is done, so every change can be taken back. What was watched is read again
 * right before a series' turn and put back after it, and a ledger has Restore Watch History After Renames do it
 * where the run ends before.
 */
final class EpisodeOrderRunner
{
    public function __construct(
        private readonly OrderServerFactory $servers,
        private readonly EpisodeOrderPlanner $planner,
        private readonly OrderTargetRepository $targets,
        private readonly OrderChangeRepository $changes,
        private readonly OrderFollowUpRepository $followUps,
        private readonly WatchHistorySaver $saver,
        private readonly WatchHistoryRestorer $restorer,
        private readonly ConnectionRepository $connections,
        private readonly MediaServerSync $sync,
        private readonly WatchPutBackService $putBack,
        private readonly SeriesWriters $writers,
        private readonly KeptOrderRepository $kept,
        private readonly ResultHandler $resultHandler,
        private readonly PlexmatchOrderChange $hints,
    ) {}

    /**
     * @param callable(string, int): void $say Says what happens now and how far the run is, in percent.
     * @param callable(): bool $stop Whether the run ended, asked between two series.
     * @return Result<OrderRunReport>
     */
    public function run(Connection $connection, OrderRequest $request, callable $say, callable $stop): Result
    {
        $created = $this->servers->create($connection);
        if ($created === null) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' has no episode orders to set.')->withCategory(LogCategory::forClass(self::class));
        }
        $rowId = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        $targets = $this->targets->targets($connection, array_keys($request->wishes))->log($this->resultHandler, __METHOD__);
        if ($rowId->isFailure()) {
            return $rowId;
        }
        if ($targets->isFailure()) {
            return $targets;
        }
        // The changes the app keeps belong to the server, which may be another one at the address by now.
        $identified = $this->servers->identified($created)->log($this->resultHandler, __METHOD__);
        // The person reads the connection's own name and what happened, and the kind of failure
        // stays on the cause, so the task names the connection with why.
        if ($identified->isFailure()) {
            return ConnectionFailure::readFailure($connection, $identified, LogCategory::forClass(self::class));
        }
        $server = $identified->getValue();
        $adopted = $this->changes->adopt($rowId->getValue(), $server->id)->log($this->resultHandler, __METHOD__);
        if ($adopted->isFailure()) {
            return $adopted;
        }

        $report = new OrderRunReport();
        $todo = [];
        // A series the last sync found matched to another show is no target, and the run says so
        // rather than leave it out without a word.
        $held = array_map(static fn(OrderTarget $target): int => $target->titleId, $targets->getValue());
        $moved = $this->targets->movedAway($connection, array_values(array_diff(array_keys($request->wishes), $held)))->log($this->resultHandler, __METHOD__);
        foreach ($moved->isSuccess() ? $moved->getValue() : [] as $name) {
            $this->leaveNamed($report, $name, EpisodeOrderPlanner::movedAway($server->name(), $connection->type), $say, 0);
        }
        $count = count($targets->getValue());
        foreach ($targets->getValue() as $done => $target) {
            if ($stop()) {
                return Result::successWithObject($report);
            }
            $percent = (int) floor(20 * $done / max(1, $count));
            $say(SentenceEnd::of('Reading ' . $target->name), $percent);
            $read = $this->read($server, $target, $request->wishes[$target->titleId], $rowId->getValue())->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                $this->leave($report, $target, ReaderMessage::of($read), $say, $percent);
                continue;
            }
            [$shows, $orderId] = $read->getValue();
            $twin = self::twin($todo, $shows[0]);
            if ($twin !== null && $twin->orderId !== $orderId) {
                $this->leave($report, $target, $server->name() . ' holds it as the same show as ' . LogText::name($twin->target->name) . ' in another library, which is set to another order.', $say, $percent);
            } elseif ($twin !== null || $orderId === $shows[0]->orderId) {
                $report->same[] = $target->name;
            } else {
                $todo[] = new PendingOrder($target, $shows, $orderId);
            }
        }

        $save = null;
        $ledger = null;
        // The run lists the server's accounts once, for the save, each read again, and the put-back.
        $accounts = new RunWatchAccounts();
        // Only the series whose change can move watch marks are saved, and the rest are set without a save.
        // A pin keeps the order a series follows, so it moves no episode in a library of one, and
        // only the refresh of a second library can move marks there.
        $saving = array_values(array_filter($todo, static fn(PendingOrder $pending): bool => $request->preserves($pending->target->titleId)
            && ($request->wishes[$pending->target->titleId]->kind !== OrderWishKind::Pin || count($pending->shows) > 1)));
        if (!$request->dryRun && $saving !== []) {
            $saved = $this->save($connection, $saving, $say, $stop, $accounts)->log($this->resultHandler, __METHOD__);
            if ($saved->isFailure()) {
                return Result::dependencyFailure('The watch history was not saved, so no order was set. ' . ReaderMessage::of($saved))->withCategory(LogCategory::forClass(self::class))->withCause($saved);
            }
            $save = $saved->getValue();
            $report->save = $save->name;
            $report->unsaved = array_map(static fn(UnreadWatchAccount $account): string => $account->name, $save->unread);
            if ($request->putBack) {
                $kept = $this->keep($connection, $saving, $save, $accounts)->log($this->resultHandler, __METHOD__);
                if ($kept->isFailure()) {
                    return Result::dependencyFailure('No order was set. ' . ReaderMessage::of($kept))->withCategory(LogCategory::forClass(self::class))->withCause($kept);
                }
                $ledger = $kept->getValue();
            }
        }
        foreach ($todo as $done => $pending) {
            if ($stop()) {
                break;
            }
            $percent = 25 + (int) floor(75 * $done / count($todo));
            if ($request->dryRun) {
                $say(SentenceEnd::of('Comparing ' . $pending->target->name), $percent);
                $this->preview($server, $pending, $report, $say, $percent);
                continue;
            }
            $say('Setting ' . $pending->target->name . ' to ' . $pending->shows[0]->orderText($pending->orderId) . '.', $percent);
            $saved = in_array($pending, $saving, true);
            // Every series before this one, saved or not, is time in which its marks can change.
            $this->change($server, $pending, $request, $rowId->getValue(), $saved ? $save : null, $saved ? $ledger : null, $report, $say, $stop, $percent, count($todo) > 1, $accounts);
        }
        $report->owed = $report->owed || array_any($report->outcomes, static fn(OrderOutcome $outcome): bool => !$outcome->settled);
        $report->owed ? $ledger?->release() : $ledger?->finish();

        return Result::successWithObject($report);
    }

    /**
     * @param non-empty-list<PendingOrder> $todo
     * @return Result<WatchPutBackLedger>
     */
    private function keep(Connection $connection, array $todo, WatchHistorySave $save, RunWatchAccounts $accounts): Result
    {
        $paths = [];
        foreach ($todo as $pending) {
            $of = $this->targets->titlePaths($connection, $pending->shows[0]->guid);
            if ($of->isFailure()) {
                return $of;
            }
            $paths = [...$paths, ...$of->getValue()];
        }

        return $this->putBack->keep(array_values(array_unique($paths)), $connection, $save, $accounts);
    }

    /**
     * The series of the list the server holds as the same show.
     *
     * @param list<PendingOrder> $todo
     */
    private static function twin(array $todo, ServerShow $show): ?PendingOrder
    {
        return array_find($todo, static fn(PendingOrder $other): bool => $other->shows[0]->guid === $show->guid);
    }

    /** @return Result<array{non-empty-list<ServerShow>, string}> the series and the order it is to follow */
    private function read(OrderServer $server, OrderTarget $target, OrderWish $wish, int $connectionId): Result
    {
        $shows = $this->planner->shows($server, $target);
        if ($shows->isFailure()) {
            return $shows;
        }
        $change = $this->changes->find($connectionId, $server->id, $shows->getValue()[0]->guid);
        $elsewhere = $change->isFailure() || $change->getValue() !== null || $wish->kind !== OrderWishKind::Undo
            ? Result::successWithInt(0, '', LogLevel::Debug)
            : $this->changes->elsewhere($connectionId, $server->id, $shows->getValue()[0]->guid);
        if ($change->isFailure()) {
            return $change;
        }
        if ($elsewhere->isFailure()) {
            return $elsewhere;
        }
        // The run's log says it with the series' name, so a refusal is no line of its own.
        $orderId = $this->planner->resolve($target, $shows->getValue(), $wish, $change->getValue(), $elsewhere->getValue() > 0, $server->name())->withLogLevel(LogLevel::Debug);

        return $orderId->isFailure() ? $orderId : Result::successWithArray([$shows->getValue(), $orderId->getValue()], '', LogLevel::Debug);
    }

    /**
     * Saves what every account has watched of the series, in one save.
     *
     * @param non-empty-list<PendingOrder> $todo
     * @param callable(string, int): void $say
     * @param callable(): bool $stop
     * @return Result<WatchHistorySave>
     */
    private function save(Connection $connection, array $todo, callable $say, callable $stop, RunWatchAccounts $accounts): Result
    {
        $series = [];
        foreach ($todo as $pending) {
            foreach ($pending->shows as $show) {
                $series[$show->remoteId] = $pending->target->name;
            }
        }

        $reading = 'Reading what each account has watched of ' . (count($series) === 1 ? 'this series' : 'these ' . count($series) . ' series') . ': ';

        return $this->saver->save(
            $connection,
            NameMark::fromStars('*Set Episode Order in Media Servers*, before the change'),
            [],
            $series,
            // The saver reports each account as it begins, with how many are done, so the account being read is the next one.
            static fn(string $account, int $done, int $of) => $say($reading . number_format(min($done + 1, $of)) . ' of ' . number_format($of), 20 + (int) floor(5 * $done / max(1, $of))),
            $stop,
            whole: true,
            listed: $accounts,
        );
    }

    /** @param callable(string, int): void $say */
    private function leave(OrderRunReport $report, OrderTarget $target, string $reason, callable $say, int $percent): void
    {
        $this->leaveNamed($report, $target->name, $reason, $say, $percent);
    }

    /**
     * Leaves out the series named `$name` for `$reason`, as {@see leave()} does.
     *
     * @param callable(string, int): void $say
     */
    private function leaveNamed(OrderRunReport $report, string $name, string $reason, callable $say, int $percent): void
    {
        $report->left[$name] = $reason;
        $this->tell(LogText::name($name) . ' was left out. ' . $reason, $say, $percent);
    }

    /**
     * Says what became of a series on the run's progress line and keeps it in the run's log. The
     * closing line names only the first series of each kind and counts the files, and says that the
     * log of the run names the rest, so the log keeps a line for every series.
     *
     * @param callable(string, int): void $say
     */
    private function tell(string $line, callable $say, int $percent): void
    {
        $say($line, $percent);
        Result::success($line, LogLevel::Info)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
    }

    /** @param callable(string, int): void $say */
    private function preview(OrderServer $server, PendingOrder $pending, OrderRunReport $report, callable $say, int $percent): void
    {
        $target = $pending->target;
        $plan = $this->planner->plan($server, $target, $pending->shows, $pending->orderId, fresh: true)->log($this->resultHandler, __METHOD__);
        if ($plan->isFailure()) {
            $this->leave($report, $target, ReaderMessage::of($plan), $say, $percent);

            return;
        }
        $report->set[] = $target->name;
        $this->tell(SentenceEnd::of(SentenceEnd::joined([sprintf('%s would follow %s. %s', LogText::name($target->name), LogText::name($pending->shows[0]->orderText($pending->orderId)), self::countsText($plan->getValue())), $plan->getValue()->unlistedText()])), $say, $percent);
    }

    /**
     * @param callable(string, int): void $say
     * @param callable(): bool $stop
     * @param bool $again Whether the marks are read again first, because other series came before this one.
     */
    private function change(OrderServer $server, PendingOrder $pending, OrderRequest $request, int $connectionId, ?WatchHistorySave $save, ?WatchPutBackLedger $ledger, OrderRunReport $report, callable $say, callable $stop, int $percent, bool $again, RunWatchAccounts $accounts): void
    {
        $target = $pending->target;
        $done = $this->changeOne($server, $pending, $request, $connectionId, $save, $ledger, $stop, $again, $accounts)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            $report->left[$target->name] = ReaderMessage::of($done);
            // A server that does not say whether it took the order may have moved the marks.
            $report->owed = $report->owed || ($ledger !== null && $done->isRuntimeFailure());
            $this->tell(LogText::name($target->name) . ' was not set. ' . ReaderMessage::of($done), $say, $percent);

            return;
        }
        $outcome = $done->getValue();
        $report->set[] = $target->name;
        $report->setIds[] = $target->titleId;
        $report->outcomes[$target->name] = $outcome;
        $report->namesById[$target->titleId] = $target->name;
        $this->tell(SentenceEnd::of(SentenceEnd::joined([LogText::name($target->name) . ' is set.', $outcome->logText()])), $say, $percent);
    }

    /**
     * @param callable(): bool $stop
     * @return Result<OrderOutcome>
     */
    private function changeOne(OrderServer $server, PendingOrder $pending, OrderRequest $request, int $connectionId, ?WatchHistorySave $save, ?WatchPutBackLedger $ledger, callable $stop, bool $again, RunWatchAccounts $accounts): Result
    {
        $paths = $this->targets->titlePaths($server->connection, $pending->shows[0]->guid);
        if ($paths->isFailure()) {
            return $paths;
        }
        // This run's own ledger names its series, so only a run without one asks for another's.
        $opened = $ledger === null ? $this->writers->claim(SeriesWriters::SET_EPISODE_ORDER, $paths->getValue()) : $this->writers->open(SeriesWriters::SET_EPISODE_ORDER);
        $claimed = $opened->isFailure() || $ledger === null ? $opened : $this->writers->take($opened->getValue(), $paths->getValue());
        if ($claimed->isFailure()) {
            // Nothing was sent, so nothing is owed, which a runtime failure would say.
            return Result::dependencyFailure(ReaderMessage::of($claimed), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class))->withCause($claimed);
        }
        $claim = $opened->getValue();
        try {
            return $this->changeClaimed($server, $pending, $paths->getValue(), $request, $connectionId, $save, $ledger, $stop, $again, $accounts);
        } finally {
            $claim->release();
        }
    }

    /**
     * @param list<string> $titlePaths
     * @param callable(): bool $stop
     * @return Result<OrderOutcome>
     */
    private function changeClaimed(OrderServer $server, PendingOrder $pending, array $titlePaths, OrderRequest $request, int $connectionId, ?WatchHistorySave $save, ?WatchPutBackLedger $ledger, callable $stop, bool $again, RunWatchAccounts $accounts): Result
    {
        $target = $pending->target;
        $orderId = $pending->orderId;
        $read = $this->read($server, $target, $request->wishes[$target->titleId], $connectionId);
        if ($read->isFailure()) {
            return $read;
        }
        [$shows, $orderNow] = $read->getValue();
        if ($orderNow !== $orderId) {
            return Result::dependencyFailure('The series changed in ' . $server->name() . ' while the run was going on.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        // A Jellyfin or Emby series is counted from the provider's order as the provider lists it now.
        $plan = $this->planner->plan($server, $target, $shows, $orderId, fresh: true);
        if ($plan->isFailure()) {
            return $plan;
        }
        if ($save !== null && $again) {
            $read = $this->readAgain($server->connection, $titlePaths, $target, $shows, $save, $ledger, $accounts);
            if ($read->isFailure()) {
                return $read;
            }
            $save = $read->getValue();
        }
        if ($ledger !== null && !$ledger->changing()) {
            return Result::fileSystemFailure('The data folder took no note of the change.')->withCategory(LogCategory::forClass(self::class));
        }
        // What the dialog kept of the series no longer holds once its order is asked to change, even
        // when Plex refuses, because a refused request may have been taken. The dialog sends the
        // order its summary names for a series on a page it does not show, and that summary must
        // never name the order the series had before this run.
        $this->kept->forget($connectionId, [$target->titleId])->log($this->resultHandler, __METHOD__);
        $set = $this->set($server, $target, $shows[0], $orderId, $connectionId);
        if ($set->isFailure()) {
            return $set;
        }
        // Plex keeps the number a hint of the app's .plexmatch gave a file after the order changes,
        // so hints of another order are emptied, and a scan of the folder undoes them. Undo puts back
        // what the Set changed, so it writes back the hints the Set emptied when they are of the
        // order it goes back to.
        $undo = $request->wishes[$target->titleId]->kind === OrderWishKind::Undo;
        $emptied = $this->hints->emptyFor($server->connection, $titlePaths, $orderId);
        $restored = $undo ? $this->hints->restoreFor($server->connection, $titlePaths, $orderId) : Result::successWithArray([], '', LogLevel::Debug);
        $scanned = array_merge($emptied->isSuccess() ? $emptied->getValue() : [], $restored->isSuccess() ? $restored->getValue() : []);
        if ($scanned !== []) {
            $this->hints->scan($server->connection, $server->baseUrl, array_values(array_unique(array_map(static fn(ServerShow $show): string => $show->libraryId, $shows))), $scanned);
        }
        // A series set without a save has nothing to put back, whatever the run asks of the others.
        $outcome = $this->outcome($server, $plan->getValue(), $request->putBack && $save !== null, $save, $stop, $accounts);
        if ($emptied->isFailure()) {
            $outcome = $outcome->withWarning('Tabularr could not empty the .plexmatch file it wrote for the series, so ' . $server->name() . ' may still show files at the episodes its hints name');
        }
        if ($restored->isFailure()) {
            $outcome = $outcome->withWarning('Tabularr could not write back the .plexmatch file the change emptied, so ' . $server->name() . ' may show some files as the wrong episode until Write .plexmatch Files runs again');
        }
        $this->syncAgain($server, $shows[0]);
        // The order is set by now, so a row that is not written is logged and calls it no other.
        $noted = $undo
            ? $this->changes->forget($connectionId, $server->id, $shows[0]->guid)
            : $this->changes->recordOutcome($connectionId, $server->id, $shows[0]->guid, $outcome);
        $noted->log($this->resultHandler, __METHOD__);
        $this->followUps->forget($connectionId, $target->titleId)->log($this->resultHandler, __METHOD__);
        if ($outcome->waiting !== [] && !$undo) {
            $this->followUps->owe(new OrderFollowUp($connectionId, $target->titleId, $server->id, $shows[0]->guid, 0, $outcome->waiting, $outcome->kept(), $outcome->keptKind()))
                ->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithObject($outcome);
    }

    /**
     * The save that holds the series' marks of now. A run over many series takes hours, and what was
     * watched since its start belongs to the file it was watched from.
     *
     * @param list<string> $titlePaths
     * @param non-empty-list<ServerShow> $shows
     * @return Result<WatchHistorySave>
     */
    private function readAgain(Connection $connection, array $titlePaths, OrderTarget $target, array $shows, WatchHistorySave $save, ?WatchPutBackLedger $ledger, RunWatchAccounts $accounts): Result
    {
        $series = array_fill_keys(array_map(static fn(ServerShow $show): string => $show->remoteId, $shows), $target->name);
        $again = $this->putBack->readOneAgain($ledger, $connection, $save, $titlePaths, $series, $accounts);

        return $again->isFailure()
            ? Result::dependencyFailure('Its watch history could not be read again. ' . ReaderMessage::of($again), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($again)
            : $again;
    }

    /** Reads what the server now says of the series, so the app's own pages follow at once. */
    private function syncAgain(OrderServer $server, ServerShow $show): void
    {
        $service = MediaServerService::tryFrom($server->connection->type);
        $paths = $this->targets->titlePaths($server->connection, $show->guid)->log($this->resultHandler, __METHOD__);
        if ($service !== null && $paths->isSuccess() && $paths->getValue() !== []) {
            $this->sync->syncScopedForPaths($service, [], new MediaServerSyncRequest(
                sweep: false,
                fullWalk: false,
                pendingTitlePaths: [$server->connection->id => $paths->getValue()],
            ));
        }
    }

    /**
     * Keeps the change and sends it. A request that failed may have been taken all the same, so the
     * server is asked what it has before the kept change is taken back.
     *
     * @return Result<null>
     */
    private function set(OrderServer $server, OrderTarget $target, ServerShow $show, string $orderId, int $connectionId): Result
    {
        $before = $this->changes->find($connectionId, $server->id, $show->guid);
        if ($before->isFailure()) {
            return $before;
        }
        $kept = $this->changes->record($connectionId, $server->id, $show, $orderId);
        if ($kept->isFailure()) {
            return $kept;
        }
        $set = $server->orders->setOrder($server->connection, $server->baseUrl, $show, $orderId);
        if ($set->isSuccess()) {
            return $set;
        }
        $shows = $this->planner->shows($server, $target)->log($this->resultHandler, __METHOD__);
        if ($shows->isFailure() || $shows->getValue()[0]->orderId === $orderId) {
            // A server that does not say keeps its row, which Undo compares with the server first.
            return $shows->isFailure()
                ? Result::runtimeFailure(ReaderMessage::of($set), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($set)
                : Result::success('', LogLevel::Debug);
        }
        $taken = $this->changes->putBack($connectionId, $server->id, $show->guid, $before->getValue())->log($this->resultHandler, __METHOD__);

        return $taken->isFailure() ? $taken : $set;
    }

    /**
     * What became of the series and its watch marks. The order is set by now, whatever else fails.
     *
     * @param callable(): bool $stop
     */
    private function outcome(OrderServer $server, EpisodeOrderPlan $plan, bool $putBack, ?WatchHistorySave $save, callable $stop, RunWatchAccounts $accounts): OrderOutcome
    {
        $shown = $this->shown($server, $plan)->log($this->resultHandler, __METHOD__);
        if ($shown->isFailure()) {
            $label = $server->name();

            return $save === null
                ? new OrderOutcome($label . ' did not answer after the change, so Tabularr did not see whether ' . $label . ' shows each episode as it listed', OrderOutcome::WARNING)
                : new OrderOutcome($label . ' did not answer after the change, so the watch history was not compared', OrderOutcome::WARNING, !$putBack);
        }
        if ($save === null) {
            return OrderOutcome::of(null, false)->withShown($shown->getValue());
        }
        $restored = $this->restorer->restore($save, $server->connection, new WatchRestoreRequest(
            exact: true,
            dryRun: !$putBack,
            seriesIds: array_map(static fn(ServerShow $show): string => $show->remoteId, $plan->shows),
        ), null, $stop, null, $accounts)->log($this->resultHandler, __METHOD__);
        if ($restored->isFailure()) {
            return new OrderOutcome('The watch history could not be compared', OrderOutcome::WARNING, !$putBack);
        }

        return $putBack && $stop()
            ? new OrderOutcome('The watch history was not put back to its end', OrderOutcome::WARNING, false)
            : OrderOutcome::of($restored->getValue(), $putBack)->withShown($shown->getValue());
    }

    /**
     * Reads the series once in each library right after the change, the one the order was set
     * through and each other one after the server was asked to refresh it there, which it does not
     * do by itself. Nothing waits for the server: a file it does not show as its list gives it yet
     * is read again later.
     *
     * @return Result<OrderShown>
     */
    private function shown(OrderServer $server, EpisodeOrderPlan $plan): Result
    {
        $planned = [];
        $episodes = [];
        foreach ($plan->shows as $index => $show) {
            if ($index > 0) {
                $asked = $server->orders->refresh($server->connection, $server->baseUrl, $show);
                if ($asked->isFailure()) {
                    return $asked;
                }
            }
            $read = $server->orders->episodes($server->connection, $server->baseUrl, $show);
            if ($read->isFailure()) {
                return $read;
            }
            $planned = [...$planned, ...$plan->of($show)];
            $episodes = [...$episodes, ...$read->getValue()];
        }

        return Result::successWithObject(OrderShown::of($server->name(), $planned, $episodes, $plan->unlistedText()), '', LogLevel::Debug);
    }

    /**
     * What a plan does to the files, in one sentence, each file once, or a sentence for each library
     * that holds files of its own, which names it.
     */
    public static function countsText(EpisodeOrderPlan $plan): string
    {
        $sentences = [];
        foreach ($plan->countsByLibrary() as $library => $counts) {
            $parts = [];
            foreach ([
                [OrderResult::StaysRight, 'stays right', 'stay right'],
                [OrderResult::BecomesRight, 'becomes right', 'become right'],
                [OrderResult::BecomesWrong, 'becomes wrong', 'become wrong'],
                [OrderResult::BecomesUnmatched, 'becomes unmatched', 'become unmatched'],
                [OrderResult::StaysWrong, 'stays wrong', 'stay wrong'],
                [OrderResult::StaysUnmatched, 'stays unmatched', 'stay unmatched'],
                [OrderResult::Unknown, 'is not known', 'are not known'],
            ] as [$result, $one, $many]) {
                $count = $counts[$result->value] ?? 0;
                if ($count > 0) {
                    $parts[] = CountFormatter::withNoun($count, $one, $many);
                }
            }
            $sentences[] = ($library === '' ? '' : 'In ' . $library . ', ') . implode(', ', $parts) . '.';
        }

        return implode(' ', $sentences);
    }
}
