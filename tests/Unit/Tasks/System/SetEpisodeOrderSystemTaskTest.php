<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\OrderFollowUps;
use App\MediaServer\EpisodeOrders\OrderOutcome;
use App\MediaServer\EpisodeOrders\OrderRequest;
use App\MediaServer\EpisodeOrders\OrderRunReport;
use App\MediaServer\EpisodeOrders\OrderShown;
use App\MediaServer\EpisodeOrders\OrderSoonReads;
use App\MediaServer\EpisodeOrders\OrderWaitingFile;
use App\MediaServer\EpisodeOrders\OrderWish;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\Realtime\Mercure\Events\ProviderMatchesChangedEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\SetEpisodeOrderSystemTask;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Realtime\RecordingMercurePublisher;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/** Set Episode Order in Plex: its permissions, its options, and what it says. */
final class SetEpisodeOrderSystemTaskTest extends EpisodeOrderDatabaseTest
{
    /**
     * The closing line says what the server showed of a series under the series' own name, and keeps
     * "Watch history:" for what became of its watch marks, because the files Plex's list gives another
     * episode or the files that wait for Plex say nothing about watch marks (lab guest 1085, 2026-12-08).
     */
    public function testTheClosingLineSaysWhatTheServerShowedApartFromTheWatchHistory(): void
    {
        $shown = new OrderShown('Plex', ['S06E06 And the Rom-Commie', 'S06E07 And the Sophie Doll']);
        $report = new OrderRunReport();
        $report->set = ['2 Broke Girls (2011)'];
        $report->outcomes['2 Broke Girls (2011)'] = OrderOutcome::of(null, false)->withShown($shown);
        $request = new OrderRequest([213 => OrderWish::forOrder('tvdbDvd')], false, false);

        self::assertSame(
            "2 Broke Girls (2011): Plex's list of this order puts 2 files at another episode or leaves them out, and the log of the run names them.",
            SetEpisodeOrderSystemTask::sentence($report, $request),
        );
        $report->outcomes['2 Broke Girls (2011)'] = new OrderOutcome('All as saved', OrderOutcome::GOOD)->withShown($shown);
        self::assertSame(
            "2 Broke Girls (2011): Plex's list of this order puts 2 files at another episode or leaves them out, and the log of the run names them. Watch history: all as saved.",
            SetEpisodeOrderSystemTask::sentence($report, $request),
        );
    }

    /**
     * The closing line, which the toast shows, stays short: it counts the files a server's list puts
     * elsewhere and leaves their names to the log of the run, and it says Tabularr reads the series
     * again without the minutes. The log names each file, and a name that ends a sentence itself,
     * such as "S01E22 The End?", gets no full stop after it.
     */
    public function testTheClosingLineCountsTheFilesAndTheLogNamesThem(): void
    {
        $waiting = [new OrderWaitingFile('41', new ServerEpisode('41', 2, 1, 'g1', 'I Met My Best Friend in the Bathroom'), 'S02E01 I Met My Best Friend in the Bathroom')];
        $shown = new OrderShown('Emby', ['S01E21 Goodbye', 'S01E22 The End?'], $waiting);
        $outcome = new OrderOutcome('1 mark moved', OrderOutcome::WARNING)->withShown($shown);
        $report = new OrderRunReport();
        $report->set = ['Kodocha (1996)'];
        $report->outcomes['Kodocha (1996)'] = $outcome;

        self::assertSame(
            "Kodocha (1996): 1 mark moved. Emby's list of this order puts 2 files at another episode or leaves them out, and the log of the run names them. Emby is still applying the new order, so Tabularr reads the series again.",
            SetEpisodeOrderSystemTask::sentence($report, new OrderRequest([], false, false)),
        );
        self::assertSame(
            "1 mark moved. Emby's list of this order puts 2 files at another episode or leaves them out: S01E21 Goodbye and S01E22 The End? Emby is still applying the new order, so Tabularr reads the series again within a minute, and 5 and 15 minutes after the change",
            $outcome->text,
            'The log keeps every name, with no full stop after the question mark.',
        );
    }

