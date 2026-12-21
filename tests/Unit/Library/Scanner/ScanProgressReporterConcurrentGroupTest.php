<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Contracts\ScanProgressListener;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Scanner\ScanStepFeeds;

/**
 * The concurrent-group half of {@see ScanProgressReporter}
 * (docs/LIBRARY_SCAN_CONTRACT.md "Two waves is not two walks").
 *
 * What these pin is one property: the bar never goes backwards. Sequential phases
 * got that for free, because only one phase was ever open and every earlier one was
 * genuinely finished. With three lanes emitting in whatever order their remote services
 * answer, monotonicity has to be built rather than assumed. So the interesting tests
 * here are the ones that emit out of order on purpose.
 */
final class ScanProgressReporterConcurrentGroupTest extends TestCase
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

    /** @var list<array{phase: ScanPhase, percent: int, message: string}> */
    private array $emitted = [];

    /** @param list<string> $usableConnectionTypes */
    private function makeReporter(ScanGates $gates, array $usableConnectionTypes = self::ALL_PROVIDERS): ScanProgressReporter
    {
        $this->emitted = [];
        $test = $this;
        // The listener calls back into the TestCase rather than owning a by-reference
        // sink: PHPStan cannot see a property that only a constructor reference writes.
        $listener = new class ($test) implements ScanProgressListener {
            public function __construct(private readonly ScanProgressReporterConcurrentGroupTest $test) {}

            public function onScanProgress(ScanPhase $phase, int $percent, string $message, ?\App\Core\Progress\ProgressCount $checked = null): void
            {
                $this->test->record($phase, $percent, $message);
            }
        };

        return new ScanProgressReporter(
            ScanPlan::fromGates($gates, $usableConnectionTypes),
            $listener,
            new SystemMonotonicClock(),
            self::createStub(LoggerInterface::class),
        );
    }

    public function record(ScanPhase $phase, int $percent, string $message): void
    {
        $this->emitted[] = ['phase' => $phase, 'percent' => $percent, 'message' => $message];
    }

    /** @return array{phase: ScanPhase, percent: int, message: string} */
    private function lastEmitted(): array
    {
        self::assertNotSame([], $this->emitted, 'Expected at least one progress emit.');

        return $this->emitted[count($this->emitted) - 1];
    }

    /** @return list<int> */
    private function percents(): array
    {
        return array_map(static fn(array $event): int => $event['percent'], $this->emitted);
    }

    public function testAGroupOpenedAfterReconcileContinuesFromItsBoundary(): void
    {
        // Regression pin for the call-site rule: the group must be the plan
        // MINUS the already-finished Reconcile phase. On a plain scan Reconcile carries
        // ~70% of the band; were it a group member, its forever-zero fraction would
        // rewind the bar from the reconcile boundary to single digits the moment
        // enrichment started. Excluded, it counts as "earned" and the bar continues.
        $reporter = $this->makeReporter(ScanGates::scan());
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);

        $reporter->beginPhase(ScanPhase::reconcile(), 100);
        $reporter->advance(100, 100);
        $reporter->endPhase();
        $reconcileBoundary = $this->lastEmitted()['percent'];
        self::assertSame($plan->endPercentOf(ScanPhase::reconcile()), $reconcileBoundary);

        // The set the runner actually opens the group with. Its one job is to leave
        // Reconcile out. Pinned here so a regression at either end fails this test.
        self::assertNotContains(ScanPhase::reconcile(), $plan->enrichmentPhases());

        $emitsBeforeGroup = count($this->percents());
        $reporter->beginConcurrentGroup($plan->enrichmentPhases(), ScanPhase::mediaInfo());
        $reporter->advanceLane(ScanPhase::mediaInfo(), 1, 1000);

        $groupEmits = array_slice($this->percents(), $emitsBeforeGroup);
        self::assertNotSame([], $groupEmits);
        foreach ($groupEmits as $percent) {
            self::assertGreaterThanOrEqual(
                $reconcileBoundary,
                $percent,
                'Opening the enrichment group must not rewind the bar below the reconcile boundary.',
            );
        }
    }

    public function testTheBarNeverGoesBackwardsWhenLanesEmitOutOfOrder(): void
    {
        $reporter = $this->makeReporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('plex')],
            ScanPhase::mediaInfo(),
        );

        // Deliberately interleaved, and deliberately in an order the sequential
        // arithmetic would have punished: a later-ordered phase reports progress, then
        // an earlier-ordered one does. percentFor() would credit Servarr's whole
        // predecessor set on the first line and then take it back on the second.
        $reporter->advanceLane(ScanPhases::of('plex'), 5, 10);
        $reporter->advanceLane(ScanPhase::mediaInfo(), 100, 1000);
        $reporter->advanceLane(ScanPhases::of('radarr'), 40, 100);
        $reporter->advanceLane(ScanPhase::mediaInfo(), 500, 1000);
        $reporter->advanceLane(ScanPhases::of('plex'), 9, 10);
        $reporter->advanceLane(ScanPhases::of('radarr'), 90, 100);

        $percents = $this->percents();
        self::assertNotEmpty($percents);
        $previous = -1;
        foreach ($percents as $percent) {
            self::assertGreaterThanOrEqual($previous, $percent, 'Group percent moved backwards: ' . implode(',', $percents));
            $previous = $percent;
        }
    }

    public function testALaneRevisingItsTotalUpwardsDoesNotShrinkItsEarnedSlice(): void
    {
        $reporter = $this->makeReporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('radarr')], ScanPhase::mediaInfo());

        // A Servarr pass learns its title count in stages; 90/100 then 90/1000 is a
        // fraction dropping from 0.9 to 0.09.
        $reporter->advanceLane(ScanPhases::of('radarr'), 90, 100);
        $afterOptimistic = $this->percents();
        $reporter->advanceLane(ScanPhases::of('radarr'), 90, 1000);
        $afterRevision = $this->percents();

        self::assertGreaterThanOrEqual(
            end($afterOptimistic),
            end($afterRevision),
            'Revising a lane total upward must not rewind the bar.',
        );
    }

    public function testOnlyEndingTheGroupMayClaimItsBoundary(): void
    {
        $reporter = $this->makeReporter(ScanGates::scanAndUpdate());
        $group = [ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('plex')];
        $plan = ScanPlan::fromGates(ScanGates::scanAndUpdate(), self::ALL_PROVIDERS);
        $boundary = $plan->endPercentOf(ScanPhases::of('plex'));

        $reporter->beginConcurrentGroup($group, ScanPhase::mediaInfo());
        foreach ($group as $phase) {
            $reporter->endLane($phase);
        }

        foreach ($this->percents() as $percent) {
            self::assertLessThan($boundary, $percent, 'A lane end must approach the group boundary, never claim it.');
        }

        $reporter->endConcurrentGroup();
        self::assertSame($boundary, $this->lastEmitted()['percent']);
    }

    /** The last line of the steps that run together names them as the settings do. */
    public function testTheGroupsLastLineSaysMediaInfoAndMatching(): void
    {
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo());
        $reporter->endConcurrentGroup();

        self::assertMatchesRegularExpression('/^MediaInfo and matching done, steps \d+-\d+ of \d+$/', $this->lastEmitted()['message']);
    }

    /** While Read MediaInfo in Library Scans is off, the connections' steps run together without MediaInfo. */
    public function testTheLastLineOfAGroupWithoutMediaInfoSaysMatchingAlone(): void
    {
        $reporter = $this->makeReporter(ScanGates::scan()->leavingMediaInfoUnread());
        $phases = $reporter->plan()->enrichmentPhases();
        self::assertNotContains(ScanPhase::mediaInfo(), $phases);
        self::assertGreaterThan(1, count($phases));
        $reporter->beginConcurrentGroup($phases, ScanPhase::mediaInfo());
        $reporter->endConcurrentGroup();

        self::assertMatchesRegularExpression('/^Matching done, steps \d+-\d+ of \d+$/', $this->lastEmitted()['message']);
    }

    public function testAFinishedLaneIsCreditedEvenWithNoCountableUnits(): void
    {
        // An unchanged media server answers from its watermark without walking a single
        // item, so it never calls advance(). Its slice still has to be earned or the
        // group can never reach its boundary.
        $reporter = $this->makeReporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('plex')], ScanPhase::mediaInfo());

        $reporter->advanceLane(ScanPhase::mediaInfo(), 10, 10);
        $before = $this->percents();
        $reporter->endLane(ScanPhases::of('plex'), 'fresh');
        $after = $this->percents();

        self::assertGreaterThan(end($before), end($after));
    }

    public function testAdvanceAndNoteRouteToTheParentLane(): void
    {
        // The whole reason the media-info phase body needed no changes: it keeps calling
        // advance()/note() on this object as a plain WorkProgressListener.
        $reporter = $this->makeReporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('radarr')], ScanPhase::mediaInfo());

        $reporter->advance(250, 1000);
        self::assertStringContainsString('250', $this->lastEmitted()['message']);
        self::assertSame(ScanPhase::mediaInfo(), $this->lastEmitted()['phase']);

        // Wave 2 moves the parent onto another lane without closing the group.
        $reporter->setParentLane(ScanPhases::of('radarr'));
        $reporter->note('resolving titles');
        self::assertSame(ScanPhases::of('radarr'), $this->lastEmitted()['phase']);
        self::assertStringContainsString('resolving titles', $this->lastEmitted()['message']);
    }

    public function testEveryLaneAppearsInTheMessageAtOnce(): void
    {
        $reporter = $this->makeReporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('plex')],
            ScanPhase::mediaInfo(),
        );

        $reporter->advanceLane(ScanPhase::mediaInfo(), 12, 100);
        $reporter->advanceLane(ScanPhases::of('radarr'), 3, 20);
        $reporter->endLane(ScanPhases::of('plex'));

        $message = $this->lastEmitted()['message'];
        self::assertStringContainsString('12/100', $message);
        self::assertStringContainsString('3/20', $message);
        self::assertStringContainsString('done', $message);
    }

    public function testALaneHeldBackForWaveTwoNeitherSaysDoneNorTakesItsWholeSlice(): void
    {
        // The music-library shape, and the one that produced the report: wave 1's lanes
        // get 0 title paths, wave 2 gets all 261. The lanes exit within seconds having
        // done nothing, and the 89 minutes of section walking that follows is wave 2's.
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('jellyfin')], ScanPhase::mediaInfo());
        $reporter->holdLaneAt(ScanPhases::of('jellyfin'), 0.0, 261);
        MediaInfoStep::in($reporter)?->size(10, 0);

        $reporter->advanceLane(ScanPhase::mediaInfo(), 10, 10);
        $before = $this->percents();
        $beforeLaneEnd = end($before);
        $reporter->endLane(ScanPhases::of('jellyfin'));

        $message = $this->lastEmitted()['message'];
        self::assertStringNotContainsString('Jellyfin done', $message, 'A phase wave 2 has not walked yet is not done.');
        self::assertStringContainsString('Jellyfin', $message);
        $after = $this->percents();
        // Ten audio files are 0.2 s of media info against 21 s of held albums, so wave 1 ending earns
        // that sliver and none of Jellyfin's share.
        self::assertLessThanOrEqual(
            $beforeLaneEnd + 1,
            end($after),
            'A lane held at 0 has earned nothing, so ending its wave-1 pass must not take its share.',
        );
    }

    public function testTakingAHeldLaneOverInWaveTwoReopensItAndItsWorkMovesTheBar(): void
    {
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('jellyfin')], ScanPhase::mediaInfo());
        $reporter->holdLaneAt(ScanPhases::of('jellyfin'), 0.0);
        $reporter->endLane(ScanPhases::of('jellyfin'));
        $reporter->endLane(ScanPhase::mediaInfo());
        $beforeHandover = $this->percents();
        $atHandover = end($beforeHandover);

        // Wave 2 picks the phase up. Both halves matter: the lane starts reporting again
        // AND the counts it reports are now worth the slice the hold kept back.
        $reporter->setParentLane(ScanPhases::of('jellyfin'));
        $reporter->advance(130, 261, 'Music');

        // A media server's lane shows its note, never a count of libraries.
        $message = $this->lastEmitted()['message'];
        self::assertStringContainsString('Jellyfin Music', $message);
        self::assertStringNotContainsString('130/261', $message);
        $afterHandover = $this->percents();
        self::assertGreaterThan($atHandover, end($afterHandover));
    }

    /**
     * A media server that will read a library an earlier scan left unsettled is held short of
     * done when its first pass ends, because its wave-2 walk holds the time the fill priced.
     */
    public function testAMediaServerReadingAnUnsettledLibraryIsHeldForItsWaveTwoWalk(): void
    {
        $reporter = $this->openTimedGroupWithAFill();
        $reporter->endLane(ScanPhases::of('plex'));
        $reporter->endLane(ScanPhase::mediaInfo());
        $atWaveTwo = $this->lastEmitted();

        self::assertStringNotContainsString('Plex done', $atWaveTwo['message']);
        self::assertLessThan(50, $atWaveTwo['percent'], 'The walk is most of the scan, so the first pass earns little.');

        $reporter->setParentLane(ScanPhases::of('plex'), 'titles read during the scan');
        $reporter->advance(50, 100);
        self::assertGreaterThan($atWaveTwo['percent'] + 20, $this->lastEmitted()['percent']);
    }

    /** A held media server that wave 2 passes by with no walk is credited in full when it ends again. */
    public function testAHeldMediaServerWaveTwoPassesByIsCreditedInFull(): void
    {
        $reporter = $this->openTimedGroupWithAFill();
        $reporter->endLane(ScanPhases::of('plex'));
        $reporter->endLane(ScanPhase::mediaInfo());
        $held = $this->lastEmitted()['percent'];

        $reporter->endLane(ScanPhases::of('plex'));

        self::assertStringContainsString('Plex done', $this->lastEmitted()['message']);
        self::assertGreaterThan($held + 20, $this->lastEmitted()['percent']);
    }

    /** A plain scan of 1,000 known files with Plex, whose fill prices a ten-minute walk. */
    private function openTimedGroupWithAFill(): ScanProgressReporter
    {
        $reporter = $this->makeReporter(ScanGates::scan(), ['plex']);
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        ScanStepFeeds::owe($reporter, ['plex' => 600.0]);
        $reporter->sizeWorkload(new ScanWorkload(knownOtherFiles: 1_000));
        $reporter->endPhase();
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo());

        return $reporter;
    }

    public function testWorkingLanesAreListedBeforeFinishedOnes(): void
    {
        // The dashboard chip shows roughly the first 45 characters. With the finished
        // lanes first, the only number still moving was the part that got clipped.
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('plex'), ScanPhases::of('jellyfin')],
            ScanPhase::mediaInfo(),
        );

        $reporter->endLane(ScanPhases::of('radarr'));
        $reporter->endLane(ScanPhases::of('plex'));
        $reporter->advanceLane(ScanPhase::mediaInfo(), 3601, 34346);
        $reporter->advanceLane(ScanPhases::of('jellyfin'), 1, 4);

        $message = $this->lastEmitted()['message'];
        self::assertLessThan(
            strpos($message, 'done'),
            strpos($message, '3,601/34,346'),
            'The live count has to come before the settled lanes: ' . $message,
        );
        self::assertStringStartsWith('MediaInfo 3,601/34,346', $message);
        self::assertStringEndsWith('steps 3-8 of 11', $message, 'The step counter is the least urgent part of the line.');
    }

    /**
     *  The exact line reported in production as a hung scan, and the reason $groupTail exists.
     *
     * The final merge runs after every lane has closed. Its note used to route to
     * the parent lane, which by then rendered as "<label> done" and showed no note at all,
     * so a ~4-hour whole-library merge published five "done"s and nothing else, for four
     * hours. The group's tail work must appear, and must lead the line.
     */
    public function testWorkAfterEveryLaneHasClosedIsStillVisible(): void
    {
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('plex'), ScanPhases::of('jellyfin')],
            ScanPhase::mediaInfo(),
        );

        foreach ([ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('plex'), ScanPhases::of('jellyfin')] as $phase) {
            $reporter->setParentLane($phase);
            $reporter->endLane($phase);
        }

        // Every lane is closed; the merge is the only thing running.
        $before = $this->lastEmitted()['message'];
        self::assertStringNotContainsString('reconciling metadata', $before, 'Precondition: nothing is announced yet.');

        $reporter->note('reconciling metadata — 42/173');
        $message = $this->lastEmitted()['message'];

        self::assertStringStartsWith(
            'reconciling metadata — 42/173',
            $message,
            'The tail is the only live work, so it leads the line: ' . $message,
        );
        self::assertStringContainsString('done', $message, 'The finished lanes still report as finished.');
    }

    /**
     * Once MediaInfo ends, the scan waits for the lanes still working, and the line names them, as
     * in "waiting for Plex and Emby", one fewer as each ends, so a person can tell what it waits
     * for. The task window's tail says the same.
     */
    public function testTheWaitForTheOtherLanesNamesTheLanesStillWorking(): void
    {
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('plex'), ScanPhases::of('jellyfin'), ScanPhases::of('emby')],
            ScanPhase::mediaInfo(),
        );
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endLane(ScanPhases::of('jellyfin'));

        $reporter->waitForLanes();
        self::assertStringStartsWith('waiting for Plex and Emby; ', $this->lastEmitted()['message']);
        self::assertSame('waiting for Plex and Emby', $reporter->snapshot()->tail);

        $reporter->endLane(ScanPhases::of('emby'));
        self::assertStringStartsWith('waiting for Plex; ', $this->lastEmitted()['message']);

        $reporter->endLane(ScanPhases::of('plex'));
        self::assertStringNotContainsString('waiting for', $this->lastEmitted()['message']);

        $reporter->note('reconciling metadata');
        self::assertStringStartsWith('reconciling metadata', $this->lastEmitted()['message']);
        foreach ($this->emitted as $emitted) {
            self::assertStringNotContainsString('satellite', $emitted['message']);
        }
    }

    public function testTheGroupTailIsClearedWhenALaneTakesOverAgain(): void
    {
        // Wave 2 picks a phase back up after a tail note was published. The line must go
        // back to describing that lane rather than stranding the stale tail in front of it.
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('jellyfin')], ScanPhase::mediaInfo());
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endLane(ScanPhases::of('jellyfin'));
        $reporter->note('reconciling metadata');
        self::assertStringStartsWith('reconciling metadata', $this->lastEmitted()['message']);

        $reporter->setParentLane(ScanPhases::of('jellyfin'));
        $reporter->note('walking music sections');

        $message = $this->lastEmitted()['message'];
        self::assertStringNotContainsString('reconciling metadata', $message, 'The stale tail is gone: ' . $message);
        self::assertStringContainsString('walking music sections', $message);
    }

    /**
     *  A lane spends tens of minutes inside ONE library, and its `done` never moves while
     * it does. Without a within-unit estimate the group's bar is as frozen as the
     * sequential path's was. The lane just freezes it from a child process instead.
     */
    public function testALanesProgressInsideOneLibraryMovesTheGroupBar(): void
    {
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhases::of('jellyfin'), ScanPhases::of('emby')], ScanPhases::of('jellyfin'));
        // The bar follows the slowest lane, so Emby is out of the way first.
        $reporter->endLane(ScanPhases::of('emby'));
        $reporter->advanceLane(ScanPhases::of('jellyfin'), 0, 4, 'Music');
        $atStart = $this->lastEmitted()["percent"];

        $reporter->noteLane(ScanPhases::of('jellyfin'), 'Music — 148,000 of 296,260 tracks', 0.5);

        self::assertGreaterThan($atStart, $this->lastEmitted()["percent"]);
    }

    /**
     * Monotone for the same reason the sequential path is: a lane crosses one library
     * twice (tracks, then albums) and the second pass starts its estimate near zero.
     */
    public function testALanesWithinUnitEstimateNeverRewindsTheGroupBar(): void
    {
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhases::of('jellyfin'), ScanPhases::of('emby')], ScanPhases::of('jellyfin'));
        $reporter->advanceLane(ScanPhases::of('jellyfin'), 0, 4, 'Music');
        $reporter->noteLane(ScanPhases::of('jellyfin'), 'tracks — 296,260 of 296,260', 1.0);
        $afterTracks = $this->lastEmitted()["percent"];

        $reporter->noteLane(ScanPhases::of('jellyfin'), 'albums — 500 of 22,848', 0.02);

        self::assertSame($afterTracks, $this->lastEmitted()["percent"]);
    }

    public function testAGroupOfPhasesThePlanDoesNotRunSimplyDoesNotOpen(): void
    {
        // Provider availability filters the group: with no Emby connection the plan has
        // no Emby phase. If nothing survives the filter, no group opens at all and the
        // caller's sequential path stays correct.
        $reporter = $this->makeReporter(ScanGates::scan(), ['sonarr', 'plex']);
        $reporter->beginConcurrentGroup([ScanPhases::of('emby')], ScanPhases::of('emby'));

        self::assertFalse($reporter->inConcurrentGroup());
        self::assertSame([], $this->emitted);
    }

    /**
     * Wave 2's lanes read side by side, so two lanes each count their own wave-2 pass at once,
     * under their own names, and one finishing leaves the other's pass as it was.
     */
    public function testTwoWaveTwoLanesCountTheirPassesAtOnce(): void
    {
        $jellyfin = ScanPhases::of('jellyfin');
        $emby = ScanPhases::of('emby');
        $reporter = $this->makeReporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $jellyfin, $emby], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($jellyfin, 0.0, 100);
        $reporter->holdLaneAt($emby, 0.0, 100);
        $reporter->endLane($jellyfin);
        $reporter->endLane($emby);
        $reporter->endLane(ScanPhase::mediaInfo());

        $reporter->openLanePass($jellyfin, 'music', 2, true);
        $reporter->openLanePass($emby, 'music', 2, true);
        $reporter->advanceLaneFromChild($jellyfin, 2, 8, 'Music');
        $reporter->advanceLaneFromChild($emby, 4, 8, 'Music');

        self::assertSame(2, substr_count($this->lastEmitted()['message'], 'pass 2 of 3: music'), $this->lastEmitted()['message']);

        $reporter->advanceLaneFromChild($jellyfin, 8, 8);
        $reporter->endLane($jellyfin);
        $message = $this->lastEmitted()['message'];
        self::assertStringContainsString('Jellyfin done', $message);
        self::assertSame(1, substr_count($message, 'pass 2 of 3: music'), 'Emby is still in its pass.');
        $percents = $this->percents();
        $sorted = $percents;
        sort($sorted);
        self::assertSame($sorted, $percents, 'The bar never goes backwards.');
    }

    /**
     * Lanes wave 2 reads side by side take as long as the slowest of them, so when media info
     * ends, wave 1 has earned more of the bar than with the same lanes one after another. Saying
     * so in the middle of a scan moves the bar on and never back.
     */
    public function testWaveTwoLanesSideBySideTakeAsLongAsTheSlowest(): void
    {
        $atWaveOneEnd = [];
        foreach ([1, 3] as $atOnce) {
            $reporter = $this->makeReporter(ScanGates::scan());
            $lanes = [ScanPhases::of('lidarr'), ScanPhases::of('jellyfin'), ScanPhases::of('emby')];
            $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ...$lanes], ScanPhase::mediaInfo());
            MediaInfoStep::in($reporter)?->size(0, 20_000);
            foreach ($lanes as $lane) {
                $reporter->holdLaneAt($lane, 0.0, 10_000);
                $reporter->endLane($lane);
            }
            $reporter->advanceLane(ScanPhase::mediaInfo(), 10_000, 20_000);
            $beforeSaying = $this->lastEmitted()['percent'];
            $reporter->waveTwoRunsAtOnce($atOnce);
            self::assertGreaterThanOrEqual($beforeSaying, $this->lastEmitted()['percent']);
            $reporter->advanceLane(ScanPhase::mediaInfo(), 20_000, 20_000);
            $reporter->endLane(ScanPhase::mediaInfo());
            $atWaveOneEnd[$atOnce] = $this->lastEmitted()['percent'];
        }

        self::assertGreaterThan($atWaveOneEnd[1] + 10, $atWaveOneEnd[3], 'Three lanes at once leave wave 2 a third of the time.');
    }
}
