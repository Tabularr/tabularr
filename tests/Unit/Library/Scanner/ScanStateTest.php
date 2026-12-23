<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\ScanState;
use App\Library\ValueObjects\TitleMetadata;
use PHPUnit\Framework\TestCase;

final class ScanStateTest extends TestCase
{
    /**
     * A source reads again only the titles a file kind it reads changed. A title a change of no
     * known file entered is read by every source, and stays so whatever file comes after.
     */
    public function testASourceReadsTheTitlesAKindItReadsChangedAndAnUnknownChangeIsEveryones(): void
    {
        $state = new ScanState();
        $state->noteChangedTitlePath('/tv/Sidecars', 'text');
        $state->noteChangedTitlePath('/tv/Sidecars', 'image');
        $state->noteChangedTitlePath('/tv/Episode', 'video');
        $state->noteChangedTitlePath('/tv/Restored');
        $state->noteChangedTitlePath('/tv/Restored', 'image');
        $state->noteChangedTitlePath('/tv/Later Unknown', 'image');
        $state->noteChangedTitlePath('/tv/Later Unknown');

        self::assertSame(['/tv/Episode', '/tv/Restored', '/tv/Later Unknown'], $state->changedTitlePathsReading(['video', 'audio']));
        self::assertSame(['/tv/Sidecars', '/tv/Restored', '/tv/Later Unknown'], $state->changedTitlePathsReading(['image']));
        self::assertSame($state->getChangedTitlePaths(), $state->changedTitlePathsReading(null));
    }

    /**
     * A title whose every changed file is an NFO file, other text, or an image is sidecar only.
     * A subtitle, a video, a file of a kind no source names, or a change of no one file is not.
     */
    public function testATitleIsSidecarOnlyWhenEveryChangedFileIsTextOrAnImage(): void
    {
        $state = new ScanState();
        $state->noteChangedTitlePath('/tv/Nfo', 'text');
        $state->noteChangedTitlePath('/tv/Nfo', 'image');
        $state->noteChangedTitlePath('/tv/Subtitle', 'subtitle');
        $state->noteChangedTitlePath('/tv/Episode', 'image');
        $state->noteChangedTitlePath('/tv/Episode', 'video');
        $state->noteChangedTitlePath('/tv/Disc', \App\Library\ValueObjects\ScanPhase::changedFileCategory('iso'));
        $state->noteChangedTitlePath('/tv/Restored');
        $state->noteChangedTitlePath('/tv/Thumbs', 'image');

        self::assertSame(['/tv/Nfo', '/tv/Thumbs'], $state->sidecarOnlyTitlePaths());
    }

    /**
     * A folder that files left is NFO-only when every file that left it is an NFO file, other
     * text, or an image and every file that changed in it is too. A moved video, a moved
     * subtitle, a moved file of a kind no source names, or a move whose file is not known is media.
     */
    public function testAFolderThatOnlyNfoFilesOrImagesLeftIsSidecarOnly(): void
    {
        $state = new ScanState();
        $state->noteTitleMove('/tv/Nfo Left', '/tv/Nfo Arrived', 'text');
        $state->noteChangedTitlePath('/tv/Nfo Arrived', 'text');
        $state->noteTitleMove('/tv/Art Left', '/tv/Other', 'image');
        $state->noteTitleMove('/tv/Art Left', '/tv/Other', 'text');
        $state->noteTitleMove('/tv/Video Left', '/tv/Other', 'image');
        $state->noteTitleMove('/tv/Video Left', '/tv/Other', 'video');
        $state->noteTitleMove('/tv/Subtitle Left', '/tv/Other', 'subtitle');
        $state->noteTitleMove('/tv/Disc Left', '/tv/Other', \App\Library\ValueObjects\ScanPhase::changedFileCategory('iso'));
        $state->noteTitleMove('/tv/Unknown Left', '/tv/Other');
        $state->noteTitleMove('/tv/Got An Episode', '/tv/Other', 'text');
        $state->noteChangedTitlePath('/tv/Got An Episode', 'video');
        $state->noteChangedTitlePath('/tv/Other', 'video');

        $sidecarOnly = $state->sidecarOnlyTitlePaths();
        sort($sidecarOnly);

        self::assertSame(['/tv/Art Left', '/tv/Nfo Arrived', '/tv/Nfo Left'], $sidecarOnly);
        self::assertSame(['/tv/Nfo Arrived', '/tv/Got An Episode', '/tv/Other'], $state->getChangedTitlePaths(), 'A folder files left stays outside the changed-title ledger.');
    }

