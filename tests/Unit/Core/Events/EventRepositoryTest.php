<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Events\EventDomain;
use App\Core\Events\EventEntry;
use App\Core\Events\EventRepository;
use App\Core\Events\EventType;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class EventRepositoryTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private const string CUTOFF = '2026-08-26 11:45:00.000';

    private string $tempDir;
    private SqliteConnection $db;
    private string $mainPath;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('events-repo');

        $libraryDb = $this->createMainDatabase();
        $this->db = $libraryDb->getDb();
        $this->mainPath = $libraryDb->getDatabasePath();

        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        self::assertSucceeded($runtime->ensureAttached($this->db));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    /**
     * A batch of Events leaves the connection's last error as it found it. A command-line run
     * lands a warning or an error as soon as it is logged, on the connection whose write just
     * failed, so a caller that logged the failure before reading it read the batch's answer
     * instead: on the lab guest with a full disk, a task run that could not be created said
     * "cannot rollback - no transaction is active", from the batch's own rollback.
     */
    public function testABatchLeavesTheConnectionsLastErrorAsItFoundIt(): void
    {
        $repo = $this->createRepo();
        $this->db->enableExceptions(false);
        self::assertFalse($this->db->exec('INSERT INTO no_such_table VALUES (1)'));
        $error = [$this->db->lastErrorCode(), $this->db->lastErrorMsg()];

        self::assertTrue($repo->insertBatch([$this->entry(EventType::Warning, 'The write failed.')])->isSuccess());

        self::assertSame($error, [$this->db->lastErrorCode(), $this->db->lastErrorMsg()]);
    }

    public function testInsertBatchRoundTripsThroughPage(): void
    {
        $repo = $this->createRepo();
        $insert = $repo->insertBatch([
            $this->entry(EventType::TaskFinished, 'Library scan finished: 4 new files found.'),
            $this->entry(EventType::Warning, 'Slow path.'),
        ]);
        self::assertTrue($insert->isSuccess(), $insert->getMessage());
        self::assertSame(2, $insert->getValue());

        $page = $repo->page('info', null, '', 50, 0);
        self::assertTrue($page->isSuccess(), $page->getMessage());
        $payload = $page->getValue();
        self::assertSame(2, $payload['total']);
        self::assertCount(2, $payload['rows']);
        self::assertSame('Slow path.', $payload['rows'][0]->message);
        self::assertSame('task.finished', $payload['rows'][1]->type);
        self::assertSame(1, $payload['rows'][1]->repeatCount);
    }

    public function testPageFiltersByLevelDomainAndSearch(): void
    {
        $repo = $this->createRepo();
        $seed = $repo->insertBatch([
            $this->entry(EventType::TaskFinished, 'Library scan finished.'),
            $this->entry(EventType::Warning, 'Slow path.'),
            $this->entry(EventType::Error, 'Failed to load.'),
            $this->entry(EventType::LoginSucceeded, 'Signed in from 192.168.1.20.'),
        ]);
        self::assertTrue($seed->isSuccess(), $seed->getMessage());

        $warnings = $repo->page('warning', null, '', 50, 0)->getValue();
        self::assertSame(2, $warnings['total']);

        $security = $repo->page('info', EventDomain::Security, '', 50, 0)->getValue();
        self::assertSame(1, $security['total']);
        self::assertSame('Signed in from 192.168.1.20.', $security['rows'][0]->message);

        $health = $repo->page('info', EventDomain::Health, '', 50, 0)->getValue();
        self::assertSame(2, $health['total']);

        $search = $repo->page('info', null, 'Slow', 50, 0)->getValue();
        self::assertSame(1, $search['total']);
        self::assertSame('Slow path.', $search['rows'][0]->message);
    }

    /**
     * A row names a right-to-left name between isolate marks a person does not see, so a search
     * for a path pasted from a file manager, or for words that run across the name, finds the row,
     * and so does a search copied from the page with the marks in it.
     */
    public function testASearchFindsARowWhateverIsolateMarksItsNamesCarry(): void
    {
        $repo = $this->createRepo();
        $line = 'The library ' . LogText::name('סדרות 4K') . ' could not read ' . LogText::path('/media/סדרות 4K/Show/פרק 1.mkv') . '.';
        self::assertTrue($repo->insertBatch([$this->entry(EventType::Warning, $line), $this->entry(EventType::Warning, 'Slow path.')])->isSuccess());

        $found = static fn(string $search): int => $repo->page('info', null, $search, 50, 0)->getValue()['total'];

        self::assertSame(
            [1, 1, 1, 1],
            [$found('סדרות 4K'), $found('/media/סדרות 4K/Show/פרק 1.mkv'), $found('library סדרות 4K could'), $found(LogText::path('/media/סדרות 4K'))],
        );
    }

    /**
     * The search matches `%`, `_` and `\` as they are typed, so a search for a percent sign finds
     * only the rows that hold one rather than every event.
     */
    public function testASearchMatchesLikeWildcardsLiterally(): void
    {
        $repo = $this->createRepo();
        self::assertTrue($repo->insertBatch([
            $this->entry(EventType::Warning, 'Scan stopped at 50% of the library.'),
            $this->entry(EventType::Warning, 'The file show_s01e01.mkv could not be read.'),
            $this->entry(EventType::Warning, 'The folder C:\\Media\\TV is missing.'),
            $this->entry(EventType::Warning, 'Slow path.'),
        ])->isSuccess());

        $found = static fn(string $search): array => array_map(
            static fn($row): string => $row->message,
            $repo->page('info', null, $search, 50, 0)->getValue()['rows'],
        );

        self::assertSame(['Scan stopped at 50% of the library.'], $found('%'));
        self::assertSame(['The file show_s01e01.mkv could not be read.'], $found('_'));
        self::assertSame(['The folder C:\\Media\\TV is missing.'], $found('\\'));
        self::assertSame([], $found('Slow_path'));
    }

    /** A seek page answers the newest events below an id, with the page's filters. */
    public function testPageBeforeSeeksBelowAnIdNewestFirst(): void
    {
        $repo = $this->createRepo();
        $seed = $repo->insertBatch([
            $this->entry(EventType::TaskFinished, 'First.'),
            $this->entry(EventType::Warning, 'Second.'),
            $this->entry(EventType::Error, 'Third.'),
            $this->entry(EventType::Warning, 'Fourth.'),
        ]);
        self::assertTrue($seed->isSuccess(), $seed->getMessage());

        $newest = $repo->pageBefore(null, 'warning', null, null, 2)->getValue();
        self::assertSame(['Fourth.', 'Third.'], array_map(static fn(EventEntry $e): string => $e->message, $newest));

        $older = $repo->pageBefore($newest[1]->id, 'warning', null, null, 2)->getValue();
        self::assertSame(['Second.'], array_map(static fn(EventEntry $e): string => $e->message, $older));
        self::assertSame([], $repo->pageBefore(null, null, null, 99, 10)->getValue());
    }

    /** A repeat inside the window bumps the counter instead of adding a row. */
    public function testACoalescibleRepeatInsideTheWindowBumpsTheCounter(): void
    {
        $repo = $this->createRepo();
        $first = $this->entry(EventType::Warning, 'Hub refused the publish.', 'App\\X::publish');
        $again = $this->entry(EventType::Warning, 'Hub refused the publish.', 'App\\X::publish', '2026-08-26 12:05:00.000');

        self::assertSame(1, $repo->insertBatch([$first], self::CUTOFF)->getValue());
        self::assertSame(1, $repo->insertBatch([$again], self::CUTOFF)->getValue());

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(1, $page['total'], 'the repeat must not add a row');
        self::assertSame(2, $page['rows'][0]->repeatCount);
        self::assertSame('2026-08-26 12:05:00.000', $page['rows'][0]->lastAt);
        self::assertSame('2026-08-26 12:00:00.000', $page['rows'][0]->createdAt);
    }

    /** An entry the buffer folded counts every occurrence, stored fresh or bumped. */
    public function testABufferedRepeatCountCarriesIntoTheRow(): void
    {
        $repo = $this->createRepo();
        $first = $this->entry(EventType::Warning, 'Hub refused the publish.', 'App\X::publish')->repeated('2026-08-26 12:01:00.000');
        $again = $this->entry(EventType::Warning, 'Hub refused the publish.', 'App\X::publish', '2026-08-26 12:02:00.000')
            ->repeated('2026-08-26 12:03:00.000')
            ->repeated('2026-08-26 12:04:00.000');

        $repo->insertBatch([$first], self::CUTOFF)->getValue();
        self::assertSame(2, $repo->page('info', null, '', 50, 0)->getValue()['rows'][0]->repeatCount);

        $repo->insertBatch([$again], self::CUTOFF)->getValue();
        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(1, $page['total']);
        self::assertSame(5, $page['rows'][0]->repeatCount);
        self::assertSame('2026-08-26 12:04:00.000', $page['rows'][0]->lastAt);
    }

    /** An older buffered occurrence may increment the count, but it cannot rewind time. */
    public function testAnOlderIncomingOccurrenceCannotDecreaseLastAt(): void
    {
        $repo = $this->createRepo();
        $newer = $this->entry(
            EventType::Warning,
            'Hub refused the publish.',
            'App\\X::publish',
            '2026-08-26 12:05:00.000',
        );
        $older = $this->entry(
            EventType::Warning,
            'Hub refused the publish.',
            'App\\X::publish',
            '2026-08-26 12:01:00.000',
        );

        self::assertSame(1, $repo->insertBatch([$newer], self::CUTOFF)->getValue());
        self::assertSame(1, $repo->insertBatch([$older], self::CUTOFF)->getValue());

        $row = $repo->page('info', null, '', 50, 0)->getValue()['rows'][0];
        self::assertSame(2, $row->repeatCount, 'The older occurrence still counts as a repeat.');
        self::assertSame('2026-08-26 12:05:00.000', $row->lastAt, 'last_at must be monotonic.');
        self::assertGreaterThanOrEqual($row->createdAt, $row->lastAt);
    }

    /** A malformed buffered entry cannot create a row whose latest time predates its first. */
    public function testAnInsertClampsLastAtToCreatedAt(): void
    {
        $repo = $this->createRepo();
        $entry = new EventEntry(
            createdAt: '2026-08-26 12:05:00.000',
            lastAt: '2026-08-26 12:01:00.000',
            level: 'warning',
            type: EventType::Warning->value,
            message: 'Buffered out of order.',
            origin: null,
            sourceTag: 'test',
            pid: 1,
            jobId: null,
        );

        self::assertTrue($repo->insertBatch([$entry], self::CUTOFF)->isSuccess());

        $row = $repo->page('info', null, '', 50, 0)->getValue()['rows'][0];
        self::assertSame($row->createdAt, $row->lastAt);
    }

    /** Past the window, the same condition is a second occurrence and gets its own row. */
    public function testARepeatOutsideTheWindowGetsItsOwnRow(): void
    {
        $repo = $this->createRepo();
        $old = $this->entry(EventType::Warning, 'Hub refused the publish.', null, '2026-08-26 09:00:00.000');
        self::assertSame(1, $repo->insertBatch([$old], self::CUTOFF)->getValue());

        self::assertTrue($repo->insertBatch([$this->entry(EventType::Warning, 'Hub refused the publish.')], self::CUTOFF)->isSuccess());

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(2, $page['total']);
    }

    /**
     * Two conditions failing in turn still collapse to one row each.
     *
     * Measured on the development host: the Mercure hub being absent produced an alternating
     * run of presence and publish warnings, and matching only the newest row gave every
     * one of them a fresh row. A spam column, which is the thing coalescing exists to
     * prevent.
     */
    public function testInterleavedConditionsEachCoalesceIntoTheirOwnRow(): void
    {
        $repo = $this->createRepo();
        foreach (range(1, 4) as $ignored) {
            self::assertTrue($repo->insertBatch([
                $this->entry(EventType::Warning, 'Presence query failed.'),
                $this->entry(EventType::Warning, 'Publish failed.'),
            ], self::CUTOFF)->isSuccess());
        }

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(2, $page['total'], 'two conditions, two rows — not eight');
        self::assertSame([4, 4], array_map(
            static fn(EventEntry $row): int => $row->repeatCount,
            $page['rows'],
        ));
    }

    /**
     * A health row is a condition, and the numbers in its rendered log line are jitter.
     * Measured on the development host: 101 rows, 39 distinct messages, 13 distinct conditions.
     * the same Mercure timeout logged with a different millisecond figure each time.
     * Kills: the spam column coalescing exists to prevent, surviving coalescing.
     */
    public function testHealthRowsDifferingOnlyInNumbersFoldTogether(): void
    {
        $repo = $this->createRepo();
        foreach ([502, 513, 515, 500] as $ms) {
            self::assertTrue($repo->insertBatch([$this->entry(
                EventType::Warning,
                'Publish failed: Connection timed out after ' . $ms . ' milliseconds',
                'App\Realtime\X::publish',
            )], self::CUTOFF)->isSuccess());
        }

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(1, $page['total'], 'one condition, one row');
        self::assertSame(4, $page['rows'][0]->repeatCount);
        // The row still shows the message it was first written with, not a normalized one.
        self::assertSame(
            'Publish failed: Connection timed out after 502 milliseconds',
            $page['rows'][0]->message,
        );
    }

    /** Two different conditions still get a row each, numbers or not. */
    public function testDifferentHealthConditionsStillGetTheirOwnRows(): void
    {
        $repo = $this->createRepo();
        self::assertTrue($repo->insertBatch([
            $this->entry(EventType::Warning, 'Presence query failed after 502 ms.'),
            $this->entry(EventType::Warning, 'Publish failed after 502 ms.'),
        ], self::CUTOFF)->isSuccess());

        self::assertSame(2, $repo->page('info', null, '', 50, 0)->getValue()['total']);
    }

    /**
     * Curated sentences keep their numbers: a failed sign-in from .9 is not one from
     * .99, and folding them would erase which address was trying.
     */
    public function testCuratedSentencesDifferingInNumbersDoNotFold(): void
    {
        $repo = $this->createRepo();
        self::assertTrue($repo->insertBatch([
            $this->entry(EventType::LoginFailed, 'Failed sign-in attempt from 192.168.1.9.'),
            $this->entry(EventType::LoginFailed, 'Failed sign-in attempt from 192.168.1.99.'),
        ], self::CUTOFF)->isSuccess());

        self::assertSame(2, $repo->page('info', null, '', 50, 0)->getValue()['total']);
    }

    /** Same message, different origin. Two different conditions, two rows. */
    /** A warning that repeats in the next run gets that run's row, and the earlier run's row keeps its count. */
    public function testARepeatFromAnotherRunGetsItsOwnRow(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->insertBatch([$this->entry(EventType::Warning, 'Hub refused.', 'App\X::a', null, 7)], self::CUTOFF));
        self::assertSucceeded($repo->insertBatch([$this->entry(EventType::Warning, 'Hub refused.', 'App\X::a', '2026-08-26 12:01:00.000', 7)], self::CUTOFF));
        self::assertSucceeded($repo->insertBatch([$this->entry(EventType::Warning, 'Hub refused.', 'App\X::a', '2026-08-26 12:02:00.000', 8)], self::CUTOFF));
        self::assertSucceeded($repo->insertBatch([$this->entry(EventType::Warning, 'Hub refused.', 'App\X::a', '2026-08-26 12:03:00.000')], self::CUTOFF));
        self::assertSucceeded($repo->insertBatch([$this->entry(EventType::Warning, 'Hub refused.', 'App\X::a', '2026-08-26 12:04:00.000')], self::CUTOFF));

        $rows = $repo->page('info', null, '', 50, 0)->getValue()['rows'];
        self::assertSame(
            [[null, 2], [8, 1], [7, 2]],
            array_map(static fn(EventEntry $row): array => [$row->jobId, $row->repeatCount], $rows),
        );
    }

    /**
     * An events write locks runtime.db alone, so a writer holding tabularr.db does not hold it
     * up. The main database is attached to the same connection.
     */
    public function testAnEventsWriteLeavesTheMainDatabaseToItsWriters(): void
    {
        self::assertTrue($this->db->busyTimeout(0));
        $mainWriter = new \SQLite3($this->mainPath);
        $mainWriter->busyTimeout(0);
        self::assertTrue($mainWriter->exec('BEGIN IMMEDIATE'));
        try {
            $write = $this->createRepo()->insertBatch([$this->entry(EventType::Warning, 'Slow path.')], self::CUTOFF);
        } finally {
            $mainWriter->exec('ROLLBACK');
            $mainWriter->close();
        }

        self::assertSame(1, self::assertSucceeded($write));
    }

    public function testADifferentOriginDoesNotCoalesce(): void
    {
        $repo = $this->createRepo();
        self::assertTrue($repo->insertBatch([$this->entry(EventType::Warning, 'Timed out.', 'App\\A::run')], self::CUTOFF)->isSuccess());
        self::assertTrue($repo->insertBatch([$this->entry(EventType::Warning, 'Timed out.', 'App\\B::run')], self::CUTOFF)->isSuccess());

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(2, $page['total']);
    }

    /** A curated type repeating is two things that happened, not one thing flapping. */
    public function testANonCoalescingTypeAlwaysInserts(): void
    {
        $repo = $this->createRepo();
        self::assertTrue($repo->insertBatch([$this->entry(EventType::BackupCreated, 'Backup created.')], self::CUTOFF)->isSuccess());
        self::assertTrue($repo->insertBatch([$this->entry(EventType::BackupCreated, 'Backup created.')], self::CUTOFF)->isSuccess());

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(2, $page['total']);
    }

    /** A burst inside one batch collapses too. The lookup sees the uncommitted row. */
    public function testABurstInsideOneBatchCollapses(): void
    {
        $repo = $this->createRepo();
        $written = $repo->insertBatch([
            $this->entry(EventType::LoginFailed, 'Failed sign-in attempt from 192.168.1.99.'),
            $this->entry(EventType::LoginFailed, 'Failed sign-in attempt from 192.168.1.99.'),
            $this->entry(EventType::LoginFailed, 'Failed sign-in attempt from 192.168.1.99.'),
        ], self::CUTOFF);
        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(3, $written->getValue(), 'all three count as written');

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(1, $page['total']);
        self::assertSame(3, $page['rows'][0]->repeatCount);
    }

    /** No cutoff, no coalescing. The caller decides whether the window applies. */
    public function testWithoutACutoffNothingCoalesces(): void
    {
        $repo = $this->createRepo();
        self::assertTrue($repo->insertBatch([$this->entry(EventType::Warning, 'Same.')])->isSuccess());
        self::assertTrue($repo->insertBatch([$this->entry(EventType::Warning, 'Same.')])->isSuccess());

        self::assertSame(2, $repo->page('info', null, '', 50, 0)->getValue()['total']);
    }

    public function testPruneOlderThanDeletesOnlyPastTheCutoff(): void
    {
        $repo = $this->createRepo();
        $old = $this->entry(EventType::TaskFinished, 'old row.', null, '2020-01-01 00:00:00.000');
        // Real now, not the fixture date: the cutoff is computed from the clock, so a
        // hard-coded "recent" row would start failing this test thirty days after it
        // was written.
        $fresh = $this->entry(EventType::TaskFinished, 'fresh row.', null, self::nowUtc());
        $seed = $repo->insertBatch([$old, $fresh]);
        self::assertTrue($seed->isSuccess(), $seed->getMessage());

        $pruned = $repo->pruneOlderThan(30);
        self::assertTrue($pruned->isSuccess(), $pruned->getMessage());
        self::assertSame(1, $pruned->getValue());

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(1, $page['total']);
        self::assertSame('fresh row.', $page['rows'][0]->message);
    }

    /**
     * Retention deletes by the LAST occurrence: a row that started long ago but kept
     * absorbing repeats is a current condition, not an old row. Kills: coalescing and
     * pruning disagreeing, so a flapping warning vanishes while it is still flapping.
     */
    public function testARowWhoseRepeatsAreRecentSurvivesThePrune(): void
    {
        $repo = $this->createRepo();
        $stale = new EventEntry(
            createdAt: '2020-01-01 00:00:00.000',
            lastAt: self::nowUtc(),
            level: EventType::Warning->level()->value,
            type: EventType::Warning->value,
            message: 'Still failing.',
            origin: null,
            sourceTag: 'test',
            pid: 1,
            jobId: null,
            repeatCount: 12,
        );
        self::assertTrue($repo->insertBatch([$stale])->isSuccess());

        $pruned = $repo->pruneOlderThan(30);
        self::assertTrue($pruned->isSuccess(), $pruned->getMessage());
        self::assertSame(0, $pruned->getValue());
        self::assertSame(1, $repo->page('info', null, '', 50, 0)->getValue()['total']);
    }

    /**
     * A locked-out sign-in is refused on every attempt, not once at the transition, so
     * the type has to fold. Kills: a bot hammering a lockout writing one row per try.
     */
    public function testRepeatedLockoutsFoldIntoOneRow(): void
    {
        $repo = $this->createRepo();
        $written = $repo->insertBatch([
            $this->entry(EventType::LoginLockout, 'Too many failed sign-ins from 10.0.0.9; sign-in is temporarily locked.'),
            $this->entry(EventType::LoginLockout, 'Too many failed sign-ins from 10.0.0.9; sign-in is temporarily locked.'),
            $this->entry(EventType::LoginLockout, 'Too many failed sign-ins from 10.0.0.9; sign-in is temporarily locked.'),
        ], self::CUTOFF);
        self::assertTrue($written->isSuccess(), $written->getMessage());

        $page = $repo->page('info', null, '', 50, 0)->getValue();
        self::assertSame(1, $page['total']);
        self::assertSame(3, $page['rows'][0]->repeatCount);
    }

    private static function nowUtc(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
    }

    public function testInsertBatchEmptyIsANoOp(): void
    {
        $result = $this->createRepo()->insertBatch([]);
        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    /**
     *  A failed flush must say what went wrong.
     *
     * `lastErrorMsg()` reports the connection's most recent result, and the ROLLBACK that
     * follows a failure succeeds, which resets it to "not an error". That is what a fresh
     * NAS install logged when its first flush failed at boot: the one word that said what
     * had happened was destroyed by the cleanup, one line before it was read.
     */
    public function testAFailedFlushReportsTheSqliteErrorAndNotTheRollbacksSuccess(): void
    {
        $repo = $this->createRepo();
        self::assertNotFalse($this->db->exec('DROP TABLE "runtime"."events"'));

        $result = $repo->insertBatch([$this->entry(EventType::Warning, 'Slow path.')], self::CUTOFF);

        self::assertTrue($result->isFailure());
        self::assertStringNotContainsString(
            'not an error',
            $result->getMessage(),
            'the ROLLBACK reset the connection error before it was read',
        );
        self::assertStringContainsString('runtime.events', $result->getMessage());
    }

    private function createRepo(): EventRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new EventRepository(
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
    }

    private function entry(
        EventType $type,
        string $message,
        ?string $origin = null,
        ?string $createdAt = null,
        ?int $jobId = null,
    ): EventEntry {
        $at = $createdAt ?? '2026-08-26 12:00:00.000';

        return new EventEntry(
            createdAt: $at,
            lastAt: $at,
            level: $type->level()->value,
            type: $type->value,
            message: $message,
            origin: $origin,
            sourceTag: 'test',
            pid: 1,
            jobId: $jobId,
        );
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    /** A run's stored row of one kind is found, and another kind or run is not. */
    public function testHasJobEventFindsTheRunsRowOfThatKind(): void
    {
        $repo = $this->createRepo();
        $canceled = new EventEntry(
            createdAt: '2026-11-17 19:17:33.000',
            lastAt: '2026-11-17 19:17:33.000',
            level: EventType::TaskCanceled->level()->value,
            type: EventType::TaskCanceled->value,
            message: "Canceled 'Library Scan'.",
            origin: null,
            sourceTag: 'index',
            pid: 1,
            jobId: 18,
        );
        self::assertSucceeded($repo->insertBatch([$canceled]));

        self::assertTrue($repo->hasJobEvent(18, EventType::TaskCanceled)->getValue());
        self::assertFalse($repo->hasJobEvent(18, EventType::TaskStarted)->getValue());
        self::assertFalse($repo->hasJobEvent(19, EventType::TaskCanceled)->getValue());
    }

    /** The probe reads a transaction open on the shared connection. */
    public function testConnectionIsFreeOnlyOutsideATransaction(): void
    {
        $repo = $this->createRepo();
        self::assertTrue($repo->connectionIsFree());
        self::assertTrue($this->db->exec('BEGIN'));
        self::assertFalse($repo->connectionIsFree());
        self::assertTrue($this->db->exec('ROLLBACK'));
    }

    /** A refused insert rolls back earlier events from the same batch. */
    public function testRefusedInsertRollsBackTheWholeBatch(): void
    {
        $this->db->exec("CREATE TRIGGER runtime.refuse_event BEFORE INSERT ON events WHEN NEW.message = 'refused' BEGIN SELECT RAISE(ABORT, 'event refused'); END");
        $result = $this->createRepo()->insertBatch([$this->entry(EventType::TaskFinished, 'first'), $this->entry(EventType::TaskFinished, 'refused')]);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.events'));
    }

    /** A refused coalesce preserves the stored row and rolls back preceding inserts. */
    public function testRefusedCoalesceRollsBackTheWholeBatch(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->insertBatch([$this->entry(EventType::Warning, 'repeat')]));
        $this->db->exec("CREATE TRIGGER runtime.refuse_repeat BEFORE UPDATE ON events BEGIN SELECT RAISE(ABORT, 'repeat refused'); END");
        $result = $repo->insertBatch([$this->entry(EventType::TaskFinished, 'first'), $this->entry(EventType::Warning, 'repeat')], self::CUTOFF);
        self::assertTrue($result->isDatabaseFailure());
        self::assertSame([1, 1], [$this->db->querySingle('SELECT COUNT(*) FROM runtime.events'), $this->db->querySingle('SELECT repeat_count FROM runtime.events')]);
    }

    /** A deferred constraint rejects commit and removes the uncommitted events. */
    public function testFailedCommitIsNotReportedAsWrittenEvents(): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE runtime.parents (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE TABLE runtime.children (parent_id INTEGER REFERENCES parents(id) DEFERRABLE INITIALLY DEFERRED)');
        $this->db->exec('CREATE TRIGGER runtime.defer_failure AFTER INSERT ON events BEGIN INSERT INTO children VALUES (999); END');
        $result = $this->createRepo()->insertBatch([$this->entry(EventType::TaskFinished, 'first')]);
        self::assertTrue($result->isDatabaseFailure());
        self::assertStringContainsString('FOREIGN KEY constraint failed', $result->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.events'));
    }

    /** Failure to acquire a transaction returns a database failure. */
    public function testFailedBeginIsNotReportedAsWrittenEvents(): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $this->createRepo()->insertBatch([$this->entry(EventType::Warning, 'repeat')]);
            self::assertTrue($result->isDatabaseFailure());
        } finally {
            $this->db->exec('ROLLBACK');
        }
    }

    /** A refused prune returns a database failure. */
    public function testRefusedPruneIsNotReportedAsSuccess(): void
    {
        $repo = $this->createRepo();
        self::assertSucceeded($repo->insertBatch([$this->entry(EventType::Warning, 'old', null, '2020-01-01 00:00:00')]));
        $this->db->exec("CREATE TRIGGER runtime.refuse_prune BEFORE DELETE ON events BEGIN SELECT RAISE(ABORT, 'prune refused'); END");
        self::assertTrue($repo->pruneOlderThan(30)->isDatabaseFailure());
    }

    /** Retention keeps the cutoff instant and deletes only earlier last occurrences. */
    public function testPruneKeepsTheExactCutoffInstant(): void
    {
        $repo = $this->createRepo();
        do {
            $this->db->exec('DELETE FROM runtime.events');
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $cutoff = $now->modify('-30 days');
            self::assertSucceeded($repo->insertBatch([
                $this->entry(EventType::TaskFinished, 'before', null, $cutoff->modify('-1 second')->format('Y-m-d H:i:s')),
                $this->entry(EventType::TaskFinished, 'equal', null, $cutoff->format('Y-m-d H:i:s')),
                $this->entry(EventType::TaskFinished, 'after', null, $cutoff->modify('+1 second')->format('Y-m-d H:i:s')),
            ]));
            $pruned = $repo->pruneOlderThan(30);
        } while ($now->format('Y-m-d H:i:s') !== (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'));
        self::assertSame(1, self::assertSucceeded($pruned));
        $page = self::assertSucceeded($repo->page(null, null, '', 10, 0));
        self::assertSame(['after', 'equal'], array_map(static fn(EventEntry $entry): string => $entry->message, $page['rows']));
    }

}
