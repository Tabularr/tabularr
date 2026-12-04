<?php

declare(strict_types=1);

namespace Tests\Unit\Library\ValueObjects;

use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

/**
 * The phase signature of each scan type, and the percent arithmetic derived from it.
 *
 * The bug this replaced: percent was hard-coded as "reconcile occupies 20-95%",
 * so a scan whose gates skip reconcile entirely (Force Update Media Managers / Plex)
 * had nothing that could ever move its bar. The cases below pin the property
 * that fixes it. Every plan spends the full band on the phases it runs.
 */
final class ScanPlanTest extends TestCase
{
    /**
     * Every provider a scan can enrich from, spelled out.
     *
     * These cases are about what the GATES imply, so they hand `fromGates()` a fully
     * connected install and vary only the gates. Naming the list is the point: the
     * argument used to be omittable and "omitted" silently meant exactly this list, so a
     * plan built by a caller who had simply forgotten it was indistinguishable from one
     * built by a caller who really did have all six.
     *
     * @var list<string>
     */
    private const array ALL_PROVIDERS = ['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby'];

    /**
     * @param list<ScanPhase> $expected
     */
    #[DataProvider('gatePresets')]
    public function testPhaseSignatureMatchesTheGates(string $preset, array $expected): void
    {
        $plan = ScanPlan::fromGates(ScanGates::fromString($preset), self::ALL_PROVIDERS);

        self::assertSame($expected, $plan->phases);
    }

    /** @return iterable<string, array{0: string, 1: list<ScanPhase>}> */
    public static function gatePresets(): iterable
    {
        $full = [ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('sonarr'), ScanPhases::of('lidarr'), ScanPhases::of('plex'), ScanPhases::of('jellyfin'), ScanPhases::of('emby'), ScanPhase::unlisted(), ScanPhase::merge()];
        yield 'plain scan runs every provider phase' => ['scan', $full];
        yield 'scan and update runs every provider phase (force variants)' => ['scan-and-update', $full];
        yield 'deep scan and update runs the same phases with deeper server behavior' => ['deep-scan-and-update', $full];
        yield 'force mediainfo is media info and the merge' => [
            'force-populate-mediainfo',
            [ScanPhase::mediaInfo(), ScanPhase::merge()],
        ];
        yield 'force media managers runs one phase per manager' => [
            'force-populate-servarr',
            [ScanPhases::of('radarr'), ScanPhases::of('sonarr'), ScanPhases::of('lidarr'), ScanPhase::merge()],
        ];
        yield 'force plex is Plex and the merge' => [
            'force-populate-plex',
            [ScanPhases::of('plex'), ScanPhase::merge()],
        ];
        yield 'force jellyfin is Jellyfin and the merge' => [
            'force-populate-jellyfin',
            [ScanPhases::of('jellyfin'), ScanPhase::merge()],
        ];
        yield 'force emby is Emby and the merge' => [
            'force-populate-emby',
            [ScanPhases::of('emby'), ScanPhase::merge()],
        ];
        yield 'force all skips file discovery' => [
            'force-populate-all',
            [ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('sonarr'), ScanPhases::of('lidarr'), ScanPhases::of('plex'), ScanPhases::of('jellyfin'), ScanPhases::of('emby'), ScanPhase::merge()],
        ];
    }

