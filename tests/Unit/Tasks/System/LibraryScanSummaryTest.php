<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Library\Models\EnrichmentOutcome;
use App\Library\Models\ScanStats;
use App\MediaManager\UnlistedTitles;
use App\Tasks\System\LibraryScanSummary;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\SystemTaskLines;

/**
 * The one mapping from a scan's stats to its run summary, which the worker's scan task and
 * the CLI's owned-job scan both close with.
 */
final class LibraryScanSummaryTest extends TestCase
{
    public function testMovesAndRelinksEachContributeToChangedRows(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementMoved();
        $stats->incrementRelinked();

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame([2, 2, 2, 0, 0], [$summary->total, $summary->evaluated, $summary->changed, $summary->failed, $summary->skipped]);
    }

    public function testTheTotalCountsFilesOnDiskAndChangedCountsTheMissingRows(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementNewFiles();
        $stats->incrementRenamed();
        $stats->incrementUnownedFiles();
        $stats->addMissing(2);

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame(3, $summary->total);
        self::assertSame(2, $summary->evaluated);
        self::assertSame(4, $summary->changed);
        self::assertSame(1, $summary->skipped);
        self::assertSame(0, $summary->failed);
        self::assertFalse($summary->scopeIncomplete);
        self::assertSame($summary->total, $summary->evaluated + $summary->skipped + $summary->failed);
    }

    /**
     * Two new files, one of them replaced before its media info was read. The re-walk finds
     * the replacement as a new file and the original, which this scan added, as missing. The
     * scan holds two files, so the total counts the replaced file once, but the changed rows
     * count all three rows the scan added and the one it ended, as the database holds them.
     */
    public function testAReplacementIndexedAfterTheWalkCountsTheFileOnceAndEveryRowItWrote(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementNewFiles();
        $stats->incrementNewFiles();
        $rewalk = new ScanStats();
        $rewalk->incrementTotalScanned();
        $rewalk->incrementNewFiles();
        $rewalk->addMissing(1);

        $stats->addChangesFrom($rewalk);
        $summary = LibraryScanSummary::fromStats($stats);
        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame([2, 4], [$summary->total, $summary->changed]);
    }

    /**
     * A repeat scan whose file is replaced before its media info was read holds the same
     * number of files, and reports the old row missing as a replacement between scans does.
     */
    public function testAReplacementOfAFileHeldBeforeTheScanIsAddedAndMissing(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementTotalScanned();
        $stats->incrementFastPathHits();
        $stats->incrementFastPathHits();
        $rewalk = new ScanStats();
        $rewalk->incrementTotalScanned();
        $rewalk->incrementNewFiles();
        $rewalk->addMissing(1);

        $stats->addChangesFrom($rewalk);
        $summary = LibraryScanSummary::fromStats($stats);
        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame([2, 2, 2], [$stats->getTotalScanned(), $summary->total, $summary->changed]);
    }

    public function testAnUnownedFileCountsOnlyAsSkipped(): void
    {
        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $stats->incrementUnownedFiles();

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame([1, 0, 1, 0, 0], [$summary->total, $summary->evaluated, $summary->skipped, $summary->failed, $summary->changed]);
        self::assertSame($summary->total, $summary->evaluated + $summary->skipped + $summary->failed);
    }

    /** A folder the walk could not enter means the scan saw less than its scope. */
    public function testAnUnreadableDirectoryMarksTheScopeIncomplete(): void
    {
        $stats = new ScanStats();
        $stats->recordUnreadableDirectories(['/media/tv/Locked']);

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertTrue($summary->scopeIncomplete);
        self::assertNotNull($summary->closingSentence);
    }

