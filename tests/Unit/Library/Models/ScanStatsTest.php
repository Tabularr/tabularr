<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Models;

use App\Library\Models\EnrichmentOutcome;
use App\Library\Models\ScanStats;
use App\Library\ValueObjects\ScanPhase;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

final class ScanStatsTest extends TestCase
{
    public function testStartsAtZero(): void
    {
        $stats = new ScanStats();
        self::assertSame(0, $stats->getTotalScanned());
        self::assertSame(0, $stats->getFastPathHits());
        self::assertSame(0, $stats->getSlowPathChecks());
        self::assertSame(0, $stats->getRenamed());
        self::assertSame(0, $stats->getMoved());
        self::assertSame(0, $stats->getNewFiles());
        self::assertSame(0, $stats->getMissing());
    }

    public function testIncrementTotalScanned(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        self::assertSame(2, $stats->getTotalScanned());
    }

    public function testIncrementFastPathHits(): void
    {
        $stats = new ScanStats();
        $stats->incrementFastPathHits();
        self::assertSame(1, $stats->getFastPathHits());
    }

    public function testIncrementSlowPathChecks(): void
    {
        $stats = new ScanStats();
        $stats->incrementSlowPathChecks();
        $stats->incrementSlowPathChecks();
        $stats->incrementSlowPathChecks();
        self::assertSame(3, $stats->getSlowPathChecks());
    }

    public function testIncrementRenamed(): void
    {
        $stats = new ScanStats();
        $stats->incrementRenamed();
        self::assertSame(1, $stats->getRenamed());
    }

    public function testIncrementMoved(): void
    {
        $stats = new ScanStats();
        $stats->incrementMoved();
        self::assertSame(1, $stats->getMoved());
    }

    public function testIncrementNewFiles(): void
    {
        $stats = new ScanStats();
        $stats->incrementNewFiles();
        $stats->incrementNewFiles();
        self::assertSame(2, $stats->getNewFiles());
    }

    public function testAddMissing(): void
    {
        $stats = new ScanStats();
        $stats->addMissing(5);
        self::assertSame(5, $stats->getMissing());
        $stats->addMissing(3);
        self::assertSame(8, $stats->getMissing());
    }

    public function testAllCountersIndependent(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementFastPathHits();
        $stats->addMissing(3);

        self::assertSame(2, $stats->getTotalScanned());
        self::assertSame(1, $stats->getFastPathHits());
        self::assertSame(0, $stats->getRenamed());
        self::assertSame(3, $stats->getMissing());
    }

    /** A run walks files unless it records otherwise, which only a force-populate run does. */
    public function testARunIsNotEnrichmentOnlyUntilItSaysSo(): void
    {
        $stats = new ScanStats();
        self::assertFalse($stats->isEnrichmentOnly());

        $stats->recordEnrichmentOnly();

        self::assertTrue($stats->isEnrichmentOnly());
    }