    /** A walk taken in during the scan brings the kinds of the files it moved. */
    public function testAWalkTakenInBringsTheKindsOfTheFilesItMoved(): void
    {
        $state = new ScanState();
        $state->noteTitleMove('/tv/Both', '/tv/New', 'video');
        $delta = new ScanState();
        $delta->noteTitleMove('/tv/Both', '/tv/New', 'text');
        $delta->noteTitleMove('/tv/Walk Only', '/tv/New', 'image');
        $delta->noteTitleMove('/tv/Walk Video', '/tv/New', 'video');

        $state->takeInChangesFrom($delta);

        self::assertSame(['/tv/Walk Only'], $state->sidecarOnlyTitlePaths());
    }

    /**
     * A state knows when its scan started, so a relink writes down which scan moved the file, and
     * a walk taken in during the scan carries the start of the scan it joins rather than its own.
     */
    public function testAStateKeepsTheStartOfItsScanAndAWalkTakenInKeepsTheScansStart(): void
    {
        $state = new ScanState([], '2026-12-04 10:00:00');
        $delta = new ScanState([], $state->scanStartedAt());

        $state->takeInChangesFrom($delta);

        self::assertSame(['2026-12-04 10:00:00', '2026-12-04 10:00:00'], [$state->scanStartedAt(), $delta->scanStartedAt()]);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', (new ScanState())->scanStartedAt(), 'A state of its own starts now.');
    }

    /** A walk taken in during the scan brings the file kinds of the titles it changed. */
    public function testAWalkTakenInBringsItsFileKinds(): void
    {
        $state = new ScanState();
        $delta = new ScanState();
        $delta->noteChangedTitlePath('/tv/Thumbs', 'image');
        $delta->noteChangedTitlePath('/tv/Moved');

        $state->takeInChangesFrom($delta);

        self::assertSame(['/tv/Moved'], $state->changedTitlePathsReading(['video']));
        self::assertSame(['/tv/Thumbs', '/tv/Moved'], $state->changedTitlePathsReading(['image']));
    }

    public function testMissingPathMapSeedsFromConstructorAndIsUnseen(): void
    {
        $state = new ScanState(['/lib/Show/a.mkv' => 5, '/lib/Show/b.mkv' => 6]);

        self::assertSame(5, $state->getMissingMediaFileId('/lib/Show/a.mkv'));
        self::assertNotSame([], $state->getMissingPaths());

        $state->unseePath('/lib/Show/a.mkv');

        self::assertSame(['/lib/Show/b.mkv'], $state->getMissingPaths());
        self::assertSame(0, $state->getMissingMediaFileId('/lib/Show/a.mkv'));
    }

    /** A title folder keeps the first tagged subfolder noted in it, so the record grows with title folders and not with titles. */
    public function testATitleFolderKeepsOneTaggedSubfolder(): void
    {
        $state = new ScanState([]);

        $state->noteTaggedSubfolder('/lib/Kids', '/lib/Kids/Bluey {tvdb-1}');
        $state->noteTaggedSubfolder('/lib/Kids', '/lib/Kids/Peppa {tvdb-2}');
        $state->noteTaggedSubfolder('/lib/Cartoons', '/lib/Cartoons/Hey Duggee {tvdb-3}');

        self::assertSame(['/lib/Kids/Bluey {tvdb-1}', '/lib/Cartoons/Hey Duggee {tvdb-3}'], $state->getTaggedSubfolders());
    }

    public function testIncrementScannedUnseesThePath(): void
    {
        $state = new ScanState(['/lib/Show/a.mkv' => 5]);

        $state->incrementScanned('/lib/Show/a.mkv');

        self::assertSame(1, $state->getTotalScanned());
        self::assertSame([], $state->getMissingPaths());
    }

    public function testMissingPathMapCanBeReleasedAfterFinalization(): void
    {
        $state = new ScanState(['/lib/Show/a.mkv' => 5, '/lib/Show/b.mkv' => 6]);

        $state->clearMissingPaths();

        self::assertSame([], $state->getMissingPaths());
        self::assertSame([], $state->getMissingPathMap());
        self::assertSame(0, $state->getMissingMediaFileId('/lib/Show/a.mkv'));
    }

    // Slice-local candidates vs the cross-slice ledger

    // A sliced reconcile seeds candidates per slice and finalizes once, at the end. These
    // pin the handover, because getting it wrong is invisible: the scan still succeeds.

