<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\MediaManager\MediaManagerSyncStats;
use PHPUnit\Framework\TestCase;

final class MediaManagerSyncStatsTest extends TestCase
{
    private MediaManagerSyncStats $stats;

    protected function setUp(): void
    {
        $this->stats = new MediaManagerSyncStats();
    }

    public function testAllCountersStartAtZero(): void
    {
        self::assertSame(0, $this->stats->getUpdated());
        self::assertSame(0, $this->stats->getUnchanged());
        self::assertSame(0, $this->stats->getSkipped());
        self::assertSame(0, $this->stats->getFailed());
        self::assertSame(0, $this->stats->getFilesStale());
    }

    public function testASyncedTitleCountsUpdatedWhenItsRowChanged(): void
    {
        $this->stats->recordSyncedTitle(1, true);
        $this->stats->recordSyncedTitle(2, true);
        $this->stats->recordSyncedTitle(3, false);

        self::assertSame(2, $this->stats->getUpdated());
        self::assertSame(1, $this->stats->getUnchanged());
        self::assertSame([1, 2], $this->stats->getUpdatedTitleIds());
    }

    /** A title whose fields and row held counts updated once one of its files changed. */
    public function testAChangedFileMakesItsTitleUpdated(): void
    {
        $this->stats->recordSyncedTitle(7, false);
        $this->stats->recordSyncedTitle(8, false);
        $this->stats->recordChangedFile(70, 7);
        $this->stats->recordChangedFile(71, 7);

        self::assertSame(1, $this->stats->getUpdated());
        self::assertSame(1, $this->stats->getUnchanged());
        self::assertSame([7], $this->stats->getUpdatedTitleIds());
        self::assertSame([70, 71], $this->stats->changedRows()->fileIds(), 'the files that changed are announced');
        self::assertSame([], $this->stats->changedRows()->titleIds(), 'and not every file of their title');
    }

    /** A file read again with the values it held is matched, and nothing about it is announced. */
    public function testAnUpsertedFileIsNoChange(): void
    {
        $this->stats->recordSyncedTitle(7, false);
        $this->stats->recordUpsertedFile(70);

        self::assertSame(1, $this->stats->getFilesMatched());
        self::assertSame(['titles' => [], 'volumes' => [], 'entries' => [], 'files' => []], $this->stats->changedRows()->toArray());
    }

    public function testATitleWhoseRowChangedIsAnnounced(): void
    {
        $this->stats->recordSyncedTitle(7, true);

        self::assertSame([7], $this->stats->changedRows()->titleIds());
    }

    /** A renamed tag or custom format changes no row that carries it, and each one shows the new name. */
    public function testARenamedTagOrCustomFormatIsCarriedByItsOwnConnectionAlone(): void
    {
        $this->stats->recordRenamedTags(1, [4]);
        $this->stats->recordRenamedCustomFormats(1, [9]);

        self::assertTrue($this->stats->carriesRenamedTag(1, [3, 4]));
        self::assertFalse($this->stats->carriesRenamedTag(1, [3]));
        self::assertFalse($this->stats->carriesRenamedTag(2, [4]));
        self::assertTrue($this->stats->carriesRenamedCustomFormat(1, [9]));
        self::assertFalse($this->stats->carriesRenamedCustomFormat(1, [4]));
        self::assertFalse($this->stats->carriesRenamedCustomFormat(2, [9]));
    }

    /** A file of a title this run did not sync changes neither count. */
    public function testAChangedFileOfATitleOutsideTheRunCountsNothing(): void
    {
        $this->stats->recordSyncedTitle(7, false);
        $this->stats->recordChangedFile(90, 9);
        $this->stats->recordChangedFile(91, 0);

        self::assertSame(0, $this->stats->getUpdated());
        self::assertSame(1, $this->stats->getUnchanged());
        self::assertSame([], $this->stats->getUpdatedTitleIds());
    }

    /** A title recorded twice counts once, and a change on either record makes it updated. */
    public function testATitleRecordedTwiceCountsOnce(): void
    {
        $this->stats->recordSyncedTitle(4, false);
        $this->stats->recordSyncedTitle(4, true);

        self::assertSame(1, $this->stats->getUpdated());
        self::assertSame(0, $this->stats->getUnchanged());
    }

    public function testIncrementSkipped(): void
    {
        $this->stats->incrementSkipped();
        $this->stats->incrementSkipped();
        $this->stats->incrementSkipped();

        self::assertSame(3, $this->stats->getSkipped());
    }

    public function testIncrementFailed(): void
    {
        $this->stats->incrementFailed();

        self::assertSame(1, $this->stats->getFailed());
    }