    /**
     * A series whose follow-up the read a minute after the change stopped, because the server still
     * showed the same files otherwise, no longer says the server is still applying the order in the
     * closing line and the toast: it names those files as a warning, as the card and Set in Media
     * Servers do, and the run needs a look.
     */
    public function testTheClosingLineNamesTheFilesOfASeriesTheReadAMinuteAfterTheChangeStopped(): void
    {
        $waiting = [new OrderWaitingFile('41', new ServerEpisode('41', 2, 1, 'g1', 'Phone Home'), 'S01E11 Phone Home')];
        $report = new OrderRunReport();
        $report->set = ['Foster\'s (2004)'];
        $report->namesById = [4 => 'Foster\'s (2004)'];
        $report->outcomes['Foster\'s (2004)'] = new OrderOutcome('All as saved', OrderOutcome::GOOD)->withShown(new OrderShown('Plex', [], $waiting));
        $request = new OrderRequest([4 => OrderWish::forOrder('tvdbAiring')], false, false);
        self::assertStringContainsString('Plex is still applying the new order', SetEpisodeOrderSystemTask::sentence($report, $request));

        $report->afterSoonReads(new OrderSoonReads([], [4 => new OrderShown('Plex', [], $waiting)->stillText()]));

        self::assertSame(
            "Foster's (2004): All as saved. Plex still shows 1 file elsewhere than its list of this order puts it: S01E11 Phone Home.",
            SetEpisodeOrderSystemTask::sentence($report, $request),
        );
        self::assertTrue($report->hasWarnings(), 'The run needs a look.');
    }

    /**
     * A server that did not answer is named first, by the connection's name, with why, and the run
     * ends Completed with errors, as Look for New Orders does from the same dialog.
     */
    public function testAServerThatDidNotAnswerIsNamedWithWhy(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->orders->away = true;
        $this->orders->awayAs = ConnectionFailure::Refused;

        $result = $this->runWith(['series' => ['1=order:tvdbDvd']]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertSame('Plex did not answer, so no episode order was set there. Nothing is accepting connections at 127.0.0.1:32400.', $result->getMessage());
    }

    /** A server the connection monitor holds unavailable is asked nothing, and the message says since when and why. */
    public function testAServerTheMonitorHoldsUnavailableIsAskedNothing(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->outages = ['plex-1' => new ConnectionOutage('2026-12-10 09:00:00', 'Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.')];

        // A server that is asked would time out, which the message would say.
        $this->orders->away = true;
        $this->orders->awayAs = ConnectionFailure::TimedOut;

        $result = $this->runWith(['series' => ['1=order:tvdbDvd'], 'dry_run' => true]);

        self::assertSame([], $this->orders->reads);
        self::assertTrue($result->isSuccess(), "the run ends, and its message names the held server");
        self::assertSame(
            UnbrokenTimes::in('Plex was left out, so no episode order was checked there, because it has been unavailable since 2026-12-10 09:00:00. Plex did not answer at 127.0.0.1:32400; nothing is accepting connections there.'),
            $result->getMessage(),
        );
    }

    public function testNothingIsSetUntilTheConnectionPermitsIt(): void
    {
        $refused = $this->runWith(['series' => ['1=order:tvdbDvd']]);

        self::assertTrue($refused->isFailure());
        self::assertSame(NameMark::fromStars('*Allow Setting Episode Orders* is off in Tabularr\'s Plex connection. Open Plex on the *Connections* page of *Settings*, and turn on *Allow Setting Episode Orders* under *Plex Permissions*.'), $refused->getMessage());
        self::assertSame([], $this->orders->asked);
        self::assertTrue($this->runWith(['series' => ['1=order:tvdbDvd'], 'dry_run' => true])->isSuccess(), 'A dry run needs no permission.');

        $this->allowed = [ConnectionChange::EpisodeOrders];
        self::assertSame('1 series set.', $this->runWith(['series' => ['1=order:tvdbDvd']])->getMessage());
        self::assertSame(['set 900 tvdbDvd'], $this->orders->asked);
    }

    public function testPuttingBackNeedsTheSaveAndItsOwnPermission(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];

        self::assertSame(NameMark::fromStars('*Allow Writing Watch History* is off in Tabularr\'s Plex connection. Open Plex on the *Connections* page of *Settings*, and turn on *Allow Writing Watch History* under *Plex Permissions*.'), $this->runWith(['series' => ['1=order:tvdbDvd'], 'save_first' => true, 'put_back' => true])->getMessage());
        $this->allowed = [ConnectionChange::EpisodeOrders, ConnectionChange::WatchHistory];
        self::assertSame('Watch history can be put back only when it is saved first.', $this->runWith(['series' => ['1=order:tvdbDvd'], 'put_back' => true])->getMessage());
        self::assertSame([], $this->orders->asked);
        self::assertSame('Watch history: all as saved. 1 series set.', $this->runWith(['series' => ['1=order:tvdbDvd'], 'save_first' => true, 'put_back' => true])->getMessage());
    }