    public function testEachSliceStartsFromItsOwnCandidatesAndTheOldOnesAreCarriedOver(): void
    {
        $state = new ScanState();

        $state->beginSlice(['/lib/A/gone.mkv' => 1]);
        $state->beginSlice(['/lib/B/also-gone.mkv' => 2]);

        // The first slice's unseen path is not lost when the second slice takes over. The
        // single end-of-scan soft-delete has to see both.
        self::assertSame(['/lib/A/gone.mkv', '/lib/B/also-gone.mkv'], $state->getMissingPaths());
        self::assertSame(1, $state->getMissingMediaFileId('/lib/A/gone.mkv'));
        self::assertSame(2, $state->getMissingMediaFileId('/lib/B/also-gone.mkv'));
    }

    public function testALaterSliceSeeingAPathRevokesAnEarlierSlicesMissingClaim(): void
    {
        // This is the whole reason finalization is deferred. The file was not under the
        // first slice's walk, so that slice called it missing; the second slice then finds
        // it (a move), and the earlier claim must be withdrawn. Otherwise the source row is
        // soft-deleted as missing AND re-inserted at the destination.
        $state = new ScanState();
        $state->beginSlice(['/lib/A/moved.mkv' => 7]);
        $state->deferOutstandingMissingPaths();

        $state->unseePath('/lib/A/moved.mkv');

        self::assertSame([], $state->getMissingPaths());
    }

    public function testScanningAPathAlsoRevokesADeferredMissingClaim(): void
    {
        // Same revocation, through the other entry point: a plain fast-path hit in a later
        // slice counts as "seen" just as much as a move does.
        $state = new ScanState();
        $state->beginSlice(['/lib/A/seen-later.mkv' => 8]);
        $state->deferOutstandingMissingPaths();

        $state->incrementScanned('/lib/A/seen-later.mkv');

        self::assertSame([], $state->getMissingPaths());
    }

    public function testClearingReleasesBothTheSliceMapAndTheDeferredLedger(): void
    {
        $state = new ScanState();
        $state->beginSlice(['/lib/A/gone.mkv' => 1]);
        $state->deferOutstandingMissingPaths();
        $state->beginSlice(['/lib/B/gone.mkv' => 2]);

        $state->clearMissingPaths();

        self::assertSame([], $state->getMissingPaths());
        self::assertSame([], $state->getMissingPathMap());
    }

    public function testTitleIdCacheRoundTrips(): void
    {
        $state = new ScanState();

        self::assertNull($state->getCachedTitleId('/lib/Show'));

        $state->rememberTitleId('/lib/Show', 42);

        self::assertSame(42, $state->getCachedTitleId('/lib/Show'));
        self::assertNull($state->getCachedTitleId('/lib/Other'), 'cache is keyed by title_path');
    }

    public function testTitleMetadataCacheRoundTrips(): void
    {
        $state = new ScanState();
        $metadata = new TitleMetadata('/lib/Show', 'Show', 2020, null, null);

        self::assertNull($state->getCachedTitleMetadata('/lib/Show'));

        $state->rememberTitleMetadata('/lib/Show', $metadata);

        self::assertSame($metadata, $state->getCachedTitleMetadata('/lib/Show'));
        self::assertNull($state->getCachedTitleMetadata('/lib/Other'));
    }

    public function testMediaInfoQueueDeduplicatesAndReturnsIds(): void
    {
        $state = new ScanState();

        self::assertFalse($state->hasPendingMediaInfo());

        $state->queueMediaInfo(10);
        $state->queueMediaInfo(10);
        $state->queueMediaInfo(11);

        self::assertTrue($state->hasPendingMediaInfo());
        self::assertSame([10, 11], $state->getPendingMediaInfoIds());
    }

    public function testMediaInfoQueueRemembersWhichFilesAreAudio(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(10, audio: true);
        $state->queueMediaInfo(11);
        $state->queueMediaInfo(12, audio: true);

        self::assertTrue($state->isAudioMediaInfo(10));
        self::assertFalse($state->isAudioMediaInfo(11));
        self::assertFalse($state->isAudioMediaInfo(99), 'A file not queued is not audio.');
        self::assertSame([2, 1], $state->mediaInfoMix([10, 11, 12]));
        self::assertSame([1, 1], $state->mediaInfoMix([11, 12]));
    }

