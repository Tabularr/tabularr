<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\MediaServer\Support\MediaServerSyncStats;
use PHPUnit\Framework\TestCase;

/**
 * MediaServerSyncStats is a plain per-run counter accumulator. These tests pin each
 * counter's increment/add/set semantics and that the counters are independent
 * (an increment to one never bleeds into another). The failure mode a copy-paste
 * getter/field mix-up would introduce.
 */
final class MediaServerSyncStatsTest extends TestCase
{
    public function testAllCountersStartAtZero(): void
    {
        $stats = new MediaServerSyncStats();

        self::assertSame(0, $stats->getTitles());
        self::assertSame(0, $stats->getGroups());
        self::assertSame(0, $stats->getMembers());
        self::assertSame(0, $stats->getFiles());
        self::assertSame(0, $stats->getUnmatchedFiles());
        self::assertSame(0, $stats->getFilesOutsidePaths());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(0, $stats->getPeopleLinks());
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSectionsSkipped());
        self::assertSame(0, $stats->getSectionsFresh());
    }

    public function testEachIncrementCounterCountsOnePerCall(): void
    {
        $stats = new MediaServerSyncStats();

        $stats->incrementTitles();
        $stats->incrementTitles();
        $stats->incrementGroups();
        $stats->incrementMembers();
        $stats->incrementMembers();
        $stats->incrementMembers();
        $stats->incrementFiles();
        $stats->incrementUnmatchedFiles();
        $stats->incrementFilesOutsidePaths();
        $stats->incrementPagesFailed();
        $stats->incrementSectionsSkipped();
        $stats->incrementSectionsFresh();

        self::assertSame(2, $stats->getTitles());
        self::assertSame(1, $stats->getGroups());
        self::assertSame(3, $stats->getMembers());
        self::assertSame(1, $stats->getFiles());
        self::assertSame(1, $stats->getUnmatchedFiles());
        self::assertSame(1, $stats->getFilesOutsidePaths());
        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(1, $stats->getSectionsSkipped());
        self::assertSame(1, $stats->getSectionsFresh());
    }

    public function testSetSweptReplacesRatherThanAccumulates(): void
    {
        $stats = new MediaServerSyncStats();

        $stats->setSwept(5);
        self::assertSame(5, $stats->getSwept());

        // setSwept is a setter, not an accumulator. The second call replaces.
        $stats->setSwept(2);
        self::assertSame(2, $stats->getSwept());
    }

    public function testAddPeopleLinksAccumulatesTheGivenCount(): void
    {
        $stats = new MediaServerSyncStats();

        $stats->addPeopleLinks(3);
        $stats->addPeopleLinks(4);

        self::assertSame(7, $stats->getPeopleLinks());
    }

    /**
     * The split dispatch runs a targeted pass and a narrowed walk against one connection
     * and must report a single summary, so every counter has to fold. A field missed
     * here reads as work that silently did not happen.
     */
    public function testAbsorbFoldsEveryCounterAndUnionsTheMergeScope(): void
    {
        $a = new MediaServerSyncStats();
        $a->incrementTitles();
        $a->incrementGroups();
        $a->incrementMembers();
        $a->incrementFiles();
        $a->incrementUnmatchedFiles();
        $a->incrementFilesOutsidePaths();
        $a->incrementPagesFailed();
        $a->incrementListingsMoved();
        $a->incrementSectionsSkipped();
        $a->incrementSectionsFresh();
        $a->incrementSectionsOutOfScope();
        $a->incrementTitlesEnriched();
        $a->incrementEntriesEnriched();
        $a->incrementFilesEnriched();
        $a->addPeopleLinks(2);
        $a->setSwept(3);
        $a->recordTouchedTitle(10);
        $a->recordTouchedTitle(11);

        $b = new MediaServerSyncStats();
        $b->incrementTitles();
        $b->incrementGroups();
        $b->incrementMembers();
        $b->incrementFiles();
        $b->incrementUnmatchedFiles();
        $b->incrementFilesOutsidePaths();
        $b->incrementPagesFailed();
        $b->incrementSectionsSkipped();
        $b->incrementSectionsFresh();
        $b->incrementSectionsOutOfScope();
        $b->incrementTitlesEnriched();
        $b->incrementEntriesEnriched();
        $b->incrementFilesEnriched();
        $b->addPeopleLinks(5);
        $b->setSwept(4);
        // 11 overlaps. The merge scope is a set, so it must not double-count.
        $b->recordTouchedTitle(11);
        $b->recordTouchedTitle(12);

        $a->absorb($b);

        self::assertSame(2, $a->getTitles());
        self::assertSame(2, $a->getGroups());
        self::assertSame(2, $a->getMembers());
        self::assertSame(2, $a->getFiles());
        self::assertSame(2, $a->getUnmatchedFiles());
        self::assertSame(2, $a->getFilesOutsidePaths());
        self::assertSame(2, $a->getPagesFailed());
        self::assertSame(1, $a->getListingsMoved(), 'A moved listing is folded in apart from the failed pages.');
        self::assertSame(2, $a->getSectionsSkipped());
        self::assertSame(2, $a->getSectionsFresh());
        self::assertSame(2, $a->getSectionsOutOfScope());
        self::assertSame(2, $a->getTitlesEnriched());
        self::assertSame(2, $a->getEntriesEnriched());
        self::assertSame(2, $a->getFilesEnriched());
        self::assertSame(7, $a->getPeopleLinks());
        // The two passes sweep disjoint domains (by title id / by library), so their
        // deletions add up rather than one superseding the other.
        self::assertSame(7, $a->getSwept());

        $touched = $a->getTouchedTitleIds();
        sort($touched);
        self::assertSame([10, 11, 12], $touched);
    }

    /**
     * A gone title keeps the server's ids that were gone, because a title can hold two items
     * of one server, in two libraries, and only the gone one's row may be removed. An absorb
     * carries them.
     */
    public function testAGoneTitleKeepsTheIdsTheServerNoLongerHolds(): void
    {
        $a = new MediaServerSyncStats();
        $a->recordGoneTitle(5, '146');
        $b = new MediaServerSyncStats();
        $b->recordGoneTitle(5, '147');
        $b->recordGoneTitle(6, '87');
        $b->recordGoneTitle(0, '1');

        $a->absorb($b);

        self::assertSame([5, 6], $a->getGoneTitleIds());
        self::assertSame([5 => ['146', '147'], 6 => ['87']], $a->getGoneRemoteIds());
    }

    /** Absorbing must not mutate the source. */
    public function testAbsorbLeavesTheAbsorbedStatsUntouched(): void
    {
        $a = new MediaServerSyncStats();
        $a->incrementTitles();
        $b = new MediaServerSyncStats();
        $b->incrementTitles();

        $a->absorb($b);

        self::assertSame(1, $b->getTitles());
    }

    public function testCountersAreIndependent(): void
    {
        // Bump exactly one counter and prove none of the others moved. Guards
        // against a getter returning the wrong backing field.
        $stats = new MediaServerSyncStats();

        $stats->incrementTitles();

        self::assertSame(1, $stats->getTitles());
        self::assertSame(0, $stats->getGroups());
        self::assertSame(0, $stats->getMembers());
        self::assertSame(0, $stats->getFiles());
        self::assertSame(0, $stats->getUnmatchedFiles());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(0, $stats->getPeopleLinks());
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSectionsSkipped());
        self::assertSame(0, $stats->getSectionsFresh());
    }

    /**
     * The folders of the libraries whose read failed travel with the stats through an absorb, and
     * a failed page no walk placed in a library names no folder, so it keeps every library open.
     */
    public function testFailedPagesNameTheFoldersOfTheirLibraries(): void
    {
        $stats = new MediaServerSyncStats();
        self::assertSame([], $stats->failedFolders(), 'nothing failed');
        $stats->incrementPagesFailed();
        $stats->placeFailedPages(1, ['/media/Music']);
        $walk = new MediaServerSyncStats();
        $walk->incrementPagesFailed();
        $walk->incrementPagesFailed();
        $walk->placeFailedPages(2, ['/media/Music', '/media/Audiobooks']);
        $stats->absorb($walk);
        self::assertSame(['/media/Music', '/media/Audiobooks'], $stats->failedFolders());

        $stats->placeFailedPages(0, ['/media/Movies']);
        $stats->incrementPagesFailed();
        $stats->placeFailedPages(1, []);
        self::assertNull($stats->failedFolders(), 'a failed page with no library');
    }

    /**
     * The titles whose tags a run read are a set apart from the merge scope, which an absorb and
     * a lane's summary carry, because the tag sync records a read of them alone.
     */
    public function testTheTitlesWhoseTagsARunReadSurviveAnAbsorbAndASummary(): void
    {
        $a = new MediaServerSyncStats();
        $a->recordTouchedTitle(1);
        $a->recordTagsRead(1);
        $a->recordTouchedTitle(2);
        $b = new MediaServerSyncStats();
        $b->recordTagsRead(3);
        $b->recordTagsRead(0);
        $a->absorb($b);

        self::assertSame([1, 3], $a->getTagsReadTitleIds());
        self::assertSame([1, 3], MediaServerSyncStats::fromSummary($a->toSummary())->getTagsReadTitleIds());
        self::assertSame([1, 2], MediaServerSyncStats::fromSummary($a->toSummary())->getTouchedTitleIds());
    }

    /** An unresolved identifier cannot enter the canonical merge scope. */
    public function testMergeScopeRejectsUnresolvedIdsAndDeduplicatesTitles(): void
    {
        $stats = new MediaServerSyncStats();
        foreach ([0, -1, 1, 1, 2] as $id) {
            $stats->recordTouchedTitle($id);
        }
        self::assertSame([1, 2], $stats->getTouchedTitleIds());
    }
}