    /**
     * The regression this whole model exists for: a Servarr-only run must own the
     * band. Under the old fixed bands it sat at the opening percent for its whole
     * duration because only the reconcile walk could advance anything. It owns all of it
     * but the merge's sliver.
     */
    public function testAScanThatWalksTheFilesSpendsItsBarByTime(): void
    {
        self::assertTrue(ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS)->spendsByTime);
        self::assertTrue(ScanPlan::fromGates(ScanGates::scanAndUpdate(), self::ALL_PROVIDERS)->spendsByTime);
        self::assertTrue(ScanPlan::fromGates(ScanGates::deepScanAndUpdate(), self::ALL_PROVIDERS)->spendsByTime);
        self::assertFalse(ScanPlan::fromGates(ScanGates::forcePopulateMediaInfo(), self::ALL_PROVIDERS)->spendsByTime);
        self::assertFalse(ScanPlan::fromGates(ScanGates::forcePopulateServarr(), self::ALL_PROVIDERS)->spendsByTime);
    }

    /**
     * Scan & Update and a deep scan force every media manager and media server pass, and a plain
     * scan none. A provider's pass fetches only the titles due, whatever its kind counts.
     */
    public function testAForcedPassIsKnownByItsPhase(): void
    {
        $types = [...self::ALL_PROVIDERS, 'themoviedb', 'thetvdb'];
        $update = ScanPlan::fromGates(ScanGates::scanAndUpdate(), $types);
        $deep = ScanPlan::fromGates(ScanGates::deepScanAndUpdate(), $types);
        $plain = ScanPlan::fromGates(ScanGates::scan(), $types);

        foreach (['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby'] as $type) {
            self::assertTrue($update->forces(ScanPhases::of($type)), $type . ' in Scan & Update');
            self::assertTrue($deep->forces(ScanPhases::of($type)), $type . ' in a deep scan');
            self::assertFalse($plain->forces(ScanPhases::of($type)), $type . ' in a plain scan');
        }
        self::assertFalse($update->forces(ScanPhases::of('themoviedb')));
        self::assertFalse($update->forces(ScanPhase::mediaInfo()));
        self::assertFalse($plain->forcesAny());
        self::assertTrue($update->without([ScanPhases::of('plex')])->forces(ScanPhases::of('sonarr')));
        self::assertFalse($update->without([ScanPhases::of('plex')])->forces(ScanPhases::of('plex')));
    }

    public function testATimeShareHoldsAt99UntilTheScanEnds(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);

        self::assertSame(0, $plan->percentForTimeShare(-0.2, false));
        self::assertSame(42, $plan->percentForTimeShare(0.4249, false));
        self::assertSame(99, $plan->percentForTimeShare(0.999, false));
        self::assertSame(99, $plan->percentForTimeShare(1.5, false));
        self::assertSame(100, $plan->percentForTimeShare(0.6, true));
    }

    /** Each step after the furthest one begun keeps a point of the bar, and the last step keeps none. */
    public function testEachStepStillToComeKeepsAPointOfATimeShare(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);
        $count = $plan->phaseCount();

        self::assertEqualsWithDelta((99 - ($count - 1)) / 100, $plan->timeShareCeiling(0), 1e-9, 'Before any step, every step but the first keeps its point.');
        self::assertEqualsWithDelta((99 - ($count - 1)) / 100, $plan->timeShareCeiling(1), 1e-9);
        self::assertEqualsWithDelta(0.94, $plan->timeShareCeiling($count - 5), 1e-9);
        self::assertEqualsWithDelta(0.99, $plan->timeShareCeiling($count), 1e-9);
        self::assertEqualsWithDelta(0.99, $plan->timeShareCeiling($count + 3), 1e-9);
    }

    /** A plan without a phase is the plan its gates give an install without that provider. */
    public function testAPlanWithoutAManagerIsThePlanOfAnInstallWithoutIt(): void
    {
        foreach ([ScanGates::scan(), ScanGates::scanAndUpdate()] as $gates) {
            $without = ScanPlan::fromGates($gates, self::ALL_PROVIDERS)->without([ScanPhases::of('lidarr'), ScanPhases::of('sonarr')]);
            $installed = ScanPlan::fromGates($gates, array_values(array_diff(self::ALL_PROVIDERS, ['lidarr', 'sonarr'])));

            self::assertSame($installed->phases, $without->phases);
            self::assertSame($installed->spendsByTime, $without->spendsByTime);
            foreach ($installed->phases as $phase) {
                self::assertSame($installed->endPercentOf($phase), $without->endPercentOf($phase), $phase->value);
            }
        }
    }

    /** The unlisted check follows a media manager or server, so it goes with the last of them. */
    public function testAPlanWithoutEveryLaneDropsTheUnlistedCheck(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), ['radarr'])->without([ScanPhases::of('radarr')]);

        self::assertFalse($plan->includes(ScanPhase::unlisted()));
        self::assertTrue($plan->includes(ScanPhase::merge()));
    }

    public function testSinglePhasePlanSpendsTheWholeBandOnThatPhase(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::forcePopulateServarr(), ['radarr']);
        $radarr = ScanPhases::of('radarr');

        self::assertSame([$radarr, ScanPhase::merge()], $plan->phases);
        self::assertSame(
            [0, 49, 98],
            [$plan->percentFor($radarr, 0, 100), $plan->percentFor($radarr, 50, 100), $plan->endPercentOf($radarr)],
        );
    }

    /**
     * Each tail phase takes the same percent of the band whatever the rest of the plan
     * weighs. As a weight beside a lone Radarr's, the merge took 29% of the bar.
     */
    public function testAWalkAndAForcedReadPlanNfoOnlyWhileAPathReadsIt(): void
    {
        $planned = static fn(ScanGates $gates, bool $readsNfo): bool => ScanPlan::fromGates($gates, [], $readsNfo)->includes(ScanPhase::nfo());

        self::assertTrue($planned(ScanGates::scan(), true));
        self::assertTrue($planned(ScanGates::scanAndUpdate(), true));
        self::assertTrue($planned(ScanGates::forceReadNfo(), true));
        self::assertFalse($planned(ScanGates::forcePopulateServarr(), true));
        self::assertFalse($planned(ScanGates::scan(), false));
        self::assertFalse($planned(ScanGates::forceReadNfo(), false));
        self::assertSame(
            [ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::nfo(), ScanPhase::mediaInfo(), ScanPhase::merge()],
            ScanPlan::fromGates(ScanGates::scan(), [], true)->phases,
        );
    }

    public function testTheTailPhasesTakeTheSameSliverInEveryShape(): void
    {
        $span = static fn(ScanPlan $plan, ScanPhase $phase): int => $plan->endPercentOf($phase) - $plan->startPercentOf($phase);
        $scan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);
        $managerOnly = ScanPlan::fromGates(ScanGates::forcePopulateServarr(), ['radarr']);

        self::assertSame(
            [ScanPlan::COMPANIONS_PERCENT, ScanPlan::UNLISTED_PERCENT, ScanPlan::MERGE_PERCENT, ScanPlan::MERGE_PERCENT],
            [$span($scan, ScanPhase::companions()), $span($scan, ScanPhase::unlisted()), $span($scan, ScanPhase::merge()), $span($managerOnly, ScanPhase::merge())],
        );
    }

    /** The unlisted-file check walks the files a reconcile changed, so it needs one. */
    public function testTheUnlistedCheckFollowsOnlyAReconcile(): void
    {
        self::assertSame(
            [true, false],
            [
                ScanPlan::fromGates(ScanGates::scan(), ['sonarr'])->includes(ScanPhase::unlisted()),
                ScanPlan::fromGates(ScanGates::forcePopulateServarr(), ['sonarr'])->includes(ScanPhase::unlisted()),
            ],
        );
    }

    public function testPhasesDivideTheBandInWeightOrderWithoutOverlap(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);

        // Each phase's end is the next phase's start. No gap, no rewind.
        self::assertSame($plan->endPercentOf(ScanPhase::reconcile()), $plan->startPercentOf(ScanPhase::companions()));
        self::assertSame($plan->endPercentOf(ScanPhase::companions()), $plan->startPercentOf(ScanPhase::mediaInfo()));
        self::assertSame($plan->endPercentOf(ScanPhase::mediaInfo()), $plan->startPercentOf(ScanPhases::of('radarr')));
        self::assertSame($plan->endPercentOf(ScanPhases::of('radarr')), $plan->startPercentOf(ScanPhases::of('sonarr')));
        self::assertSame($plan->endPercentOf(ScanPhases::of('sonarr')), $plan->startPercentOf(ScanPhases::of('lidarr')));
        self::assertSame($plan->endPercentOf(ScanPhases::of('lidarr')), $plan->startPercentOf(ScanPhases::of('plex')));
        self::assertSame($plan->endPercentOf(ScanPhases::of('plex')), $plan->startPercentOf(ScanPhases::of('jellyfin')));
        self::assertSame($plan->endPercentOf(ScanPhases::of('jellyfin')), $plan->startPercentOf(ScanPhases::of('emby')));
        self::assertSame($plan->endPercentOf(ScanPhases::of('emby')), $plan->startPercentOf(ScanPhase::unlisted()));
        self::assertSame($plan->endPercentOf(ScanPhase::unlisted()), $plan->startPercentOf(ScanPhase::merge()));

        self::assertSame(0, $plan->startPercentOf(ScanPhase::reconcile()));
        self::assertSame(100, $plan->endPercentOf(ScanPhase::merge()));
    }

    public function testPercentIsMonotonicAcrossAWholeScan(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);

        $seen = [];
        foreach ($plan->phases as $phase) {
            foreach ([0, 25, 50, 75, 100] as $done) {
                $seen[] = $plan->percentFor($phase, $done, 100);
            }
        }

        $sorted = $seen;
        sort($sorted);
        self::assertSame($sorted, $seen, 'Progress must never move backwards between or within phases.');
    }

    /**
     * A phase whose size is not yet known contributes nothing beyond its own start
     * boundary. The bar holds honestly rather than inventing movement.
     */
    public function testUnknownPhaseSizeHoldsAtTheStartBoundary(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);

        self::assertSame(
            $plan->startPercentOf(ScanPhases::of('radarr')),
            $plan->percentFor(ScanPhases::of('radarr'), 400, 0),
        );
    }

    /** 100 belongs to the task's terminal event; a mid-plan phase may never claim it. */
    public function testOnlyTheFinalPhaseCompletionMayReachOneHundred(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);

        self::assertLessThan(100, $plan->percentFor(ScanPhase::mediaInfo(), 100, 100));
        self::assertLessThan(100, $plan->percentFor(ScanPhases::of('emby'), 100, 100));
        self::assertSame(100, $plan->percentFor(ScanPhase::merge(), 100, 100));
    }

    public function testPhaseOutsideThePlanReportsZeroRatherThanGuessing(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::forcePopulateServarr(), self::ALL_PROVIDERS);

        self::assertFalse($plan->includes(ScanPhase::reconcile()));
        self::assertSame(0, $plan->percentFor(ScanPhase::reconcile(), 50, 100));
    }

    public function testEmptyGatesProduceAnEmptyPlan(): void
    {
        $plan = ScanPlan::fromGates(new ScanGates(), self::ALL_PROVIDERS);

        self::assertTrue($plan->isEmpty());
        self::assertSame(0, $plan->phaseCount());
        self::assertSame(0, $plan->percentFor(ScanPhase::reconcile(), 1, 1));
    }

    public function testPositionIsOneBasedWithinThePlanOnly(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::forcePopulateAll(), self::ALL_PROVIDERS);

        self::assertSame(1, $plan->positionOf(ScanPhase::mediaInfo()));
        self::assertSame(2, $plan->positionOf(ScanPhases::of('radarr')));
        self::assertSame(5, $plan->positionOf(ScanPhases::of('plex')));
        self::assertSame(7, $plan->positionOf(ScanPhases::of('emby')));
        self::assertSame(0, $plan->positionOf(ScanPhase::reconcile()));
    }

    public function testDisconnectedProvidersAreAbsentAndRemainingWeightsRenormalize(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scanAndUpdate(), ['sonarr', 'jellyfin']);

        self::assertSame(
            [ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhases::of('sonarr'), ScanPhases::of('jellyfin'), ScanPhase::unlisted(), ScanPhase::merge()],
            $plan->phases,
        );
        self::assertFalse($plan->includes(ScanPhases::of('plex')));
        self::assertFalse($plan->includes(ScanPhases::of('emby')));
        self::assertSame(100, $plan->endPercentOf(ScanPhase::merge()));
    }

    /** Each media manager with a usable connection gets its own row, and no other does. */
    public function testAnInstallWithSonarrAndRadarrAndNoLidarrPlansTwoManagerPhases(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), ['sonarr', 'radarr', 'plex']);

        self::assertSame(
            [ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('sonarr'), ScanPhases::of('plex'), ScanPhase::unlisted(), ScanPhase::merge()],
            $plan->phases,
        );
        self::assertFalse($plan->includes(ScanPhases::of('lidarr')));
    }

    /**
     * The managers' share of a Scan & Update splits by their measured durations on the
     * production library: Sonarr 18, Radarr 38 and Lidarr 56 minutes.
     */
    public function testTheManagersShareSplitsByTheirMeasuredDurations(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scanAndUpdate(), self::ALL_PROVIDERS);
        $span = static fn(ScanPhase $phase): int => $plan->endPercentOf($phase) - $plan->startPercentOf($phase);

        self::assertLessThan($span(ScanPhases::of('radarr')), $span(ScanPhases::of('sonarr')));
        self::assertLessThan($span(ScanPhases::of('lidarr')), $span(ScanPhases::of('radarr')));
        self::assertGreaterThanOrEqual(3 * $span(ScanPhases::of('sonarr')), $span(ScanPhases::of('lidarr')));
    }

    public function testFullUpdateCalibrationGivesTheMeasuredLongPhasesMostOfTheBand(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scanAndUpdate(), self::ALL_PROVIDERS);

        // Reconcile, the companion pass's sliver and media info come first.
        self::assertLessThanOrEqual(5, $plan->startPercentOf(ScanPhases::of('radarr')));
        self::assertGreaterThanOrEqual(65, $plan->endPercentOf(ScanPhases::of('lidarr')));
        self::assertGreaterThanOrEqual(20, $plan->endPercentOf(ScanPhases::of('plex')) - $plan->startPercentOf(ScanPhases::of('plex')));
    }

    /**
     * A plain scan is calibrated on the time production's first scan took: reconcile 5 h 20 min,
     * media info 7 h 45 min and wave 2 about 1 h 40 min. Reconcile ends near a third of the bar,
     * and media info with the satellite lanes, which share one band by time, holds the rest
     * before the tail.
     */
    public function testPlainScanCalibrationFollowsTheFirstScansTime(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);
        $span = static fn(ScanPhase $phase): int => $plan->endPercentOf($phase) - $plan->startPercentOf($phase);

        self::assertGreaterThanOrEqual(30, $plan->endPercentOf(ScanPhase::reconcile()));
        self::assertLessThanOrEqual(40, $plan->endPercentOf(ScanPhase::reconcile()));
        self::assertGreaterThan($span(ScanPhase::reconcile()), $span(ScanPhase::mediaInfo()));
        self::assertGreaterThanOrEqual(
            55,
            $plan->endPercentOf(ScanPhases::of('emby')) - $plan->startPercentOf(ScanPhase::mediaInfo()),
            'Media info and the satellite lanes are most of a first scan.',
        );
    }

    public function testDeepScanCalibrationReservesTheBandForTheFamilyWalks(): void
    {
        // Deep scan matches BOTH the full-walk and the scan-and-update calibration
        // guards; the full-walk one must win (branch order is load-bearing), or the
        // dominant unconditional Jellyfin/Emby walks get squeezed into ~12%.
        $plan = ScanPlan::fromGates(ScanGates::deepScanAndUpdate(), self::ALL_PROVIDERS);

        self::assertGreaterThanOrEqual(
            50,
            $plan->endPercentOf(ScanPhases::of('jellyfin')) - $plan->startPercentOf(ScanPhases::of('jellyfin')),
        );
        self::assertLessThanOrEqual(5, $plan->endPercentOf(ScanPhase::mediaInfo()));
    }
}