    /**
     * The gap fill queues the walk's own files again with no class. A large library's first scan of
     * 2026-11-17 lost every audio flag that way, and its bar ran 9 points ahead.
     */
    public function testAFileQueuedAgainKeepsItsClass(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(10, audio: true);
        $state->queueMediaInfo(10);

        self::assertTrue($state->isAudioMediaInfo(10));
        self::assertTrue($state->queuesMediaInfo(10));
        self::assertFalse($state->queuesMediaInfo(11));
    }

    public function testNewRowQueueDeduplicates(): void
    {
        $state = new ScanState();

        $state->queueLiveInsert(1);
        $state->queueLiveInsert(1);
        $state->queueLiveInsert(2);

        self::assertSame([1, 2], $state->drainNewRowIds());
    }

    /**
     * The queue is drained twice per scan. Once when reconcile's rows are
     * announced to an open Media Table, once at the end for anything enrichment
     * added on top. A drain that only read would announce every reconcile row a
     * second time at the end of the run.
     */
    public function testDrainingNewRowIdsEmptiesTheQueue(): void
    {
        $state = new ScanState();

        $state->queueLiveInsert(7);
        $state->queueLiveInsert(9);

        self::assertSame([7, 9], $state->drainNewRowIds());
        self::assertSame([], $state->drainNewRowIds(), 'A second drain must not repeat the first.');
        self::assertSame([], $state->drainNewRowIds());

        $state->queueLiveInsert(11);
        self::assertSame([11], $state->drainNewRowIds(), 'The queue still accepts rows after a drain.');
    }

    /** An unreadable file keeps why, for the report reconcile writes once it knows the lost shares. */
    public function testAnUnreadableFileKeepsItsReason(): void
    {
        $state = new ScanState();
        $state->noteUnreadableFile('/lib/a.mkv', 'it is a symbolic link whose target cannot be opened');

        self::assertSame(['/lib/a.mkv'], $state->getUnreadableFilePaths());
        self::assertSame(['/lib/a.mkv' => 'it is a symbolic link whose target cannot be opened'], $state->getUnreadableFileReasons());
    }

    /** A dropped media info id leaves the queue, and the others stay in it. */
    public function testADroppedMediaInfoIdLeavesTheQueue(): void
    {
        $state = new ScanState();
        $state->queueMediaInfo(1);
        $state->queueMediaInfo(2);

        $state->dropPendingMediaInfo([1, 9]);

        self::assertSame([2], $state->getPendingMediaInfoIds());
    }

    /**
     * A walk of folders that changed during the scan reaches the rest of the scan only through
     * this merge, so each ledger a later phase reads takes the walk's entries in.
     */
    public function testTakingInAWalksChangesMergesTheLedgersAndReturnsOnlyNewMediaInfoWork(): void
    {
        $state = new ScanState([]);
        $state->queueMediaInfo(1);
        $state->noteChangedTitlePath('/lib/Show A');
        $state->incrementNewFiles();

        $delta = new ScanState([]);
        $delta->queueMediaInfo(1);
        $delta->queueMediaInfo(2);
        $delta->noteChangedTitlePath('/lib/Show B');
        $state->noteTitleMove('/lib/Old Show', '/lib/Show A');
        $state->noteTitleMove('', '/lib/Show A');
        $delta->noteTitleMove('/lib/Old Show', '/lib/Show B');
        $delta->noteTitleMove('/lib/Old Show', '/lib/Show B');
        $delta->noteTitleMove('/lib/1984', '/lib/Show B');
        $delta->incrementNewFiles();
        $delta->incrementRenamed();

        self::assertSame([2], $state->takeInChangesFrom($delta));
        self::assertSame([1, 2], $state->getPendingMediaInfoIds());
        self::assertSame(['/lib/Show A', '/lib/Show B'], $state->getChangedTitlePaths());
        self::assertSame(['/lib/Old Show' => ['/lib/Show A', '/lib/Show B'], '/lib/1984' => ['/lib/Show B']], $state->getMoveDestinations());
        self::assertSame(['/lib/Old Show' => ['/lib/Show A' => 1, '/lib/Show B' => 2], '/lib/1984' => ['/lib/Show B' => 1]], $state->getMovedFileCounts(), 'A worker\'s moves add to the counts.');
        self::assertSame(2, $state->stats()->getNewFiles());
        self::assertSame(1, $state->stats()->getRenamed());
    }