    /**
     * A force-Servarr run walks no files, so its total is zero. The job closes on what the
     * Sonarr pass refreshed rather than on "no files were found in the selected location".
     */
    public function testARunThatWalkedNoFilesClosesOnWhatItRefreshed(): void
    {
        $stats = new ScanStats();
        $stats->recordEnrichmentOnly();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 1, 0, 0));

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame([1, 1, 0, 0], [$summary->total, $summary->evaluated, $summary->changed, $summary->failed]);
        self::assertSame('1 title refreshed from Sonarr, none changed.', $summary->terminalMessage());
    }

    /**
     * The job row of an Get Latest from Media Managers carries the counts its closing line states,
     * where it read 0 and 0 under "1 title refreshed from Sonarr, 1 changed".
     */
    public function testARunThatWalkedNoFilesRecordsTheCountsItsClosingLineStates(): void
    {
        $stats = new ScanStats();
        $stats->recordEnrichmentOnly();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 1, 0, 1));

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame('1 title refreshed from Sonarr, 1 changed.', $summary->terminalMessage());
        self::assertSame([1, 1, 1, 0, 0], [$summary->total, $summary->evaluated, $summary->changed, $summary->failed, $summary->skipped]);
        self::assertSame('completed', $summary->terminalStatus());
    }

    /** Titles a phase could not refresh are the run's failures, and each phase adds its own. */
    public function testEveryEnrichmentPhaseAddsToTheCountsAndItsFailuresFail(): void
    {
        $stats = new ScanStats();
        $stats->recordEnrichmentOnly();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 4, 2, 3));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('plex'), 5));

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame([11, 11, 3, 2], [$summary->total, $summary->evaluated, $summary->changed, $summary->failed]);
        self::assertSame('completed_with_errors', $summary->terminalStatus());
        self::assertStringContainsString('4 titles refreshed from Sonarr, 3 changed, 2 could not be refreshed', $summary->terminalMessage());
    }

    /**
     * A title Sonarr answered it does not have is checked and no failure, so the run finishes
     * normally, where one such series ended every run with errors.
     */
    public function testATitleAMediaManagerDoesNotHaveIsNoFailure(): void
    {
        $stats = new ScanStats();
        $stats->recordEnrichmentOnly();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 8, 0, 0, unlisted: (new UnlistedTitles())->add('Sonarr')));

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame([9, 9, 0, 0], [$summary->total, $summary->evaluated, $summary->changed, $summary->failed]);
        self::assertSame('completed', $summary->terminalStatus());
        self::assertFalse($summary->scopeIncomplete);
        self::assertSame('8 titles refreshed from Sonarr, none changed; 1 title is not in Sonarr.', $summary->terminalMessage());
    }

    /**
     * A wrong path mapping has Sonarr answer that it has none of a library's titles. No title failed,
     * so the run completes, and it closes at warning level, which keeps its sentence on the run's row.
     */
    public function testAConnectionThatHasNoneOfItsTitlesClosesTheRunAtWarningLevel(): void
    {
        $stats = new ScanStats();
        $stats->recordEnrichmentOnly();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('sonarr'), 0, 0, 0, unlisted: (new UnlistedTitles())->add('Sonarr', 12)->noteNone('Sonarr')));

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertSame(['completed', 0, true], [$summary->terminalStatus(), $summary->failed, $summary->scopeIncomplete]);
        self::assertSame(12, $summary->total);
        self::assertStringContainsString('Sonarr has none of the 12 titles Tabularr asked it about', $summary->terminalMessage());
    }

    /**
     * A media server read whose page went unanswered keeps the rows that page held and reads the
     * library again next run, so the run says so and closes at warning level, where it said
     * "286 titles refreshed from Plex." with a green status, as Get Latest from Plex
     * did on lab guest 1250 on 2026-12-13 when Plex failed the read of which albums carry a label.
     */
    public function testAMediaServerPageThatWasNotReadMakesTheRunSaySoAtWarningLevel(): void
    {
        $stats = new ScanStats();
        $stats->recordEnrichmentOnly();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('plex'), 286, unreadPages: 1));

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertTrue($summary->scopeIncomplete);
        self::assertSame(0, $summary->failed);
        self::assertSame(
            '286 titles refreshed from Plex, but 1 page that Plex was asked for could not be read, so the next run reads its library again.',
            $summary->terminalMessage(),
        );
    }

    /** A scan that walks files says it too, and two passes of one source add their pages. */
    public function testAScanThatWalkedFilesSaysHowManyPagesASourceLeftUnread(): void
    {
        $stats = new ScanStats();
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('jellyfin'), 10, unreadPages: 1));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('jellyfin'), 5, unreadPages: 2));
        $stats->addEnrichmentOutcome(new EnrichmentOutcome(ScanPhases::of('plex'), 5));

        $summary = LibraryScanSummary::fromStats($stats);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);

        self::assertTrue($summary->scopeIncomplete);
        self::assertStringContainsString('3 pages that Jellyfin was asked for could not be read, so the next run reads their libraries again.', (string) $summary->closingSentence);
        self::assertStringNotContainsString('Plex', (string) $summary->closingSentence);
    }

    /**
     * A first scan finds every file new, so its bar reads what it added rather than what it
     * changed, a scan that finds new files and other changes reads both, and a scan that finds no
     * new file reads as one that only changed files.
     */
    public function testNewFilesAreCountedApartAsAdded(): void
    {
        $first = self::scanned(3, new: 3);
        $both = self::scanned(5, new: 2, renamed: 1, missing: 1);
        $none = self::scanned(5, renamed: 1);

        $summary = LibraryScanSummary::fromStats($first);

        SystemTaskLines::assertLeavesTheCountToTheBar($summary);
        self::assertSame([3, 3, 3], [$summary->total, $summary->changed, $summary->matched]);
        self::assertSame('3 files added.', $summary->closingSentence);
        self::assertSame('2 of 5 files added; 2 changed.', LibraryScanSummary::fromStats($both)->closingSentence);
        self::assertSame(2, LibraryScanSummary::fromStats($both)->matched);
        self::assertSame('1 of 5 files changed.', LibraryScanSummary::fromStats($none)->closingSentence);
        self::assertSame(0, LibraryScanSummary::fromStats($none)->matched);
    }

    private static function scanned(int $files, int $new = 0, int $renamed = 0, int $missing = 0): ScanStats
    {
        $stats = new ScanStats();
        for ($i = 0; $i < $files; $i++) {
            $stats->incrementTotalScanned();
        }
        for ($i = 0; $i < $new; $i++) {
            $stats->incrementNewFiles();
        }
        for ($i = 0; $i < $renamed; $i++) {
            $stats->incrementRenamed();
        }
        if ($missing > 0) {
            $stats->addMissing($missing);
        }

        return $stats;
    }
}