    /** The line names each failed title with its reason, up to the first ten, and counts the rest. */
    public function testTheFailureLineNamesTheFirstFailedTitlesAndCountsTheRest(): void
    {
        self::assertSame('', $this->stats->failureLine('Sonarr'));

        $this->stats->noteFailure('Show A', 'Sonarr did not answer');
        $this->stats->noteFailure('Show B', 'Sonarr lists no title in this folder');
        self::assertSame(
            'Sonarr could not read 2 titles in this pass: "Show A", because Sonarr did not answer; and "Show B", because Sonarr lists no title in this folder.',
            $this->stats->failureLine('Sonarr'),
        );

        for ($i = 3; $i <= 12; $i++) {
            $this->stats->noteFailure('Show ' . $i, 'Sonarr did not answer');
        }
        $this->stats->incrementFailed();
        $line = $this->stats->failureLine('Sonarr');
        self::assertSame(13, $this->stats->getFailed());
        self::assertStringStartsWith('Sonarr could not read 13 titles in this pass: "Show A", because Sonarr did not answer; "Show B"', $line);
        self::assertStringContainsString('"Show 10", because Sonarr did not answer; and 3 more titles not named here.', $line);
        self::assertStringNotContainsString('Show 11', $line);
    }

    /** A title a connection answered it does not have is counted and named by its connection, and never as failed. */
    public function testATitleAConnectionDoesNotHaveIsNoFailure(): void
    {
        self::assertSame([], $this->stats->notListedLines());
        $this->stats->noteNotListed('Show A', 'Lab Sonarr');
        $this->stats->noteNotListed('Show B', 'Lab Sonarr');
        $this->stats->noteNotListed('Show C', 'Anime Sonarr');

        self::assertSame([0, 3], [$this->stats->getFailed(), $this->stats->unlisted()->total()]);
        self::assertSame(['Lab Sonarr' => 2, 'Anime Sonarr' => 1], $this->stats->unlisted()->byConnection());
        self::assertSame('', $this->stats->failureLine('Sonarr'));
        self::assertSame(['Lab Sonarr does not have 2 titles: "Show A"; and "Show B".', 'Anime Sonarr does not have 1 title: "Show C".'], $this->stats->notListedLines());
        for ($i = 0; $i < 12; $i++) {
            $this->stats->noteNotListed('Film ' . $i, 'Radarr');
        }
        self::assertStringEndsWith('"Film 9"; and 2 more titles not named here.', $this->stats->notListedLines()[2]);
    }

    /**
     * Get Latest from Media Managers records a library as asked about only where every title of it was
     * answered for good, so a title that failed, one not asked about, and one a corrected path mapping
     * may still find each keep the library open for the next plain scan.
     */
    public function testOnlyAPassThatSettledEveryTitleClosesItsLibraries(): void
    {
        self::assertTrue($this->stats->settledEveryTitle());
        $this->stats->noteNotListed('Album', 'Lidarr', leavesLibraryOpen: false);
        self::assertTrue($this->stats->settledEveryTitle(), 'Lidarr finds an album by its track files, so its answer stands.');

        $openers = [
            static fn(MediaManagerSyncStats $stats) => $stats->noteNotListed('Show', 'Sonarr'),
            static fn(MediaManagerSyncStats $stats) => $stats->noteFailure('Show', 'Sonarr did not answer'),
            static fn(MediaManagerSyncStats $stats) => $stats->noteNotAsked(),
        ];
        foreach ($openers as $open) {
            $stats = new MediaManagerSyncStats();
            $open($stats);
            self::assertFalse($stats->settledEveryTitle());
            self::assertFalse(MediaManagerSyncStats::fromSummary($stats->toSummary())->settledEveryTitle());
        }
    }

    public function testStaleFilesAreCountedApartFromMatchedOnes(): void
    {
        $this->stats->incrementFilesFetched();
        $this->stats->incrementFilesFetched();
        $this->stats->incrementFilesStale();
        $this->stats->recordUpsertedFile(5);

        self::assertSame(2, $this->stats->getFilesFetched());
        self::assertSame(1, $this->stats->getFilesStale());
        self::assertSame(1, $this->stats->getFilesMatched());
    }

    /** An album a later candidate artist synced is placed, so it is not counted unplaced. */
    public function testAnUnplacedTitleThatWasSyncedIsNotReported(): void
    {
        $this->stats->recordUnplacedTitle(10);
        $this->stats->recordUnplacedTitle(11);
        $this->stats->recordUnplacedTitle(0);
        $this->stats->recordSyncedTitle(11, false);

        self::assertSame([10], $this->stats->getUnplacedTitleIds());
        self::assertSame([11], $this->stats->getSyncedTitleIds());
    }
}
