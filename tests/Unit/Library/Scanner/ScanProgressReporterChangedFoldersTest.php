<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Progress\Stage;
use App\Core\Progress\StageState;
use App\Library\Scanner\ChangedFolderProgress;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\ScanPhases;

/**
 * The task monitor's Changed Folders row, which a full scan shows while it walks again the folders
 * that changed while it ran. Production's first scan of 1.3 million files spent a long stretch on
 * that walk while the monitor showed one note on a MediaInfo row whose count was full, and the
 * lanes of every media manager and media server said they waited for media info.
 */
final class ScanProgressReporterChangedFoldersTest extends TestCase
{
    private const string WALKING = 'walking 3 folders that changed during the scan';

    /** The walk's note as its row shows it, starting with a capital. */
    private const string WALKING_ROW = 'Walking 3 folders that changed during the scan';

    private RecordingScanProgressListener $listener;
    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->listener = new RecordingScanProgressListener();
        $this->clock = new SettableMonotonicClock();
    }

    private function reporter(): ScanProgressReporter
    {
        return new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), ['radarr', 'plex'], readsNfo: true),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
        );
    }

    /** A scan at the end of its media info pass, with every earlier phase done. */
    private function atTheEndOfMediaInfo(): ScanProgressReporter
    {
        $reporter = $this->reporter();
        foreach ([ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::nfo()] as $phase) {
            $reporter->beginPhase($phase);
            $reporter->endPhase();
        }
        $reporter->beginPhase(ScanPhase::mediaInfo());
        $reporter->advance(10, 10);

        return $reporter;
    }

    /** @return list<string> */
    private static function keys(ScanProgressReporter $reporter): array
    {
        return array_map(static fn(Stage $stage): string => $stage->key, $reporter->snapshot()->stages);
    }

    private static function stage(ScanProgressReporter $reporter, string $key): Stage
    {
        foreach ($reporter->snapshot()->stages as $stage) {
            if ($stage->key === $key) {
                return $stage;
            }
        }
        self::fail('No stage ' . $key);
    }

    /**
     * The walk has a row of its own after NFO files, whose count moves with the walk and which
     * ends with its totals and the time it took.
     */
    public function testTheWalkHasARowAfterNfoFilesThatCountsAndEndsWithItsTotals(): void
    {
        $reporter = $this->atTheEndOfMediaInfo();
        $reporter->beginInterlude(ChangedFolderProgress::row(self::WALKING));
        $reporter->advanceInterlude(40, 120);

        self::assertSame(
            ['reconcile', 'companions', 'nfo', 'changed_folders', 'mediainfo'],
            array_slice(self::keys($reporter), 0, 5),
        );
        $row = self::stage($reporter, 'changed_folders');
        self::assertSame('Changed Folders', $row->label);
        self::assertSame(StageState::Active, $row->state);
        self::assertSame([40, 120, self::WALKING_ROW], [$row->done, $row->total, $row->note]);

        $this->clock->advance(5.0);
        $reporter->advanceInterlude(2, 4, 'reading NFO files in the folders that changed');
        self::assertSame([2, 4, 'Reading NFO files in the folders that changed'], [
            self::stage($reporter, 'changed_folders')->done,
            self::stage($reporter, 'changed_folders')->total,
            self::stage($reporter, 'changed_folders')->note,
        ]);

        $this->clock->advance(7.0);
        $reporter->endInterlude('3 folders, 120 files, 4 NFO files');
        $done = self::stage($reporter, 'changed_folders');

        self::assertSame(StageState::Done, $done->state);
        self::assertSame([null, null, '', '3 folders, 120 files, 4 NFO files'], [$done->done, $done->total, $done->note, $done->figure]);
        self::assertSame(12000, $done->elapsedMs);
        $this->clock->advance(30.0);
        self::assertSame(12000, self::stage($reporter, 'changed_folders')->elapsedMs, 'a finished row keeps its time');
    }

    /** A scan whose walk finds no changed folder never begins the row, so it has none. */
    public function testAScanThatWalksNoChangedFolderHasNoRow(): void
    {
        $reporter = $this->atTheEndOfMediaInfo();
        $reporter->endPhase();

        self::assertNotContains('changed_folders', self::keys($reporter));
    }

    /** With no phase for NFO files the row follows the last phase before media info. */
    public function testWithNoNfoPhaseTheRowFollowsTheFilesPhases(): void
    {
        $reporter = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), ['radarr']),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
        );
        $reporter->beginPhase(ScanPhase::mediaInfo());
        $reporter->beginInterlude(ChangedFolderProgress::row(self::WALKING));

        $keys = self::keys($reporter);
        self::assertSame(array_search('mediainfo', $keys, true), array_search('changed_folders', $keys, true) + 1);
    }

    /**
     * While the walk runs, the MediaInfo row and the lanes that wait for media info are drawn as
     * waiting and say in a sentence that they wait for the changed folders, with no liveness
     * clause, and afterwards the lanes wait for media info again, because media info then reads
     * the files the walk queued.
     */
    public function testTheWaitingRowsWaitForTheChangedFoldersWhileTheWalkRuns(): void
    {
        $radarr = ScanPhases::of('radarr');
        $reporter = $this->reporter();
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $radarr], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($radarr, 0.9);
        $reporter->advanceLane($radarr, 1058, 1058);
        $reporter->endLane($radarr);
        $reporter->advance(10, 10);

        $reporter->beginInterlude(ChangedFolderProgress::row(self::WALKING));
        $this->clock->advance(65.0);
        $reporter->advanceInterlude(3, 9);

        self::assertSame('Radarr reads the rest of its titles once Tabularr has looked through the folders that changed during the scan.', self::stage($reporter, 'radarr')->note);
        self::assertSame('MediaInfo waits for Tabularr to look through the folders that changed during the scan.', self::stage($reporter, 'mediainfo')->note);
        self::assertSame([StageState::Pending, StageState::Pending], [self::stage($reporter, 'radarr')->state, self::stage($reporter, 'mediainfo')->state]);
        self::assertSame(self::WALKING_ROW, self::stage($reporter, 'changed_folders')->note);

        $reporter->endInterlude('3 folders, 9 files');
        self::assertSame('Radarr reads the rest of its titles once MediaInfo has read the new files.', self::stage($reporter, 'radarr')->note);
        self::assertSame(StageState::Active, self::stage($reporter, 'mediainfo')->state);
        self::assertSame('', self::stage($reporter, 'mediainfo')->note, 'media info has its own note again, and no liveness from the walk');
    }

    /** The live line leads with the walk, in the group's form and in a phase's. */
    public function testTheLineLeadsWithTheWalk(): void
    {
        $reporter = $this->atTheEndOfMediaInfo();
        $reporter->beginInterlude(ChangedFolderProgress::row(self::WALKING));
        $reporter->advanceInterlude(40, 120);

        self::assertStringStartsWith('Changed Folders 40 of 120 files, ' . self::WALKING, $this->listener->lastMessage());

        $group = $this->reporter();
        $group->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('radarr')], ScanPhase::mediaInfo());
        $group->advance(10, 10);
        $group->beginInterlude(ChangedFolderProgress::row(self::WALKING));
        $group->advanceInterlude(40, 120);

        self::assertStringStartsWith('Changed Folders 40/120 ' . self::WALKING . '; ', $this->listener->lastMessage());
    }

    /** A walk whose count sits still says it is still working, as every other row does. */
    public function testAQuietWalkSaysItIsStillWorking(): void
    {
        $reporter = $this->atTheEndOfMediaInfo();
        $reporter->beginInterlude(ChangedFolderProgress::row(self::WALKING));
        $this->clock->advance(25.0);

        self::assertSame('Walking 3 folders that changed during the scan. It is still working, and its count last changed 25 seconds ago.', self::stage($reporter, 'changed_folders')->note);
    }

    /** The row's note starts with a capital, as the row shows it on a line of its own. */
    public function testTheWalksNoteStartsWithACapital(): void
    {
        $reporter = $this->atTheEndOfMediaInfo();
        $reporter->beginInterlude(ChangedFolderProgress::row(self::WALKING));

        self::assertSame('Walking 3 folders that changed during the scan', self::stage($reporter, 'changed_folders')->note);
    }
}
