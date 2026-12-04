<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\StageState;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Identity\EmptiedTitleHandover;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Scanner\NullRowUpdatePublisher;
use App\Library\Scanner\NullScanProgressListener;
use App\Library\Scanner\QueuedWatchFolders;
use App\Library\Scanner\QueuedWatchScans;
use App\Library\Scanner\ScanChangeAbsorber;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\Scanner\ScanState;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanScope;
use App\Nfo\Scan\NfoReadPass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Scanner\BuildsScanChangeAbsorbers;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A full scan walks again, in its own process, the folders that changed while it ran. On the
 * first production scan a change made in its first hour waited 20 hours behind it.
 */
final class ScanChangeAbsorberTest extends TestCase
{
    use BuildsScanChangeAbsorbers;
    use CreatesTemporaryDirectories;

    private string $root = '';

    /** With nothing queued and nothing gone, the scan walks nothing more. */
    public function testNothingChangedWalksNothing(): void
    {
        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::never())->method('reconcile');

        $state = new ScanState([]);
        $newPending = $this->absorber($this->queued([]), $pipeline)
            ->absorb($state, [], new NullRowUpdatePublisher(), 7);

        self::assertSame([], $newPending);
        self::assertSame(0, $state->stats()->getAbsorbedWatchFolders());
    }

    /**
     * The watcher's folders and the folders of files gone before their media info was read
     * are walked once each, as named, what the walk changed joins the running scan, and the
     * watcher's folders are taken out of their watch scans after the walk.
     */
    public function testTheChangedFoldersAreWalkedAsNamedAndJoinTheScan(): void
    {
        $root = $this->root();
        foreach (['/Show A', '/Show A/Season 1', '/Show B'] as $folder) {
            mkdir($root . $folder);
        }

        /** @var ScanScope|null $walked */
        $walked = null;
        $events = [];
        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(
            static function ($publisher, $progress, ScanScope $scope) use (&$walked, &$events): array {
                $walked = $scope;
                $events[] = 'walk';
                $delta = new ScanState([]);
                $delta->queueMediaInfo(5);
                $delta->queueMediaInfo(6);
                $delta->noteChangedTitlePath('/lib/Show B');
                $delta->incrementNewFiles();

                return [$delta, [], []];
            },
        );
        $read = new QueuedWatchFolders([$root . '/Show A/Season 1', $root . '/Show B'], '2026-11-15 08:00:00');
        $queued = $this->createMock(QueuedWatchScans::class);
        $queued->expects(self::once())->method('foldersWithin')->with([$root])->willReturn(Result::successWithObject($read));
        $queued->expects(self::once())->method('takeWalked')->willReturnCallback(
            static function (QueuedWatchFolders $given, array $walkedFolders, int $byJobId) use ($read, $root, &$events): Result {
                $events[] = 'take';
                self::assertSame($read, $given);
                self::assertEqualsCanonicalizing(
                    [PathNormalizer::normalize($root . '/Show A'), PathNormalizer::normalize($root . '/Show B')],
                    $walkedFolders,
                );
                self::assertSame(7, $byJobId);

                return Result::successWithInt(1);
            },
        );

        $state = new ScanState([]);
        $state->queueMediaInfo(5);
        $state->stats()->addMediaInfoGone(1);
        $state->noteGoneFolder($root . '/Show A');

        // A file the walk took in may be a companion of a title's entry, as in the scan's own walk.
        $identities = $this->createMock(MediaIdentityRepository::class);
        $identities->expects(self::once())->method('findTitleIdentitiesByPaths')->with(['/lib/Show B'])
            ->willReturn(Result::successWithArray([]));

        $newPending = $this->absorber($queued, $pipeline, $identities)
            ->absorb($state, [$root], new NullRowUpdatePublisher(), 7);

        self::assertNotNull($walked);
        self::assertTrue($walked->walkAsNamed);
        self::assertEqualsCanonicalizing(
            [PathNormalizer::normalize($root . '/Show A'), PathNormalizer::normalize($root . '/Show B')],
            array_values($walked->directories),
            'a queued folder inside a gone file\'s folder is walked with it',
        );
        self::assertSame(['walk', 'take'], $events, 'the folders leave their watch scans only after the walk');
        self::assertSame([6], $newPending);
        self::assertSame(['/lib/Show B'], $state->getChangedTitlePaths());
        self::assertSame(1, $state->stats()->getNewFiles());
        self::assertSame(2, $state->stats()->getAbsorbedWatchFolders());
        self::assertTrue($state->stats()->wereMediaInfoGoneRewalked());
        self::assertSame([], $state->takeGoneFolders(), 'each gone folder is walked once');
    }

    /**
     * Every title the walk changed is taken in as such, the ones already in the ledger too,
     * because a title whose file Radarr replaced was usually enriched before the walk. A file
     * gone during this walk is not covered by it, so the closing sentence leaves it to the next
     * scan.
     */
    public function testTheWalkTakesInTitlesAlreadyInTheLedgerAndCannotCoverItsOwnGoneFiles(): void
    {
        $root = $this->root();
        mkdir($root . '/Movie');

        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(
            static function () use ($root): array {
                $delta = new ScanState([]);
                $delta->noteChangedTitlePath($root . '/Movie');
                $delta->stats()->addMediaInfoGone(1);

                return [$delta, [], []];
            },
        );

        $state = new ScanState([]);
        $state->noteChangedTitlePath($root . '/Movie');
        $state->noteChangedTitlePath($root . '/Other');
        $state->stats()->addMediaInfoGone(1);
        $state->noteGoneFolder($root . '/Movie');

        $this->absorber($this->queued([]), $pipeline)->absorb($state, [], new NullRowUpdatePublisher(), 7);

        self::assertSame([$root . '/Movie'], $state->getTakenInTitlePaths());
        self::assertSame(2, $state->stats()->getMediaInfoGone());
        self::assertFalse($state->stats()->wereMediaInfoGoneRewalked());
    }

    /**
     * The scan handed over the matches of the titles its own relinks emptied before this walk, so
     * the walk's relinks carry the start of the scan it joins, which tells the hand-over which
     * titles that scan made, and the hand-over runs again once the walk has returned, before the
     * connections read the walk's new titles.
     */
    public function testTheTitlesTheWalksRelinksEmptiedAreHandedOverAfterTheWalk(): void
    {
        $root = $this->root();
        mkdir($root . '/Movie');
        $state = new ScanState([], '2026-12-04 10:00:00');
        $state->noteGoneFolder($root . '/Movie');
        $calls = [];

        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(
            static function (mixed ...$arguments) use (&$calls): array {
                $calls[] = 'walk from ' . RowCast::string($arguments[5]);

                return [new ScanState([], '2026-12-04 10:00:00'), [], []];
            },
        );
        $handover = $this->createMock(EmptiedTitleHandover::class);
        $handover->expects(self::once())->method('handOverOwed')->willReturnCallback(
            static function () use (&$calls): Result {
                $calls[] = 'hand over';

                return Result::successWithInt(1);
            },
        );

        $this->scanChangeAbsorber($this->queued([]), $pipeline, $root, handover: $handover)
            ->absorb($state, [], new NullRowUpdatePublisher(), 7);

        self::assertSame(['walk from 2026-12-04 10:00:00', 'hand over'], $calls);
    }

    /** A failed read of the queue still walks the gone files' folders, and takes nothing. */
    public function testAQueueThatCannotBeReadStillWalksTheGoneFolders(): void
    {
        $root = $this->root();
        mkdir($root . '/Movie');

        $pipeline = $this->createMock(ScannedFilePipeline::class);
        // Whoever started the scan, nobody asked for the folders it takes in.
        $pipeline->expects(self::once())->method('reconcile')
            ->willReturnCallback(static function (mixed ...$arguments): array {
                self::assertContains(\App\Library\ValueObjects\ScanStart::Automatic, $arguments);

                return [new ScanState([]), [], []];
            });
        $queued = $this->createMock(QueuedWatchScans::class);
        $queued->method('foldersWithin')->willReturn(Result::databaseFailure('locked'));
        $queued->expects(self::never())->method('takeWalked');

        $state = new ScanState([]);
        $state->noteGoneFolder($root . '/Movie');

        $this->absorber($queued, $pipeline)->absorb($state, [], new NullRowUpdatePublisher(), 7);

        self::assertSame(0, $state->stats()->getAbsorbedWatchFolders());
    }

    /**
     * A folder whose share does not answer is not walked, so nothing is taken out of its
     * watch scan.
     */
    public function testAFolderOnASilentShareIsNotTaken(): void
    {
        $root = $this->root();
        mkdir($root . '/Show X');
        $folder = PathNormalizer::normalize($root . '/Show X');

        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::never())->method('reconcile');
        $queued = $this->createMock(QueuedWatchScans::class);
        $queued->method('foldersWithin')->willReturn(Result::successWithObject(new QueuedWatchFolders([$folder], '2026-11-15 08:00:00')));
        $queued->expects(self::never())->method('takeWalked');
        $state = new ScanState([]);

        $this->absorber($queued, $pipeline, null, new HeldPathAnswerProbe([$folder => PHP_INT_MAX]))
            ->absorb($state, [], new NullRowUpdatePublisher(), 7);

        self::assertSame(0, $state->stats()->getAbsorbedWatchFolders());
    }

    /**
     * A folder the walk could not open is left out of the take, and the folder it walked is
     * taken.
     */
    public function testAFolderTheWalkCouldNotOpenIsLeftInItsWatchScan(): void
    {
        $root = $this->root();
        mkdir($root . '/Show X');
        mkdir($root . '/Show Y');
        $unreadable = PathNormalizer::normalize($root . '/Show X');
        $readable = PathNormalizer::normalize($root . '/Show Y');

        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(static function () use ($unreadable): array {
            $delta = new ScanState([]);
            $delta->recordUnreadableDirectories([$unreadable . '/Season 1']);

            return [$delta, [], []];
        });
        $queued = $this->createMock(QueuedWatchScans::class);
        $queued->method('foldersWithin')->willReturn(Result::successWithObject(new QueuedWatchFolders([$unreadable, $readable], '2026-11-15 08:00:00')));
        $queued->expects(self::once())->method('takeWalked')
            ->with(self::anything(), [$readable], 7)->willReturn(Result::successWithInt(0));
        $state = new ScanState([]);

        $this->absorber($queued, $pipeline)->absorb($state, [], new NullRowUpdatePublisher(), 7);

        self::assertSame(1, $state->stats()->getAbsorbedWatchFolders());
    }

    /**
     * While the walk runs, the scan's own task monitor has a Changed Folders row whose count moves
     * with the files the walk compares and then with the NFO files it reads, and which ends with
     * its totals. The log names how many folders the walk takes before it starts. Production's
     * first scan showed one note on a full MediaInfo row for that whole stretch.
     */
    public function testTheWalkReportsOnTheScansChangedFoldersRowAndInTheLog(): void
    {
        $root = $this->root();
        foreach (['/Show A', '/Show B'] as $folder) {
            mkdir($root . $folder);
        }
        $scan = $this->scanAtTheEndOfMediaInfo(readsNfo: true);
        $rows = [];
        $row = static fn(): array => self::changedFoldersRow($scan);

        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(
            static function ($publisher, ScanProgressReporter $progress) use ($row, &$rows): array {
                $rows[] = $row();
                $progress->advance(5, 20, 'comparing against the database');
                $rows[] = $row();
                $delta = new ScanState([]);
                for ($file = 0; $file < 20; $file++) {
                    $delta->incrementScanned('/lib/Show A/file' . $file . '.mkv');
                }

                return [$delta, [], []];
            },
        );
        /** @var \ArrayObject<int, string|null> $given */
        $given = new \ArrayObject();
        $nfo = $this->createMock(NfoReadPass::class);
        $nfo->expects(self::once())->method('run')->willReturnCallback(
            static function (array $directories, array $files, array $titles, array $unread, WorkProgressListener $progress, ?string $owedSince = null) use ($row, &$rows, $given): Result {
                $given->append($owedSince);
                $progress->advance(0, 3);
                $rows[] = $row();
                $progress->advance(2, 3, 'tvshow.nfo');
                $rows[] = $row();

                return Result::successWithInt(3);
            },
        );
        $logger = new SpyLogger();
        $before = gmdate('Y-m-d H:i:s');

        $this->absorber($this->queued([$root . '/Show A', $root . '/Show B']), $pipeline, logger: $logger, nfoReadPass: $nfo)
            ->absorb(new ScanState([]), [$root], new NullRowUpdatePublisher(), 7, $scan);

        $walking = 'walking 2 folders that changed during the scan';
        $reading = 'reading NFO files in the folders that changed';
        self::assertSame([
            [StageState::Active, null, null, $walking, ''],
            [StageState::Active, 5, 20, $walking, ''],
            [StageState::Active, 0, 3, $reading, ''],
            [StageState::Active, 2, 3, $reading, ''],
        ], $rows);
        self::assertSame([StageState::Done, null, null, '', '2 folders, 20 files, 3 NFO files'], $row());
        // The scan's own pass has tried every NFO file owed before the walk, so the walk reads
        // only what it found new or changed.
        self::assertCount(1, $given);
        $since = $given[0];
        self::assertIsString($since);
        self::assertGreaterThanOrEqual($before, $since);
        self::assertContains(
            'Walking 2 folders that changed during the scan: 2 the watcher queued and none whose files were gone before their media info was read.',
            array_column($logger->entries, 'message'),
        );
    }

    /** A scan whose watcher queued nothing and whose files all stayed shows no Changed Folders row. */
    public function testNothingChangedShowsNoRow(): void
    {
        $scan = $this->scanAtTheEndOfMediaInfo();

        $this->absorber($this->queued([]), self::createStub(ScannedFilePipeline::class))
            ->absorb(new ScanState([]), [], new NullRowUpdatePublisher(), 7, $scan);

        self::assertSame([], self::changedFoldersRow($scan));
    }

    private function scanAtTheEndOfMediaInfo(bool $readsNfo = false): ScanProgressReporter
    {
        $scan = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), [], $readsNfo),
            new NullScanProgressListener(),
            new SettableMonotonicClock(),
            self::createStub(LoggerInterface::class),
        );
        $scan->beginPhase(ScanPhase::mediaInfo());
        $scan->advance(10, 10);

        return $scan;
    }

    /**
     * The Changed Folders row as [state, done, total, note, figure], or [] when the scan has none.
     *
     * @return list<mixed>
     */
    private static function changedFoldersRow(ScanProgressReporter $scan): array
    {
        foreach ($scan->snapshot()->stages as $stage) {
            if ($stage->key === 'changed_folders') {
                return [$stage->state, $stage->done, $stage->total, $stage->note, $stage->figure];
            }
        }

        return [];
    }

    /** @param list<string> $folders */
    private function queued(array $folders): QueuedWatchScans
    {
        $queued = self::createStub(QueuedWatchScans::class);
        $queued->method('foldersWithin')->willReturn(Result::successWithObject(new QueuedWatchFolders($folders, '2026-11-15 08:00:00')));
        $queued->method('takeWalked')->willReturn(Result::successWithInt(0));

        return $queued;
    }

    private function root(): string
    {
        if ($this->root === '') {
            $base = $this->createTemporaryDirectory('absorb');
            $this->root = PathNormalizer::normalize(realpath($base) ?: $base);
        }

        return $this->root;
    }

    private function absorber(
        QueuedWatchScans         $queued,
        ScannedFilePipeline      $pipeline,
        ?MediaIdentityRepository $identities = null,
        ?HeldPathAnswerProbe     $probe = null,
        ?LoggerInterface         $logger = null,
        ?NfoReadPass             $nfoReadPass = null,
    ): ScanChangeAbsorber {
        return $this->scanChangeAbsorber($queued, $pipeline, $this->root(), $identities, $probe, $logger, $nfoReadPass);
    }
}
