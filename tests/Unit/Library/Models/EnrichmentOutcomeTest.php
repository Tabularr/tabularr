<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Models;

use App\Library\Models\EnrichmentOutcome;
use App\MediaManager\UnlistedTitles;
use App\MetadataProvider\MetadataProviderFailure;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

/**
 * One enrichment phase's outcome over a scan, which a lane reports as counts and the
 * sequential path records from its sync stats.
 */
final class EnrichmentOutcomeTest extends TestCase
{
    /** The counts a Sonarr lane reported on the lab guest, job 8: unchanged=1. */
    public function testAMediaManagerLaneCountsUpdatedAndUnchangedAsRefreshed(): void
    {
        $outcome = EnrichmentOutcome::fromLaneCounts(
            ScanPhases::of('sonarr'),
            ['updated' => 2, 'unchanged' => 1, 'skipped' => 4, 'failed' => 3],
        );

        self::assertSame(ScanPhases::of('sonarr'), $outcome->phase);
        self::assertSame(3, $outcome->refreshed);
        self::assertSame(2, $outcome->changed);
        self::assertSame(3, $outcome->failed);
    }

    /** A manager lane with nothing in scope reports only a title count of zero. */
    public function testAnEmptyMediaManagerLaneTouchedNothing(): void
    {
        $outcome = EnrichmentOutcome::fromLaneCounts(ScanPhases::of('radarr'), ['titles' => 0]);

        self::assertFalse($outcome->touchedAnything());
        self::assertSame(0, $outcome->changed);
    }

    /**
     * A provider lane asks a title again in its last round when another source corrected the
     * title, so its answers can outnumber its titles. A title counts once, and one without an ID,
     * one that failed, or one refused as another work is no title it checked.
     */
    public function testAProviderLaneCountsEachTitleItCheckedOnce(): void
    {
        $tmdb = EnrichmentOutcome::fromLaneCounts(
            ScanPhases::of('themoviedb'),
            ['titles' => 134, 'fetched' => 134, 'unchanged' => 2, 'failed' => 0, 'changed' => 1, 'withoutId' => 0, 'refused' => 0],
        );
        self::assertSame(134, $tmdb->refreshed);
        self::assertSame(1, $tmdb->changed);

        $tvdb = EnrichmentOutcome::fromLaneCounts(
            ScanPhases::of('thetvdb'),
            ['titles' => 134, 'fetched' => 22, 'unchanged' => 1, 'failed' => 1, 'changed' => 1, 'withoutId' => 110, 'refused' => 1],
        );
        self::assertSame(22, $tvdb->refreshed);
        self::assertSame(1, $tvdb->failed);
    }

    /** A provider lane that ended early says why, which the closing line of a recheck then names. */
    public function testAProviderLaneThatEndedEarlySaysWhy(): void
    {
        $ended = EnrichmentOutcome::fromLaneCounts(
            ScanPhases::of('themoviedb'),
            ['titles' => 134, 'fetched' => 40, 'unchanged' => 0, 'failed' => 3, 'changed' => 0, 'withoutId' => 0, 'refused' => 0,
                'endedBy' => EnrichmentOutcome::endedByCount(MetadataProviderFailure::RateLimited)],
        );
        self::assertSame(MetadataProviderFailure::RateLimited, $ended->endedBy);

        $whole = EnrichmentOutcome::fromLaneCounts(ScanPhases::of('themoviedb'), ['titles' => 2, 'fetched' => 2, 'endedBy' => 0]);
        self::assertNull($whole->endedBy);
        self::assertSame(MetadataProviderFailure::RateLimited, $whole->plus($ended)->endedBy, 'A pass that ended early marks the phase.');
    }

    /** A media server reports titles and no change count. */
    public function testAMediaServerLaneCountsItsTitles(): void
    {
        $outcome = EnrichmentOutcome::fromLaneCounts(ScanPhases::of('plex'), ['titles' => 12, 'files' => 40]);

        self::assertSame(12, $outcome->refreshed);
        self::assertNull($outcome->changed);
        self::assertSame(0, $outcome->failed);
    }

    public function testPassesOfOnePhaseAddUp(): void
    {
        $sum = (new EnrichmentOutcome(ScanPhases::of('lidarr'), 3, 1, 2))
            ->plus(new EnrichmentOutcome(ScanPhases::of('lidarr'), 5, 0, 1));

        self::assertSame(8, $sum->refreshed);
        self::assertSame(1, $sum->failed);
        self::assertSame(3, $sum->changed);
    }

    public function testAPhaseWithNoChangeCountKeepsNone(): void
    {
        $sum = (new EnrichmentOutcome(ScanPhases::of('plex'), 3))->plus(new EnrichmentOutcome(ScanPhases::of('plex'), 4));

        self::assertSame(7, $sum->refreshed);
        self::assertNull($sum->changed);
    }

    /** The titles each connection does not have travel in a lane's counts under the connection's name, and add up by it. */
    public function testTheTitlesAConnectionDoesNotHaveTravelByItsName(): void
    {
        $outcome = new EnrichmentOutcome(ScanPhases::of('sonarr'), 2, 0, 0, unlisted: (new UnlistedTitles())->add('Attic: Sonarr', 3)->add('Den')->noteNone('Den'));
        $lane = EnrichmentOutcome::fromLaneCounts(ScanPhases::of('sonarr'), ['updated' => 0, 'unchanged' => 2, 'failed' => 0, ...$outcome->unlisted->toCounts()]);

        self::assertEquals($outcome, $lane);
        $sum = $lane->plus(new EnrichmentOutcome(ScanPhases::of('sonarr'), 0, unlisted: (new UnlistedTitles())->add('Attic: Sonarr')->add('Den', 11)));
        self::assertSame(['Attic: Sonarr' => 4, 'Den' => 12], $sum->unlisted->byConnection());
        self::assertSame(['Den' => 12], $sum->unlisted->connectionsWithoutAny());
        self::assertSame(['Attic: Sonarr' => 3, 'Den' => 1], $outcome->unlisted->byConnection(), 'The sum leaves the outcomes it adds as they were.');
        self::assertTrue((new EnrichmentOutcome(ScanPhases::of('sonarr'), 0, unlisted: (new UnlistedTitles())->add('Den')))->touchedAnything());
    }

    public function testAFailureAloneCountsAsTouched(): void
    {
        self::assertTrue((new EnrichmentOutcome(ScanPhases::of('sonarr'), 0, 1, 0))->touchedAnything());
    }
}