    /** Passes of one phase add up, and the list comes back in scan phase order. */
    public function testEnrichmentOutcomesSumPerPhaseInPhaseOrder(): void
    {
        $stats = new ScanStats();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('plex'), 4));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 2, 0, 1));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 3, 1, 0));

        $outcomes = $stats->getEnrichmentOutcomes();

        self::assertSame([ScanPhases::of('sonarr'), ScanPhases::of('plex')], array_map(
            static fn(EnrichmentOutcome $outcome): ScanPhase => $outcome->phase,
            $outcomes,
        ));
        self::assertSame(5, $outcomes[0]->refreshed);
        self::assertSame(1, $outcomes[0]->failed);
        self::assertSame(1, $outcomes[0]->changed);
    }

    /**
     * Files the walk found and could not stat on a lost share leave the unreadable count for
     * the kept count, a new share joins the lost roots, and a share already there keeps its
     * reason.
     */
    public function testUnreadFilesOnALostShareCountAsKeptThere(): void
    {
        $stats = new ScanStats();
        foreach (range(1, 3) as $ignored) {
            $stats->incrementUnreadableFiles();
        }
        $stats->recordRootsLostDuringScan(['/mnt/a'], 4, ['/mnt/a' => \App\Library\ValueObjects\LostRootReason::FstabUnmounted]);

        $stats->keepUnreadOnLostRoots(
            ['/mnt/b'],
            [
                '/mnt/a' => \App\Library\ValueObjects\LostRootReason::StoppedAnswering,
                '/mnt/b' => \App\Library\ValueObjects\LostRootReason::StoppedAnswering,
            ],
            2,
        );

        self::assertSame(1, $stats->getUnreadableFiles());
        self::assertSame(6, $stats->getKeptWithLostRoots());
        self::assertSame(['/mnt/a', '/mnt/b'], $stats->getRootsLostDuringScan());
        self::assertSame(\App\Library\ValueObjects\LostRootReason::FstabUnmounted, $stats->getLostRootReasons()['/mnt/a']);
    }

    /**
     * The walk counters stay, because the absorbed folders were walked once already. The total
     * gains a file at a path no row held and loses a row marked missing. A renamed, moved or
     * relinked file was counted at its old path.
     */
    public function testChangesFromAnAbsorbedWalkAddTheDispositionsButNotTheWalkCounters(): void
    {
        $stats = new ScanStats();
        for ($file = 0; $file < 6; $file++) {
            $stats->incrementTotalScanned();
        }
        $stats->incrementFastPathHits();
        $delta = new ScanStats();
        for ($file = 0; $file < 5; $file++) {
            $delta->incrementTotalScanned();
        }
        $delta->incrementFastPathHits();
        $delta->incrementNewFiles();
        $delta->incrementRenamed();
        $delta->incrementMoved();
        $delta->incrementRelinked();
        $delta->incrementChanged();
        $delta->addMissing(2);

        $stats->addChangesFrom($delta);

        self::assertSame(5, $stats->getTotalScanned(), 'one new file in, two missing rows out');
        self::assertSame(1, $stats->getFastPathHits());
        self::assertSame(1, $stats->getNewFiles());
        self::assertSame(1, $stats->getRenamed());
        self::assertSame(1, $stats->getMoved());
        self::assertSame(1, $stats->getChanged());
        self::assertSame(2, $stats->getMissing());
    }

    /**
     * A file this scan added and the walk then found gone is a row the scan wrote and a row it
     * ended, so it counts once as new and once as missing, and the files total counts only the
     * file that replaced it, because the total counts the files the library holds.
     */
    public function testAFileAddedAndReplacedInOneScanCountsAsNewAndMissingAndOnceInTheTotal(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementNewFiles();
        $stats->incrementNewFiles();
        $delta = new ScanStats();
        $delta->incrementTotalScanned();
        $delta->incrementNewFiles();
        $delta->addMissing(1);

        $stats->addChangesFrom($delta);

        self::assertSame([2, 3, 1], [$stats->getTotalScanned(), $stats->getNewFiles(), $stats->getMissing()]);
    }

    /** An unreadable file the walk lists again was counted unreadable by the first walk. */
    public function testAnUnreadableFileTheWalkListsAgainCountsOnce(): void
    {
        $stats = new ScanStats();
        $stats->incrementUnreadableFiles();
        $delta = new ScanStats();
        $delta->incrementUnreadableFiles();
        $delta->incrementUnreadableFiles();

        $stats->addChangesFrom($delta, unreadableCounted: 1);

        self::assertSame(2, $stats->getUnreadableFiles());
    }

    public function testGoneFilesCountAsRewalkedOnlyUntilAnotherIsCounted(): void
    {
        $stats = new ScanStats();
        self::assertFalse($stats->wereMediaInfoGoneRewalked(), 'nothing was gone');

        $stats->addMediaInfoGone(2);
        $stats->addMediaInfoGone(0);
        $stats->recordMediaInfoGoneRewalked();
        self::assertSame(2, $stats->getMediaInfoGone());
        self::assertTrue($stats->wereMediaInfoGoneRewalked());

        $stats->addMediaInfoGone(1);
        self::assertFalse($stats->wereMediaInfoGoneRewalked());
    }

    /**
     * A file the walk could not stat whose folder then listed without it moves from the
     * unreadable count to the gone count, never past what was counted unreadable, and a walk
     * taken in during the scan adds its gone files to the run's. One no row held leaves the total.
     */
    public function testAFileReplacedDuringTheWalkCountsGoneRatherThanUnreadable(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementUnreadableFiles();
        $stats->incrementUnreadableFiles();
        $stats->countUnreadableAsGone(1, unindexed: 1);
        self::assertSame([1, 1, 1], [$stats->getUnreadableFiles(), $stats->getMediaInfoGone(), $stats->getTotalScanned()]);

        $stats->countUnreadableAsGone(5);
        self::assertSame([0, 2, 1], [$stats->getUnreadableFiles(), $stats->getMediaInfoGone(), $stats->getTotalScanned()], 'an indexed file stays counted until its row is marked missing');

        $delta = new ScanStats();
        $delta->addMediaInfoGone(1);
        $stats->addChangesFrom($delta);
        self::assertSame(3, $stats->getMediaInfoGone());
    }

    /** A pass that synced an album takes it out of an earlier pass's unplaced count. */
    public function testUnplacedAlbumsAreKeptPerMediaManagerUntilAPassSyncsThem(): void
    {
        $stats = new ScanStats();
        $stats->noteUnplacedAlbums('Lidarr', [10, 11], []);
        $stats->noteUnplacedAlbums('Lidarr 4K', [20], []);
        $stats->noteUnplacedAlbums('Lidarr', [11], [10]);

        self::assertSame(['Lidarr' => 1, 'Lidarr 4K' => 1], $stats->getUnplacedAlbumCounts());

        $stats->noteUnplacedAlbums('Lidarr', [], [11]);
        self::assertSame(['Lidarr 4K' => 1], $stats->getUnplacedAlbumCounts());
    }

    public function testAbsorbedWatchFoldersAddUp(): void
    {
        $stats = new ScanStats();
        $stats->addAbsorbedWatchFolders(2);
        $stats->addAbsorbedWatchFolders(0);
        $stats->addAbsorbedWatchFolders(3);

        self::assertSame(5, $stats->getAbsorbedWatchFolders());
    }

    /**
     * A gone folder counts as holding indexed files when the run found gone a file at it or in a
     * folder below it, such as a season folder, and a gone folder that held none is left out.
     */
    public function testTheGoneFoldersThatHeldFilesAreThoseAFileWasFoundGoneUnder(): void
    {
        $stats = new ScanStats();
        $stats->recordVanishedRoots(['/tv/Show A (2010)', '/tv/Show B (2011)', '/tv/Show']);
        $stats->noteFoldersFoundMissing(['/tv/Show A (2010)/Season 01', '/tv/Show C (2012)']);

        self::assertSame(['/tv/Show A (2010)'], $stats->getVanishedRootsThatHeldFiles());
        self::assertSame(['/tv/Show A (2010)', '/tv/Show B (2011)', '/tv/Show'], $stats->getVanishedRoots());
    }

    /** A root lost partway, gone from disk, or skipped as unreachable is not a walk that finished. */
    public function testTheFinishedWalkRootsLeaveOutTheRootsTheWalkDidNotFinish(): void
    {
        $stats = new ScanStats();
        $stats->recordWalkedRoots(['/tv', '/movies', '/music', '/books', '/kids']);
        $stats->recordRootsLostDuringScan(['/movies'], 3);
        $stats->recordVanishedRoots(['/music']);
        $stats->recordSkippedRoots([new \App\Library\ValueObjects\UnreachableDirectory('/books', 'The share gave no answer.')]);

        self::assertSame(['/tv', '/kids'], $stats->getFinishedWalkRoots());
    }

    /**
     * A scan changed something when a file was added, renamed, moved, relinked, changed, or went
     * missing, when an NFO file was read, when MediaInfo was read, when a source corrected or
     * changed a title, or when it announced changed rows, and nothing else. A media server's read
     * count alone says nothing, because a forced walk reads every title whether or not one changed.
     */
    public function testItChangedAnythingOnlyWhenARowOrAFileChanged(): void
    {
        $stats = new ScanStats();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('plex'), 134));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 22, 0, 0));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhase::mediaInfo(), 0));
        $stats->recordNfoRead(0);
        self::assertFalse($stats->changedAnything());

        $changes = [
            'a new file' => static fn(ScanStats $s) => $s->incrementNewFiles(),
            'a missing file' => static fn(ScanStats $s) => $s->addMissing(1),
            'an NFO file read' => static fn(ScanStats $s) => $s->recordNfoRead(1),
            'MediaInfo read' => static fn(ScanStats $s) => $s->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhase::mediaInfo(), 1)),
            'a corrected title' => static fn(ScanStats $s) => $s->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 22, 0, 1)),
            'changed rows' => static fn(ScanStats $s) => $s->recordRowsChanged(),
        ];
        foreach ($changes as $what => $change) {
            $changed = new ScanStats();
            $change($changed);
            self::assertTrue($changed->changedAnything(), $what);
        }
    }
}