    /**
     * The sixth purge's scan wrote a file, Radarr replaced it while the scan ran, and the walk the
     * scan took in from a queued watch scan ended the old row and wrote the new one. The summary
     * counts every row the scan wrote and every row it ended, as the database holds them, so a
     * row this scan added and lost counts as new and as missing, as a row the library held before
     * the scan counts as missing. Either leaves the files total.
     */
    public function testAWalkTakenInCountsEveryRowTheScanWroteAndEnded(): void
    {
        $state = new ScanState([]);
        foreach ([1, 2, 3] as $mediaFileId) {
            $state->incrementScanned('/lib/file-' . $mediaFileId . '.mkv');
        }
        $state->queueLiveInsert(1, added: true);
        $state->incrementNewFiles();
        $state->queueLiveInsert(2);
        $delta = new ScanState([]);
        $delta->incrementScanned('/lib/replacement.mkv');
        $delta->queueLiveInsert(9, added: true);
        $delta->incrementNewFiles();
        $delta->noteMarkedMissing(1, '/lib/one.mkv');
        $delta->noteMarkedMissing(3, '/lib/three.mkv');
        $delta->addMissing(2);

        $state->takeInChangesFrom($delta);

        self::assertSame(
            [2, 2, 2],
            [$state->stats()->getTotalScanned(), $state->stats()->getNewFiles(), $state->stats()->getMissing()],
            'rows 1 and 9 were added, rows 1 and 3 were ended, and the library holds rows 2 and 9',
        );
    }

    /** A file still unreadable when the walk taken in lists it again is counted once. */
    /** The rows a walk taken in marked missing join this scan's, for the moved title pairs read after enrichment. */
    public function testAWalkTakenInCarriesTheRowsItMarkedMissing(): void
    {
        $state = new ScanState();
        $state->noteMarkedMissing(4, '/lib/Show/four.mkv');
        $delta = new ScanState();
        $delta->noteMarkedMissing(9, '/lib/Film/nine.mkv');

        $state->takeInChangesFrom($delta);

        self::assertSame([4, 9], $state->getMarkedMissingFileIds());
        self::assertSame(['/lib/Show/four.mkv', '/lib/Film/nine.mkv'], $state->getGoneFiles(), 'The files a walk taken in found gone are not told to the media servers.');
    }

    public function testAWalkTakenInCountsAFileStillUnreadableOnce(): void
    {
        $state = new ScanState([]);
        $state->incrementUnreadableFiles();
        $state->noteUnreadableFile('/lib/locked.mkv', 'Permission denied', indexed: false);
        $delta = new ScanState([]);
        $delta->incrementUnreadableFiles();
        $delta->noteUnreadableFile('/lib/locked.mkv', 'Permission denied', indexed: false);

        $state->takeInChangesFrom($delta);

        self::assertSame(1, $state->stats()->getUnreadableFiles());
    }

    public function testGoneFoldersAreTakenOnce(): void
    {
        $state = new ScanState([]);
        $state->noteGoneFolder('/lib/Show A');
        $state->noteGoneFolder('/lib/Show A');
        $state->noteGoneFolder('');

        self::assertSame(['/lib/Show A'], $state->takeGoneFolders());
        self::assertSame([], $state->takeGoneFolders());
    }

    /**
     * Files with the same bytes in two title folders both match the one indexed file, which says
     * nothing about where that file's title went, so the file names no folder.
     */
    public function testAnIndexedFileMatchedFromTwoTitleFoldersNamesNeither(): void
    {
        $state = new ScanState([]);
        $state->noteAwayMatch(5, '/new/Film 1');
        $state->noteAwayMatch(5, '/new/Film 1');
        $state->noteAwayMatch(6, '/new/Film 2');
        $state->noteAwayMatch(7, '/new/Film 3');
        $state->noteAwayMatch(7, '/new/Film 9');
        $state->noteAwayMatch(7, '/new/Film 3');

        self::assertSame([5 => '/new/Film 1', 6 => '/new/Film 2'], $state->getAwayMatches());
    }

    public function testEachNotedVideoIsTakenForItsSubtitleTracksOnce(): void
    {
        $state = new ScanState();
        $state->noteVideoForSubtitleTracks(5);
        $state->noteVideoForSubtitleTracks(7);
        $state->noteVideoForSubtitleTracks(9);

        self::assertSame([7], $state->takeSubtitleTrackVideos([3, 7]), 'A chunk takes only the noted videos MediaInfo read in it.');
        self::assertSame([], $state->takeSubtitleTrackVideos([7]));
        self::assertSame([5, 9], $state->takeSubtitleTrackVideos(), 'The force refresh takes every video still noted.');
    }
}