    public function testARunEndsWhenItsPermissionIsTakenAway(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $registry = self::createStub(ConnectionRegistry::class);
        $calls = 0;
        $registry->method('getConnection')->willReturnCallback(function () use (&$calls): Connection {
            $this->allowed = ++$calls === 1 ? [ConnectionChange::EpisodeOrders] : [];

            return $this->connection();
        });

        self::assertSame(
            NameMark::fromStars('No order was set. The run ended early. *Allow Setting Episode Orders* is off in Tabularr\'s Plex connection. Open Plex on the *Connections* page of *Settings*, and turn on *Allow Setting Episode Orders* under *Plex Permissions*.'),
            $this->runWith(['series' => ['1=order:tvdbDvd']], $registry)->getMessage(),
        );
        self::assertSame([], $this->orders->asked);
    }

    /** A paused connection takes no order, and one that comes to be paused while the run goes on ends it. A dry run still reads. */
    public function testAPausedConnectionTakesNoOrder(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->paused = 'Plex answers as another server.';

        self::assertSame('Plex answers as another server.', $this->runWith(['series' => ['1=order:tvdbDvd']])->getMessage());
        self::assertSame([], $this->orders->asked);
        self::assertTrue($this->runWith(['series' => ['1=order:tvdbDvd'], 'dry_run' => true])->isSuccess());

        $this->paused = '';
        $registry = self::createStub(ConnectionRegistry::class);
        $calls = 0;
        $registry->method('getConnection')->willReturnCallback(function () use (&$calls): Connection {
            $this->paused = ++$calls === 1 ? '' : 'Plex answers as another server.';

            return $this->connection();
        });
        $this->orders->asked = [];
        self::assertSame('No order was set. The run ended early. Plex answers as another server.', $this->runWith(['series' => ['1=order:tvdbDvd']], $registry)->getMessage());
        self::assertSame([], $this->orders->asked);
    }

    /**
     * A run that is not started from the dialog, such as one from the API or one that waited in
     * the queue, reads Series to Preserve from its stored options as the form keeps them, as text,
     * and an empty list saves every series of the run.
     */
    public function testSeriesToPreserveIsReadFromTheStoredOptions(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders, ConnectionChange::WatchHistory];

        self::assertSame('1 series set.', $this->runWith(['series' => ['1=order:tvdbDvd'], 'save_first' => true, 'put_back' => true, 'preserve' => ['2']])->getMessage());
        self::assertSame([], (new WatchHistoryStore($this->logger))->saves(), 'A series the list does not name is set without a save.');

        self::assertSame('Watch history: all as saved. 1 series set.', $this->runWith(['series' => ['1=order:tvdbAiring'], 'save_first' => true, 'put_back' => true, 'preserve' => []])->getMessage());
        self::assertCount(1, (new WatchHistoryStore($this->logger))->saves(), 'An empty list saves every series.');

