<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventBuffer;
use App\Core\Events\EventEntry;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRepository;
use App\Core\Events\EventType;
use App\Core\Events\FlushedEventsAnnouncer;
use App\Core\Events\OutboxFlush;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class EventFlusherTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private ?SqliteConnection $db = null;

    protected function tearDown(): void
    {
        $this->db?->close();
    }

    /** The connection {@see realRepository()} opened. */
    private function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }
    public function testEmptyDrainDoesNothing(): void
    {
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::never())->method('land');
        $announcer = $this->createMock(FlushedEventsAnnouncer::class);
        $announcer->expects(self::never())->method('announceFlushed');

        $flusher = new EventFlusher(
            new EventBuffer(),
            $repository,
            $announcer,
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        );
        $flusher->flush();
    }

    public function testSuccessfulFlushInsertsAndAnnounces(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Scan hit a snag.', 't', 's', 1, 'LibraryScanSystemTask'));

        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())
            ->method('land')
            ->willReturn(Result::successWithArray([1], 'Events inserted.', LogLevel::Debug));

        $announcer = $this->createMock(FlushedEventsAnnouncer::class);
        $announcer->expects(self::once())
            ->method('announceFlushed')
            ->with(self::countOf(1))
            ->willReturn(Result::success('published.', LogLevel::Debug));

        $flusher = new EventFlusher(
            $buffer,
            $repository,
            $announcer,
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        );
        $flusher->flush();
        $flusher->flush();
    }

    public function testFlushFailureWarnsOnceThenGoesSilent(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'first', 't', 's', 1));

        $repository = self::createStub(EventRepository::class);
        $repository->method('land')->willReturn(Result::databaseFailure('disk full'));

        $announcer = $this->createMock(FlushedEventsAnnouncer::class);
        $announcer->expects(self::never())->method('announceFlushed');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $flusher = new EventFlusher(
            $buffer,
            $repository,
            $announcer,
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $logger,
            new SystemMonotonicClock(),
        );
        $flusher->flush();

        $buffer->write(new LogRecord(LogLevel::Warning, 'second', 't', 's', 1));
        $flusher->flush();
    }

    /**
     *  The buffer is suppressed FOR the insert, and let go again afterwards.
     *
     * Everything the flush itself does can log a warning. The insert, the ResultHandler,
     * the announcement. And every warning is, by design, an event. Without the
     * suppression a failing insert writes a warning that becomes a row that the next
     * flush tries to insert, which fails, which writes a warning: a feedback loop that
     * fills the events table with its own failure to fill the events table.
     *
     * The stub writes into the buffer from inside `land`, which is where a real
     * repository's warnings come from, and the assertion is that the entry never
     * arrives. The second half matters just as much: suppression is lifted in a
     * `finally`, so ordinary warnings after the flush still become events.
     */
    public function testWarningsRaisedDuringTheFlushAreNotRefiledAsEvents(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'the real event', 't', 's', 1));

        $repository = self::createStub(EventRepository::class);
        $repository->method('land')->willReturnCallback(
            static function () use ($buffer): Result {
                // What a repository warning looks like from the buffer's side.
                $buffer->write(new LogRecord(LogLevel::Warning, 'insert complained', 't', 's', 1));

                return Result::successWithArray([1], 'Events inserted.', LogLevel::Debug);
            },
        );

        $announcer = self::createStub(FlushedEventsAnnouncer::class);
        $announcer->method('announceFlushed')->willReturn(Result::success('published.', LogLevel::Debug));

        $flusher = new EventFlusher(
            $buffer,
            $repository,
            $announcer,
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        );
        $flusher->flush();

        self::assertSame([], $buffer->drain(), 'a warning raised inside the flush became an event');

        // ...and the buffer is open for business again.
        $buffer->write(new LogRecord(LogLevel::Warning, 'after the flush', 't', 's', 1));
        self::assertCount(1, $buffer->drain(), 'suppression was never lifted');
    }

    /**
     * The coalescing cutoff handed to the insert is the window BEHIND now, not ahead of
     * it.
     *
     * The repository absorbs a repeat into any matching row newer than this timestamp,
     * so a cutoff built with the sign the other way round is in the future and every
     * row matches: a week of distinct warnings collapses onto one row whose counter
     * keeps climbing, and the events page stops showing that anything new happened.
     */
    public function testTheCoalesceCutoffIsTheWindowBehindNow(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'x', 't', 's', 1));

        $cutoff = null;
        $repository = self::createStub(EventRepository::class);
        $repository->method('land')->willReturnCallback(
            static function (array $entries, string $given) use (&$cutoff): Result {
                $cutoff = $given;

                return Result::successWithArray([1], 'ok', LogLevel::Debug);
            },
        );

        $announcer = self::createStub(FlushedEventsAnnouncer::class);
        $announcer->method('announceFlushed')->willReturn(Result::success('published.', LogLevel::Debug));

        (new EventFlusher(
            $buffer,
            $repository,
            $announcer,
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        ))->flush();

        self::assertIsString($cutoff);
        $expected = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . SettingsRegistry::EVENTS_COALESCE_WINDOW_MINUTES . ' minutes');
        $actual = new \DateTimeImmutable($cutoff, new \DateTimeZone('UTC'));

        self::assertLessThan(
            5,
            abs($expected->getTimestamp() - $actual->getTimestamp()),
            'the cutoff is not the configured window behind now',
        );
    }

    public function testAWarningLoggedDuringFlushDoesNotAppearInTheNextFlush(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Scan hit a snag.', 't', 's', 1, 'LibraryScanSystemTask'));

        /** @var list<string>|null $secondMessages */
        $secondMessages = null;
        $call = 0;
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::exactly(2))
            ->method('land')
            ->willReturnCallback(function (array $entries) use ($buffer, &$secondMessages, &$call) {
                $call++;
                if ($call === 1) {
                    $buffer->write(new LogRecord(
                        LogLevel::Warning,
                        'Hub rejected the publish.',
                        't',
                        's',
                        1,
                        'MercureTransport',
                    ));
                    return Result::successWithArray(range(1, count($entries)), 'Events inserted.', LogLevel::Debug);
                }
                $messages = [];
                foreach ($entries as $entry) {
                    self::assertInstanceOf(EventEntry::class, $entry);
                    $messages[] = $entry->message;
                }
                $secondMessages = $messages;
                return Result::successWithArray(range(1, count($entries)), 'Events inserted.', LogLevel::Debug);
            });

        $announcer = self::createStub(FlushedEventsAnnouncer::class);
        $announcer->method('announceFlushed')->willReturn(Result::success('published.', LogLevel::Debug));

        $flusher = new EventFlusher(
            $buffer,
            $repository,
            $announcer,
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        );
        $flusher->flush();
        $buffer->write(new LogRecord(LogLevel::Warning, 'later', 't', 's', 1));
        $flusher->flush();

        self::assertIsArray($secondMessages);
        self::assertNotContains('Hub rejected the publish.', $secondMessages);
        self::assertContains('later', $secondMessages);
    }

    /** The outbox writes first, so a warning it logs lands in the flush that follows it. */
    public function testTheOutboxWritesBeforeTheBufferDrains(): void
    {
        $buffer = new EventBuffer();
        $outbox = $this->createMock(OutboxFlush::class);
        $outbox->expects(self::once())->method('flush')->willReturnCallback(
            static fn() => $buffer->write(new LogRecord(LogLevel::Warning, 'Dropped 2 notifications.', 't', 's', 1)),
        );
        $repository = $this->createMock(EventRepository::class);
        $repository->expects(self::once())
            ->method('land')
            ->with(self::callback(static fn(array $entries): bool => count($entries) === 1 && $entries[0] instanceof EventEntry && $entries[0]->message === 'Dropped 2 notifications.'))
            ->willReturn(Result::successWithArray([1], 'Events inserted.', LogLevel::Debug));
        $announcer = self::createStub(FlushedEventsAnnouncer::class);
        $announcer->method('announceFlushed')->willReturn(Result::success('published.', LogLevel::Debug));

        (new EventFlusher(
            $buffer,
            $repository,
            $announcer,
            $outbox,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            new SystemMonotonicClock(),
        ))->flush();
    }

    /** A running task's events land in `runtime.events` before the task ends. */
    public function testFlushDuringRunLandsTheBufferedEvents(): void
    {
        $buffer = new EventBuffer();
        $buffer->record(EventType::TaskStarted, "Started 'Library Scan' on 3 folders.", 'task-worker', 1, 18);
        $outbox = $this->createMock(OutboxFlush::class);
        $outbox->expects(self::once())->method('flushDuringRun');
        $outbox->expects(self::never())->method('flush');

        $this->flusher($buffer, $this->realRepository(), $outbox)->flushDuringRun();

        self::assertSame(1, $this->db()->querySingle("SELECT COUNT(*) FROM runtime.events WHERE kind = 'task.started' AND job_id = 18"));
        self::assertSame([], $buffer->drain());
    }

    /**
     * Inside another transaction the flush waits, because its own BEGIN would fail and a
     * batch written into that transaction would roll back with it.
     */
    public function testFlushDuringRunWaitsOutAnOpenTransaction(): void
    {
        $buffer = new EventBuffer();
        $buffer->record(EventType::TaskStarted, "Started 'Library Scan'.", 'task-worker', 1, 18);
        $repository = $this->realRepository();
        $outbox = $this->createMock(OutboxFlush::class);
        $outbox->expects(self::once())->method('flushDuringRun');
        $flusher = $this->flusher($buffer, $repository, $outbox);

        self::assertTrue($this->db()->exec('BEGIN IMMEDIATE'));
        $flusher->flushDuringRun();
        self::assertTrue($this->db()->exec('ROLLBACK'));
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));

        $flusher->flushDuringRun();
        self::assertSame(1, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));
    }

    /** A refused mid-run write keeps its events for the next flush and warns nobody. */
    public function testARefusedMidRunWriteKeepsTheEventsForTheNextFlush(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'MediaInfo could not read /media/a.mkv', 't', 's', 1));

        $written = [];
        $calls = 0;
        $repository = self::createStub(EventRepository::class);
        $repository->method('connectionIsFree')->willReturn(true);
        $repository->method('land')->willReturnCallback(
            static function (array $entries) use (&$written, &$calls): Result {
                $calls++;
                if ($calls === 1) {
                    return Result::databaseFailure('database is locked');
                }
                foreach ($entries as $entry) {
                    $written[] = $entry instanceof EventEntry ? $entry->message : '';
                }

                return Result::successWithArray(range(1, count($entries)), 'ok', LogLevel::Debug);
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $clock = new SettableMonotonicClock();
        $flusher = new EventFlusher(
            $buffer,
            $repository,
            $this->announcer(),
            self::createStub(OutboxFlush::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $logger,
            $clock,
        );

        $flusher->flushDuringRun();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Second warning', 't', 's', 1));
        $clock->advance(SettingsRegistry::EVENTS_BUSY_RETRY_SECONDS);
        $flusher->flushDuringRun();

        self::assertSame(2, $calls);
        self::assertSame(
            ['MediaInfo could not read /media/a.mkv', 'Second warning'],
            $written,
        );
    }

    /**
     * Between two requests a worker waits only briefly for runtime.db, because the flush runs on
     * the thread that answers the next page, and while another process holds runtime.db the events
     * stay in the buffer and land at the next flush, rather than costing the page the whole busy
     * timeout and then being dropped.
     */
    public function testAFlushBetweenRequestsKeepsTheEventsAfterAShortWaitWhileAnotherProcessHoldsRuntimeDatabase(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Starting the video player took longer than expected.', 't', 's', 1));
        $clock = new SettableMonotonicClock();
        $flusher = $this->flusher($buffer, $this->realRepository(), self::createStub(OutboxFlush::class), $clock);
        $holder = $this->runtimeHolder();

        $started = hrtime(true);
        $flusher->flushBetweenRequests();
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertLessThan(5.0, $seconds, sprintf('The flush waited %.1f s for the held runtime.db.', $seconds));
        self::assertTrue($holder->exec('ROLLBACK'));
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));

        $clock->advance(SettingsRegistry::EVENTS_BUSY_RETRY_SECONDS);
        $flusher->flushBetweenRequests();
        self::assertSame(1, $this->db()->querySingle("SELECT COUNT(*) FROM runtime.events WHERE message = 'Starting the video player took longer than expected.'"));
        $holder->close();
    }

    /**
     * After one short wait for a held runtime.db the flushes of the next few seconds leave the
     * events in the buffer without asking for the lock, so a long hold costs a worker's pages that
     * wait once in that time rather than on every request.
     */
    public function testFlushesBetweenRequestsLeaveTheEventsAloneForAFewSecondsAfterRuntimeDatabaseWasHeld(): void
    {
        $buffer = new EventBuffer();
        $buffer->write(new LogRecord(LogLevel::Warning, 'Starting the video player took longer than expected.', 't', 's', 1));
        $clock = new SettableMonotonicClock();
        $flusher = $this->flusher($buffer, $this->realRepository(), self::createStub(OutboxFlush::class), $clock);
        $holder = $this->runtimeHolder();
        $flusher->flushBetweenRequests();

        $started = hrtime(true);
        for ($request = 0; $request < 8; $request++) {
            $flusher->flushBetweenRequests();
            self::assertFalse($flusher->flushDuringRun());
        }
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertLessThan(0.2, $seconds, sprintf('Eight requests waited %.2f s for the held runtime.db.', $seconds));
        self::assertTrue($holder->exec('ROLLBACK'));
        $flusher->flushBetweenRequests();
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));
        $clock->advance(SettingsRegistry::EVENTS_BUSY_RETRY_SECONDS);
        $flusher->flushBetweenRequests();
        self::assertSame(1, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));
        $holder->close();
    }

    /** A task's mid-run flush waits only briefly too, and keeps its events for the next flush. */
    public function testAFlushDuringRunKeepsTheEventsAfterAShortWaitWhileAnotherProcessHoldsRuntimeDatabase(): void
    {
        $buffer = new EventBuffer();
        $buffer->record(EventType::TaskStarted, "Started 'Library Scan'.", 'task-worker', 1, 18);
        $clock = new SettableMonotonicClock();
        $flusher = $this->flusher($buffer, $this->realRepository(), self::createStub(OutboxFlush::class), $clock);
        $holder = $this->runtimeHolder();

        $started = hrtime(true);
        self::assertFalse($flusher->flushDuringRun());
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertLessThan(5.0, $seconds, sprintf('The flush waited %.1f s for the held runtime.db.', $seconds));
        self::assertTrue($holder->exec('ROLLBACK'));
        $clock->advance(SettingsRegistry::EVENTS_BUSY_RETRY_SECONDS);
        self::assertTrue($flusher->flushDuringRun());
        self::assertSame(1, $this->db()->querySingle("SELECT COUNT(*) FROM runtime.events WHERE kind = 'task.started' AND job_id = 18"));
        $holder->close();
    }

    /** Requeued entries keep their place ahead of newer ones, and the cap still holds. */
    public function testRequeuedEntriesStayAheadAndTheCapHolds(): void
    {
        $buffer = new EventBuffer();
        for ($i = 0; $i < EventBuffer::BUFFER_CAP; $i++) {
            // Letters, because warnings that differ only in digits coalesce into one entry.
            $buffer->write(new LogRecord(LogLevel::Warning, 'old ' . strtr((string) $i, '0123456789', 'abcdefghij'), 't', 's', 1));
        }
        $old = $buffer->drain();
        $buffer->write(new LogRecord(LogLevel::Warning, 'new', 't', 's', 1));

        $buffer->requeue($old);
        $entries = $buffer->drain();

        self::assertCount(EventBuffer::BUFFER_CAP + 1, $entries);
        self::assertSame('Dropped 1 events (buffer full).', $entries[0]->message);
        self::assertSame('old a', $entries[1]->message);
        self::assertSame('new', $entries[EventBuffer::BUFFER_CAP]->message);
    }

    /** A warning just logged lands at once, so a worker killed a moment later keeps it. */
    public function testAFaultLandsAtOnce(): void
    {
        $buffer = new EventBuffer();
        $flusher = $this->flusher($buffer, $this->realRepository(), self::createStub(OutboxFlush::class), new SettableMonotonicClock());

        $buffer->write(new LogRecord(LogLevel::Warning, 'MediaInfo could not read Track 1.wav', 't', 's', 1));
        $flusher->flushFault();

        self::assertSame(1, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));
        self::assertFalse($flusher->faultPending());
    }

    /**
     * Faults land at most once a second. A repeat inside that second waits as one buffered
     * entry, and lands as a count on the row already stored.
     */
    public function testRepeatsInsideASecondWaitAndLandAsOneRowWithACount(): void
    {
        $buffer = new EventBuffer();
        $clock = new SettableMonotonicClock();
        $flusher = $this->flusher($buffer, $this->realRepository(), self::createStub(OutboxFlush::class), $clock);
        $buffer->write(new LogRecord(LogLevel::Warning, 'MediaInfo could not read Track 1.wav', 't', 's', 1));
        $flusher->flushFault();

        $clock->advance(0.5);
        $buffer->write(new LogRecord(LogLevel::Warning, 'MediaInfo could not read Track 2.wav', 't', 's', 1));
        $flusher->flushFault();
        $clock->advance(0.49);
        $buffer->write(new LogRecord(LogLevel::Warning, 'MediaInfo could not read Track 3.wav', 't', 's', 1));
        $flusher->flushFault();

        self::assertTrue($flusher->faultPending());
        self::assertSame(1, $this->db()->querySingle('SELECT repeat_count FROM runtime.events'));
        $waiting = $buffer->drain();
        self::assertCount(1, $waiting);
        self::assertSame(2, $waiting[0]->repeatCount);
        $buffer->requeue($waiting);

        $clock->advance(0.01);
        $flusher->flushPendingFault();

        self::assertFalse($flusher->faultPending());
        self::assertSame(1, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));
        self::assertSame(3, $this->db()->querySingle('SELECT repeat_count FROM runtime.events'));
    }

    /**
     * A fault logged inside a transaction waits, because its rows would roll back with that
     * transaction. The next progress write lands it.
     */
    public function testAFaultInsideATransactionWaitsForTheNextChance(): void
    {
        $buffer = new EventBuffer();
        $flusher = $this->flusher($buffer, $this->realRepository(), self::createStub(OutboxFlush::class), new SettableMonotonicClock());

        self::assertTrue($this->db()->exec('BEGIN IMMEDIATE'));
        $buffer->write(new LogRecord(LogLevel::Error, 'Could not save the scan results.', 't', 's', 1));
        $flusher->flushFault();
        self::assertTrue($flusher->faultPending());
        self::assertTrue($this->db()->exec('ROLLBACK'));
        self::assertSame(0, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));

        $flusher->flushPendingFault();

        self::assertFalse($flusher->faultPending());
        self::assertSame(1, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));
    }

    /** With nothing waiting, a progress write leaves the spacing where the last fault set it. */
    public function testNothingPendingLeavesTheSpacingAlone(): void
    {
        $buffer = new EventBuffer();
        $clock = new SettableMonotonicClock();
        $flusher = $this->flusher($buffer, $this->realRepository(), self::createStub(OutboxFlush::class), $clock);
        $buffer->write(new LogRecord(LogLevel::Warning, 'First warning', 't', 's', 1));
        $flusher->flushFault();

        $clock->advance(1.5);
        $flusher->flushPendingFault();
        $clock->advance(0.5);
        $buffer->write(new LogRecord(LogLevel::Warning, 'Second warning', 't', 's', 1));
        $flusher->flushFault();

        self::assertFalse($flusher->faultPending());
        self::assertSame(2, $this->db()->querySingle('SELECT COUNT(*) FROM runtime.events'));
    }

    /** A write the database refuses keeps the fault waiting rather than lost. */
    public function testARefusedFaultWriteStaysPending(): void
    {
        $buffer = new EventBuffer();
        $repository = self::createStub(EventRepository::class);
        $repository->method('connectionIsFree')->willReturn(true);
        $repository->method('land')->willReturn(Result::databaseFailure('database is locked'));
        $flusher = $this->flusher($buffer, $repository, self::createStub(OutboxFlush::class), new SettableMonotonicClock());

        $buffer->write(new LogRecord(LogLevel::Warning, 'First warning', 't', 's', 1));
        $flusher->flushFault();

        self::assertTrue($flusher->faultPending());
        self::assertCount(1, $buffer->drain());
    }

    private function flusher(EventBuffer $buffer, EventRepository $repository, OutboxFlush $outbox, ?MonotonicClock $clock = null): EventFlusher
    {
        return new EventFlusher(
            $buffer,
            $repository,
            $this->announcer(),
            $outbox,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $clock ?? new SystemMonotonicClock(),
        );
    }

    private function announcer(): FlushedEventsAnnouncer
    {
        $announcer = self::createStub(FlushedEventsAnnouncer::class);
        $announcer->method('announceFlushed')->willReturn(Result::success('published.', LogLevel::Debug));

        return $announcer;
    }

    /** An event repository on a temporary main database with `runtime.db` attached. */
    /**
     * A second connection holding runtime.db's write lock, as another process does, with
     * runtime.db in WAL mode as the app runs it, so the flush's connection can still read.
     */
    private function runtimeHolder(): SqliteConnection
    {
        self::assertSame('wal', $this->db()->querySingle('PRAGMA runtime.journal_mode = WAL'));
        $file = $this->db()->querySingle("SELECT file FROM pragma_database_list WHERE name = 'runtime'");
        self::assertIsString($file);
        $holder = new SqliteConnection($file);
        $holder->busyTimeout(1000);
        self::assertTrue($holder->exec('BEGIN IMMEDIATE'));

        return $holder;
    }

    private function realRepository(): EventRepository
    {
        $dir = $this->createTemporaryDirectory('event-flusher');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $main->getDb();
        self::assertSucceeded((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($this->db));

        return new EventRepository($main, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }
}