        self::assertSame('Watch history: all as saved. 1 series set.', $this->runWith(['series' => ['1=order:tvdbDvd'], 'save_first' => true, 'put_back' => true, 'preserve' => '1'])->getMessage());
        self::assertCount(2, (new WatchHistoryStore($this->logger))->saves());
    }

    /**
     * A run that set an order tells every open page which series it set, so a view of Metadata
     * Matches that shows one of them, in this tab or another, is drawn again and its card leaves a
     * view it no longer belongs to. A dry run and a run that set nothing tell nothing.
     */
    public function testARunThatSetAnOrderTellsEveryPageWhichSeriesItSet(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];

        self::assertTrue($this->runWith(['series' => ['1=order:tvdbDvd'], 'dry_run' => true])->isSuccess());
        self::assertSame([], $this->published, 'A dry run sets nothing.');
        self::assertSame('1 series set.', $this->runWith(['series' => ['1=order:tvdbDvd']])->getMessage());

        self::assertEquals([new ProviderMatchesChangedEvent([1], redraw: true)], $this->published);
    }

    /**
     * The run keeps going while the server is still applying the new order and
     * reads the series again soon after the change, so the closing line and the toast say no more that
     * Tabularr reads the series again once a read found the server showing every file. A dry run reads nothing.
     */
    public function testARunReadsTheSeriesAgainSoonAndItsClosingLineNamesNoWaitOnceTheServerShowsIt(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->orders->lags = true;
        $waits = 'Plex is still applying the new order, so Tabularr reads the series again';

        self::assertTrue($this->runWith(['series' => ['1=order:tvdbDvd'], 'dry_run' => true])->isSuccess());
        self::assertSame([], $this->soonAsked, 'A dry run sets nothing, so it reads nothing again.');

        self::assertStringContainsString($waits, $this->runWith(['series' => ['1=order:tvdbDvd']])->getMessage(), 'No read found Plex done.');
        self::assertSame([[1]], $this->soonAsked, 'The run read the series it set again.');

        $this->soonShown = [1];
        $this->exec('DELETE FROM mediaserver_order_changes');
        $this->orders->order = '';
        $message = $this->runWith(['series' => ['1=order:tvdbDvd']])->getMessage();
        self::assertStringNotContainsString($waits, $message, 'A read soon after the change found Plex done.');
        self::assertStringStartsWith('1 series set.', $message);
    }

    /**
     * The task runs one at a time, so another Set Episode Order that waits in
     * the queue ends this run's reads soon after its change at once, rather than up to a minute later,
     * and its change starts at once. The series Plex is still applying keeps its first owed read, which
     * Finish Media Server Reads makes a minute after the change, so its card's Updating still clears at
     * that read, and the closing line's "within a minute" holds.
     */
    public function testAnotherSetEpisodeOrderInTheQueueEndsTheReadsSoonAfterTheChangeAtOnce(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->orders->lags = true;
        $this->logger = $spy = new SpyLogger();
        $this->queued = [['id' => 10]];
        $this->soon = $this->readsSoonAfterTheChange();
        $started = microtime(true);

        $message = $this->runWith(['series' => ['1=order:tvdbDvd']])->getMessage();

        self::assertLessThan(4.0, microtime(true) - $started, 'The run waited for no read 5 seconds after the change.');
        self::assertStringContainsString('Plex is still applying the new order, so Tabularr reads the series again', $message);
        $row = $this->db->querySingle('SELECT reads, set_at, next_read_at FROM runtime.mediaserver_order_follow_ups', true);
        self::assertIsArray($row, 'The series still waits for Plex.');
        self::assertSame(0, $row['reads'], 'No read was made, so Finish Media Server Reads makes the first owed read.');
        self::assertIsString($row['set_at']);
        self::assertSame(DbClock::fromTimestamp((DbClock::parse($row['set_at']) ?? 0) + 60), $row['next_read_at'], 'The first owed read is a minute after the change, not held past it.');
        self::assertSame([[[TaskKeys::of(SetEpisodeOrderSystemTask::class)], 1]], $this->queueAsked, 'The queue was asked once, for one waiting run of this task.');
        self::assertContains(
            NameMark::fromStars('Another run of *Set Episode Order* waits, so this run stops reading the series it set again, and *Finish Media Server Reads* reads those the server does not show in the new order yet.'),
            $spy->messagesAt(LogLevel::Info),
        );
    }

    /**
     * A queue that cannot be read stops no read soon after the change, because the reads are what
     * clears a card's Updating, and the failure is logged once in the run rather than at every check.
     * With no run waiting, the reads go on too.
     */
    public function testAQueueThatCannotBeReadStopsNoReadSoonAfterTheChange(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->logger = $spy = new SpyLogger();

        self::assertTrue($this->runWith(['series' => ['1=order:tvdbDvd']])->isSuccess());
        self::assertSame([[false, false, false]], $this->stopped, 'No run waits.');

        $this->queueFails = true;
        $this->queueAsked = [];
        $this->exec('DELETE FROM mediaserver_order_changes');
        $this->orders->order = '';
        self::assertTrue($this->runWith(['series' => ['1=order:tvdbDvd']])->isSuccess());
        self::assertSame([[false, false, false], [false, false, false]], $this->stopped, 'The reads go on.');
        self::assertCount(1, $this->queueAsked, 'A queue that failed is asked nothing more in the run.');
        self::assertCount(1, array_filter($spy->messagesAt(LogLevel::Error), static fn(string $message): bool => str_contains($message, 'The queue could not be read.')));
    }

    public function testAnOptionThatDoesNotReadIsRefused(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];

        self::assertSame('The order 1=nonsense does not read.', $this->runWith(['series' => ['1=nonsense']])->getMessage());
        self::assertSame('The order x=library does not read.', $this->runWith(['series' => ['x=library']])->getMessage());
        self::assertSame('No series was chosen.', $this->runWith(['series' => []])->getMessage());
        self::assertSame('The media server is off, deleted, or has no episode orders.', $this->runWith(['series' => ['1=library'], 'connection_ids' => [99]])->getMessage());
    }

    public function testItNamesWhatWasLeftOutAndWhatNeedsALook(): void
    {
        $report = new OrderRunReport();
        $report->set = ['A', 'B', 'C'];
        $report->same = ['D'];
        $report->left = ['E' => 'Plex no longer lists this order.'];
        $report->unsaved = ['Alex'];
        $report->outcomes = ['A' => new OrderOutcome('All as saved', 'good'), 'B' => new OrderOutcome('2 marks put back', 'good'), 'C' => new OrderOutcome('1 mark moved', 'warning')];
        $request = new OrderRequest([], true, true);

        self::assertSame(
            'C: 1 mark moved. The watch history of 2 series is as saved. The watch history of Alex was not saved. E was left out. Plex no longer lists this order.',
            SetEpisodeOrderSystemTask::sentence($report, $request),
        );
        self::assertTrue($report->hasWarnings());
        $report->owed = true;
        self::assertStringContainsString(NameMark::fromStars(' *Restore Watch History After Renames* puts back what is left.'), SetEpisodeOrderSystemTask::sentence($report, $request));
        self::assertSame('No order was set.', SetEpisodeOrderSystemTask::sentence(new OrderRunReport(), $request));
        self::assertSame('No order would be set.', SetEpisodeOrderSystemTask::sentence(new OrderRunReport(), new OrderRequest([], true, true, true)));
    }

    public function testALongRunNamesTheFirstOfEachKindAndCountsTheRest(): void
    {
        $report = new OrderRunReport();
        $report->left = array_fill_keys(['A', 'B', 'C', 'D', 'E'], 'Plex no longer lists this order.') + ['F' => 'Changed in Plex since.', 'G' => 'Changed in Plex since.'];
        $report->outcomes = array_map(static fn(): OrderOutcome => new OrderOutcome('1 mark moved', 'warning'), array_flip(['K', 'L', 'M', 'N', 'O']));

        self::assertSame(
            'No order was set. K: 1 mark moved. L: 1 mark moved. M: 1 mark moved. 2 more series need a look, and the log of the run names them.'
            . ' A, B, C, and 2 more were left out. Plex no longer lists this order. F and G were left out. Changed in Plex since.',
            SetEpisodeOrderSystemTask::sentence($report, new OrderRequest([], true, true)),
        );
    }

    /** Why the connection is paused now, '' while it is not. */
    private string $paused = '';

    /** @var list<MercureEvent> What the runs told every open page. */
    private array $published = [];

    private function publisher(): MercurePublisher
    {
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, MercureEvent $event): Result {
            self::assertSame(MercureTopics::tasks(), $topic);
            $this->published[] = $event;

            return Result::success('Published.');
        });

        return $publisher;
    }

    /** @var list<list<int>> the series each run asked to read again soon after its change */
    private array $soonAsked = [];

    /** @var list<int> the series a read soon after the change finds the server showing */
    private array $soonShown = [];

    /** @var list<list<bool>> what the run's stop said each of the three times each stand-in for the reads soon after the change asked it */
    private array $stopped = [];

    /** The reads soon after the change, or null for a stand-in that reads nothing. */
    private ?OrderFollowUps $soon = null;

    private function soonReads(): OrderFollowUps
    {
        $soon = self::createStub(OrderFollowUps::class);
        $soon->method('readSoon')->willReturnCallback(function (mixed $connection, array $titleIds, callable $say, callable $stop): OrderSoonReads {
            $this->soonAsked[] = array_values(array_map(static fn(mixed $id): int => is_int($id) ? $id : 0, $titleIds));
            $this->stopped[] = [(bool) $stop(), (bool) $stop(), (bool) $stop()];

            return new OrderSoonReads($this->soonShown);
        });

        return $soon;
    }

    /** The reads soon after the change as a run makes them, which wait as long as they say. */
    private function readsSoonAfterTheChange(): OrderFollowUps
    {
        $sync = self::createStub(MediaServerSync::class);
        $sync->method('syncScopedForPaths')->willReturn([]);

        return new OrderFollowUps(
            $this->followUps(),
            $this->orderServers(),
            $this->targets(),
            $this->planner(),
            $this->changes(),
            $this->connectionRows(),
            $sync,
            new ResultHandler($this->logger),
            new RecordingMercurePublisher(),
        );
    }

    /** @var list<array<string, int>> the runs of the task that wait in the queue */
    private array $queued = [];

    /** Whether the queue cannot be read. */
    private bool $queueFails = false;

    /** @var list<array{mixed, mixed}> the task keys and the limit of each time the run asked the queue */
    private array $queueAsked = [];

    private function queue(): TaskQueueRepository
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('listQueuedJobsByTaskKeys')->willReturnCallback(function (array $taskKeys, int $limit): Result {
            $this->queueAsked[] = [$taskKeys, $limit];

            return $this->queueFails ? Result::databaseFailure('The queue could not be read.') : Result::successWithArray($this->queued);
        });

        return $queue;
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<mixed>
     */
    private function runWith(array $options, ?ConnectionRegistry $registry = null): Result
    {
        $task = new SetEpisodeOrderSystemTask($this->orderServers(), $registry ?? StubConnectionRegistry::of([$this->connection()]), $this->connectionRows(), $this->runner(), new TaskDeadline(new SettableMonotonicClock()), self::createStub(VersionedCache::class), new ResultHandler($this->logger), new \Tests\Support\StubMediaServerPause(fn(): string => $this->paused), $this->publisher(), $this->reach(), $this->soon ?? $this->soonReads(), $this->queue());
        $context = new TaskExecutionContext(9, TaskKeys::of(SetEpisodeOrderSystemTask::class), $options + ['connection_ids' => [2]], [], null);

        $checked = $task->execute($context, self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }
}
