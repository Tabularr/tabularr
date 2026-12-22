<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\StageState;
use App\Core\Utils\MonotonicClock;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\MediaServerStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Scanner\ScanStepFeeds;

/**
 * What the dashboard's live line actually says during a scan, and that it keeps
 * saying something new while a phase is working.
 */
final class ScanProgressReporterTest extends TestCase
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

    private RecordingScanProgressListener $listener;
    private FakeMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->listener = new RecordingScanProgressListener();
        $this->clock = new FakeMonotonicClock();
    }

    /** @param list<string> $providers */
    private function reporter(ScanGates $gates, array $providers = self::ALL_PROVIDERS): ScanProgressReporter
    {
        return new ScanProgressReporter(ScanPlan::fromGates($gates, $providers), $this->listener, $this->clock, self::createStub(LoggerInterface::class));
    }

    public function testCountedPhaseReportsUnitsAndTheOverallPercent(): void
    {
        $reporter = $this->reporter(ScanGates::forcePopulateServarr(), ['radarr']);
        $reporter->beginPhase(ScanPhases::of('radarr'));
        $reporter->advance(340, 1000, 'Some Show');

        [$phase, $percent, $message] = $this->listener->last();
        self::assertSame(ScanPhases::of('radarr'), $phase);
        // Radarr owns 98% of the band, and the merge's sliver follows it.
        self::assertSame(33, $percent);
        self::assertSame('Updating Radarr data 340 of 1,000 titles, Some Show, step 1 of 2', $message);
    }

    /**
     * A multi-phase scan says where in the sequence it is. Without this the line
     * A provider-specific media-server line gives no clue whether the run is nearly done or has
     * three more passes to go.
     */
    public function testMultiPhaseScanNamesTheStep(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhase::mediaInfo());
        $reporter->advance(5, 10);

        self::assertSame('Reading MediaInfo 5 of 10 files, step 3 of 11', $this->listener->lastMessage());
    }

    /**
     * A media server's line counts the items of the walk it is in, which its note carries,
     * and never the libraries. Production's line read `0 of 1 libraries` for a whole 35
     * minute music walk, and 24 libraries for the 8 that Jellyfin and Emby hold.
     */
    public function testAMediaServerLineCountsItemsAndNeverLibraries(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhases::of('jellyfin'));
        $reporter->advance(0, 1, 'Music');

        self::assertSame('Updating Jellyfin data: Music, step 8 of 11', $this->listener->lastMessage());

        $reporter->note('Music: 149,000 of 296,260 tracks');

        self::assertSame(
            'Updating Jellyfin data: Music: 149,000 of 296,260 tracks, step 8 of 11',
            $this->listener->lastMessage(),
        );
    }

    /**
     * A note is observable movement, so it restarts the liveness clock. Otherwise a walk
     * that reports every ~3.4 s would still accumulate a "(still working. 35m)" suffix,
     * which contradicts the very line it is appended to.
     */
    public function testAWalkNoteCountsAsMovementForTheLivenessSuffix(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhases::of('jellyfin'));
        $reporter->advance(0, 1, 'Music');

        $this->clock->advance(600.0);
        $reporter->note('Music — 149,000 of 296,260 tracks');

        self::assertStringNotContainsString('still working', $this->listener->lastMessage());
    }

    /** Every scan ends with the merge, so even a media info refresh names its step. */
    public function testAMediaInfoRefreshNamesItsStepBeforeTheMerge(): void
    {
        $reporter = $this->reporter(ScanGates::forcePopulateMediaInfo());
        $reporter->beginPhase(ScanPhase::mediaInfo());
        $reporter->advance(1, 4);

        self::assertSame('Reading MediaInfo 1 of 4 files, step 1 of 2', $this->listener->lastMessage());
    }

    /**
     * The uncounted stretches (building the file list, a music-tag sweep) are the
     * ones that used to read as a hung scan. They must still produce a line.
     */
    public function testUncountedWorkStillDescribesItself(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');

        self::assertSame('Scanning files: building file list…, step 1 of 11', $this->listener->lastMessage());

        $reporter->note('comparing against the database');
        self::assertSame('Scanning files: comparing against the database, step 1 of 11', $this->listener->lastMessage());
    }

    public function testUncountedPhaseWithNoDetailStillSaysItIsWorking(): void
    {
        $reporter = $this->reporter(ScanGates::forcePopulateMediaServer('plex'));
        $reporter->beginPhase(ScanPhases::of('plex'));

        self::assertSame('Updating Plex data: working…, step 1 of 2', $this->listener->lastMessage());
    }

    /**
     * The liveness suffix: once a step has gone quiet past the threshold, the line
     * starts reporting elapsed time, so a working-but-not-counting phase visibly
     * ticks instead of looking frozen.
     */
    public function testQuietStepStartsReportingElapsedTime(): void
    {
        $reporter = $this->reporter(ScanGates::forcePopulateMediaServer('plex'));
        $reporter->beginPhase(ScanPhases::of('plex'), 0, 'contacting Plex');

        self::assertStringNotContainsString('still working', $this->listener->lastMessage());

        $this->clock->advance(65.0);
        // Same counts, same detail. Exactly the "nothing changed" case.
        $reporter->advance(0, 0);

        self::assertStringContainsString('(still working, 1 minute 5 seconds)', $this->listener->lastMessage());
    }

    public function testRealProgressClearsTheLivenessSuffix(): void
    {
        $reporter = $this->reporter(ScanGates::forcePopulateMediaServer('plex'));
        $reporter->beginPhase(ScanPhases::of('plex'), 0, 'contacting Plex');
        $this->clock->advance(65.0);
        $reporter->advance(0, 0);
        self::assertStringContainsString('still working', $this->listener->lastMessage());

        $reporter->advance(1, 5, 'Movies');
        self::assertStringNotContainsString('still working', $this->listener->lastMessage());
    }

    /** The elapsed figure keeps growing, so the line changes on every emit. */
    public function testLivenessElapsedKeepsTicking(): void
    {
        $reporter = $this->reporter(ScanGates::forcePopulateMediaServer('plex'));
        $reporter->beginPhase(ScanPhases::of('plex'), 0, 'contacting Plex');

        $this->clock->advance(30.0);
        $reporter->advance(0, 0);
        $first = $this->listener->lastMessage();

        $this->clock->advance(30.0);
        $reporter->advance(0, 0);
        $second = $this->listener->lastMessage();

        self::assertNotSame($first, $second);
        self::assertStringContainsString('(still working, 30 seconds)', $first);
        self::assertStringContainsString('(still working, 1 minute)', $second);
    }

    /**
     * The walk's count of the files it checked goes to the run's results bar, which reads it as
     * "2,550 of 3,181 checked", so the line beside the bar leaves the count out, as every system
     * task's line does.
     */
    public function testTheWalkHandsItsCountToTheBarAndLeavesItOutOfTheLine(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhase::reconcile(), 3181);
        $reporter->advance(2550, 3181);

        self::assertSame('Scanning files, step 1 of 11', $this->listener->lastMessage());
        self::assertEquals(new ProgressCount('', 2550, 3181, 'files'), $this->listener->lastCount());

        $reporter->advance(2600, 3181, 'comparing against the database');
        self::assertSame('Scanning files, comparing against the database, step 1 of 11', $this->listener->lastMessage());

        $reporter->advance(3181, 3181);
        $reporter->endPhase();
        self::assertSame('Scanning files done, step 1 of 11', $this->listener->lastMessage());
        self::assertEquals(new ProgressCount('', 3181, 3181, 'files'), $this->listener->lastCount());

        $reporter->beginPhase(ScanPhase::mediaInfo());
        $reporter->advance(5, 10);
        self::assertSame('Reading MediaInfo 5 of 10 files, step 3 of 11', $this->listener->lastMessage());
        self::assertNull($this->listener->lastCount(), 'Only the walk counts under the bar.');
    }

    public function testEndPhaseMovesTheBarToThePhaseBoundary(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scan(), self::ALL_PROVIDERS);
        $reporter = new ScanProgressReporter($plan, $this->listener, $this->clock, self::createStub(LoggerInterface::class));

        $reporter->beginPhase(ScanPhase::reconcile(), 100);
        $reporter->advance(30, 100);
        $reporter->endPhase();

        [, $percent, $message] = $this->listener->last();
        self::assertSame($plan->endPercentOf(ScanPhase::reconcile()), $percent);
        self::assertSame('Scanning files done, step 1 of 11', $message);
    }

    /**
     * Completing a service's counted loop is not the same as completing its
     * phase: forced Servarr still resolves Lidarr artists, while forced Plex
     * still sweeps stale rows and merges metadata. Only endPhase() may publish
     * the final boundary.
     */
    public function testFinalPhaseCountCannotPublishOneHundredBeforeThePhaseEnds(): void
    {
        $reporter = $this->reporter(ScanGates::forcePopulateServarr(), ['radarr']);
        $reporter->beginPhase(ScanPhase::merge());
        $reporter->advance(100, 100);

        self::assertSame(99, $this->listener->last()[1]);

        $reporter->endPhase();

        self::assertSame(100, $this->listener->last()[1]);
    }

    /** Calls outside a phase are inert rather than throwing or emitting nonsense. */
    public function testCallsBeforeAnyPhaseAreIgnored(): void
    {
        $reporter = $this->reporter(ScanGates::scan());

        $reporter->advance(5, 10);
        $reporter->note('something');
        $reporter->endPhase();

        self::assertSame([], $this->listener->events);
    }

    // Within one coarse unit

    /**
     *  The remaining half of the "frozen scan" symptom. A media-server phase counts
     * LIBRARIES, so a music library is one countable unit that took 31 minutes on Jellyfin
     * and 56 on Emby in a measured scan. The description ticked over the whole time while
     * the percent did not move at all.
     */
    public function testAPercentMovesInsideOneUnitWhenTheWorkReportsHowFarIn(): void
    {
        $reporter = $this->reporter(ScanGates::deepScanAndUpdate());
        $reporter->beginPhase(ScanPhases::of('jellyfin'), 4);
        $reporter->advance(0, 4, 'Music');
        $atStart = $this->listener->last()[1];

        $reporter->note('Music — 148,000 of 296,260 tracks', 0.5);
        $halfWay = $this->listener->last()[1];

        $reporter->note('Music — 296,260 of 296,260 tracks', 1.0);
        $atEnd = $this->listener->last()[1];

        self::assertGreaterThan($atStart, $halfWay, 'half way through one library must move the bar');
        self::assertGreaterThan($halfWay, $atEnd);
    }

    /**
     *  A fraction may APPROACH the next unit, never complete it: only `advance()` says a
     * library is done. Otherwise a phase whose last library is mid-walk would report the
     * whole phase finished and the next one would have nowhere to start from.
     */
    public function testAFullFractionStillDoesNotCompleteTheUnitOrThePhase(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhases::of('jellyfin'), 1);
        $reporter->advance(0, 1, 'Music');
        $reporter->note('Music — done paging', 1.0);
        $duringWalk = $this->listener->last()[1];

        $reporter->endPhase();
        $atEnd = $this->listener->last()[1];

        self::assertLessThan($atEnd, $duringWalk, 'only endPhase() may claim the phase boundary');
    }

    /**
     *  MONOTONE, because a phase crosses the same unit more than once. A music library is
     * walked for its tracks and then again for its albums, and the second pass starts back
     * near zero. A bar that rewinds is worse than one that sticks: it reads as a scan that
     * lost its place.
     */
    public function testASecondPassOverTheSameUnitNeverWalksThePercentBackwards(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhases::of('jellyfin'), 4);
        $reporter->advance(0, 4, 'Music');
        $reporter->note('tracks — 296,260 of 296,260', 1.0);
        $afterFirstPass = $this->listener->last()[1];

        $reporter->note('albums — 500 of 22,848', 0.02);

        self::assertSame($afterFirstPass, $this->listener->last()[1], 'the estimate may not rewind inside a unit');
    }

    /** A completed unit spends its own fraction: the next unit starts its estimate fresh. */
    public function testFinishingAUnitClearsTheEstimateForTheNextOne(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhases::of('jellyfin'), 4);
        $reporter->advance(0, 4, 'Music');
        $reporter->note('Music — 296,260 of 296,260 tracks', 1.0);
        $afterFirstLibrary = $this->listener->last()[1];

        $reporter->advance(1, 4, 'Movies');
        $atSecondLibrary = $this->listener->last()[1];

        self::assertSame(
            $afterFirstLibrary,
            $atSecondLibrary,
            'a whole unit is worth exactly what the estimate had already spent — no jump, no rewind',
        );
    }

    /**
     * A wave-2 pass with no titles leaves its lane's count alone. On production the recovery
     * sweep reported 0 of 0 after the Sonarr lane's 10,829 of 10,829, and the row ended the scan
     * reading 0 / 10,829.
     */
    public function testAWaveTwoPassWithNoTitlesLeavesTheLanesCount(): void
    {
        $reporter = $this->reporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('sonarr')], ScanPhase::mediaInfo());
        $reporter->advanceLane(ScanPhases::of('sonarr'), 10, 10);
        $reporter->endLane(ScanPhases::of('sonarr'));

        $reporter->setParentLane(ScanPhases::of('sonarr'));
        $reporter->advance(0, 0);
        $reporter->endLane(ScanPhases::of('sonarr'));
        $sonarr = $this->stage($reporter, 'sonarr');

        self::assertSame([10, 10], [$sonarr->done, $sonarr->total]);
        $reporter->endConcurrentGroup();
        $sonarr = $this->stage($reporter, 'sonarr');
        self::assertSame([10, 10], [$sonarr->done, $sonarr->total], 'the finished row keeps the lane\'s count');
    }

    /**
     * Each wave-2 pass counts its own titles under its own name and never adds them to an
     * earlier pass's. Production's Jellyfin and Emby rows read 24 libraries for the 8 they
     * hold, three passes' totals added up.
     */
    public function testEachWaveTwoPassCountsItsOwnTitlesUnderItsName(): void
    {
        $reporter = $this->reporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('lidarr')], ScanPhase::mediaInfo());
        $reporter->advanceLane(ScanPhases::of('lidarr'), 10, 10);
        $reporter->endLane(ScanPhases::of('lidarr'));

        $reporter->setParentLane(ScanPhases::of('lidarr'), 'held albums', 2);
        $reporter->advance(0, 4);
        self::assertStringContainsString('Lidarr 0/4', $this->listener->last()[2], 'the pass takes the lane over');
        self::assertSame('Pass 2 of 3: held albums', $this->stage($reporter, 'lidarr')->note);
        $reporter->advance(4, 4);
        $reporter->setParentLane(ScanPhases::of('lidarr'), 'never matched titles');
        $reporter->advance(0, 2);
        $reporter->advance(1, 2, 'Some Album');
        $lidarr = $this->stage($reporter, 'lidarr');
        self::assertSame([1, 2, 'Pass 3 of 3: never matched titles, Some Album'], [$lidarr->done, $lidarr->total, $lidarr->note]);
        $reporter->advance(2, 2);
        $reporter->endLane(ScanPhases::of('lidarr'));
        $reporter->endConcurrentGroup();

        $lidarr = $this->stage($reporter, 'lidarr');
        self::assertSame([10, 10, 'Lidarr read 10 titles, then 4 held albums, then 2 never matched titles.', ''], [$lidarr->done, $lidarr->total, $lidarr->note, $lidarr->figure]);
    }

    /** A pass counting from 0 never rewinds the bar the passes before it earned. */
    public function testAPassCountingFromZeroNeverRewindsTheBar(): void
    {
        $reporter = $this->reporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('lidarr')], ScanPhase::mediaInfo());
        $reporter->holdLaneAt(ScanPhases::of('lidarr'), 0.5);
        $reporter->advanceLane(ScanPhases::of('lidarr'), 10, 10);
        $reporter->endLane(ScanPhases::of('lidarr'));
        $percents = [$this->listener->last()[1]];

        $reporter->setParentLane(ScanPhases::of('lidarr'), 'held albums', 2);
        foreach ([[0, 4], [2, 4], [4, 4]] as [$done, $total]) {
            $reporter->advance($done, $total);
            $percents[] = $this->listener->last()[1];
        }
        $reporter->setParentLane(ScanPhases::of('lidarr'), 'never matched titles');
        foreach ([[0, 2], [1, 2], [2, 2]] as [$done, $total]) {
            $reporter->advance($done, $total);
            $percents[] = $this->listener->last()[1];
        }

        $sorted = $percents;
        sort($sorted);
        self::assertSame($sorted, $percents);
        self::assertGreaterThan($percents[0], $percents[3], 'the second pass moves the bar');
        self::assertGreaterThan($percents[3], $percents[6], 'and so does the third');
    }

    /**
     * A lane's time is its own run. On production every row read the group's 55m 43s, because
     * wave 2 re-opened and closed each lane at its end and the group's close recorded it again.
     */
    public function testEachLaneKeepsItsOwnTimeWhenWaveTwoAndTheGroupEnd(): void
    {
        $reporter = $this->reporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('sonarr'), ScanPhases::of('plex')], ScanPhase::mediaInfo());
        $this->clock->advance(180);
        $reporter->endLane(ScanPhases::of('plex'));
        $this->clock->advance(420);
        $reporter->endLane(ScanPhases::of('sonarr'));
        $this->clock->advance(600);
        $reporter->endLane(ScanPhase::mediaInfo());

        $this->clock->advance(60);
        $reporter->setParentLane(ScanPhases::of('sonarr'));
        $reporter->advance(0, 0);
        $this->clock->advance(5);
        $reporter->endLane(ScanPhases::of('sonarr'));
        $reporter->setParentLane(ScanPhases::of('plex'));
        $this->clock->advance(5);
        $reporter->endLane(ScanPhases::of('plex'));
        $this->clock->advance(30);
        $reporter->endConcurrentGroup();

        self::assertSame(180_000, $this->stage($reporter, 'plex')->elapsedMs);
        self::assertSame(600_000, $this->stage($reporter, 'sonarr')->elapsedMs);
        self::assertSame(1_200_000, $this->stage($reporter, 'mediainfo')->elapsedMs);
    }

    /**
     * A wave-2 pass that did work adds its own time to the lane's, and only its own. The lane is
     * held for wave 2 here, as a lane is when music albums were deferred.
     */
    public function testAWaveTwoPassThatDidWorkAddsItsTime(): void
    {
        $reporter = $this->reporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('lidarr')], ScanPhase::mediaInfo());
        $reporter->holdLaneAt(ScanPhases::of('lidarr'), 0.5);
        $this->clock->advance(300);
        $reporter->endLane(ScanPhases::of('lidarr'));
        $this->clock->advance(900);
        $reporter->endLane(ScanPhase::mediaInfo());

        $reporter->setParentLane(ScanPhases::of('lidarr'));
        $this->clock->advance(20);
        $reporter->advance(0, 3);
        $this->clock->advance(40);
        $reporter->advance(3, 3);
        $reporter->endLane(ScanPhases::of('lidarr'));
        $this->clock->advance(100);
        $reporter->endConcurrentGroup();

        self::assertSame(360_000, $this->stage($reporter, 'lidarr')->elapsedMs);
    }

    /**
     * A stage row carries the liveness clause the line does, per stage. A lane whose count
     * sits still says so while another lane moves, so a slow server reads as alive.
     */
    public function testAQuietStageRowSaysItIsStillWorkingAndSinceWhen(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('sonarr')], ScanPhase::mediaInfo());
        $reporter->advanceLane(ScanPhases::of('sonarr'), 3, 10, 'Some Show');
        $this->clock->advance(65.0);
        $reporter->advanceLane(ScanPhase::mediaInfo(), 5, 10);

        self::assertSame(
            ['', 'Some Show. It is still working, and its count last changed 1 minute 5 seconds ago.'],
            [$this->stage($reporter, 'mediainfo')->note, $this->stage($reporter, 'sonarr')->note],
        );

        $reporter->advanceLane(ScanPhases::of('sonarr'), 4, 10, 'Some Show');
        self::assertSame('Some Show', $this->stage($reporter, 'sonarr')->note, 'a change clears the clause');
    }

    /**
     * A media server's row names the walk's items in its note and shows no library count,
     * because `0 / 1` for a 35 minute music walk reads as stopped.
     */
    public function testAMediaServerRowCarriesItsItemsAndNoLibraryCount(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhases::of('jellyfin'));
        $reporter->advance(0, 1, 'Music');
        $reporter->note('Music: 149,000 of 296,260 tracks');
        $jellyfin = $this->stage($reporter, 'jellyfin');

        self::assertSame([null, null, 'Music: 149,000 of 296,260 tracks'], [$jellyfin->done, $jellyfin->total, $jellyfin->note]);
    }

    /**
     * A wave-2 pass that ends its lane takes the parent's progress with it. Production's
     * unlisted-file check reported into the Emby lane for 3 hours after Emby's pass ended.
     */
    public function testProgressAfterAPassEndsItsLaneNeverReachesThatLane(): void
    {
        $reporter = $this->reporter(ScanGates::scanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('sonarr')], ScanPhase::mediaInfo());
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->setParentLane(ScanPhases::of('sonarr'), 'never matched titles');
        $reporter->advance(1, 1, 'Some Show');
        $reporter->endLane(ScanPhases::of('sonarr'));
        $reporter->advance(5, 10, 'a stray count');
        $sonarr = $this->stage($reporter, 'sonarr');

        self::assertSame([1, 1], [$sonarr->done, $sonarr->total]);
        self::assertStringNotContainsString('stray', $sonarr->note);
    }

    /**
     * A held lane's first pass names what it leaves for later, which differs by lane. A lab
     * scan showed Radarr and every media server reading `all but the held albums`.
     */
    public function testAHeldLaneNamesWhatItsFirstPassLeavesForLater(): void
    {
        $lanes = [ScanPhases::of('lidarr'), ScanPhases::of('sonarr'), ScanPhases::of('plex')];
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ...$lanes], ScanPhase::mediaInfo());
        foreach ($lanes as $lane) {
            $reporter->holdLaneAt($lane, 0.5);
            $reporter->advanceLane($lane, 1, 10);
        }

        self::assertSame(
            ['Pass 1: all but the held albums', 'Pass 1: titles found by the file scan', 'Pass 1: all but music'],
            [$this->stage($reporter, 'lidarr')->note, $this->stage($reporter, 'sonarr')->note, $this->stage($reporter, 'plex')->note],
        );
    }

    /**
     * A finished lane that counted in more than one pass counts its first pass, and its note names
     * each pass with its own count in a sentence. The fourth purge's Radarr row read `8 / 8` after
     * a 50-minute first pass over 35,733 titles, because the owed read pass counted its own 8
     * titles over the first pass's. The passes are not summed, because an owed pass can read
     * titles the first pass already counted.
     */
    public function testAFinishedLaneNamesEveryPassThatCountedWithItsOwnCount(): void
    {
        $radarr = ScanPhases::of('radarr');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $radarr], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($radarr, 0.9);
        $reporter->advanceLane($radarr, 35733, 35733);
        $reporter->endLane($radarr);
        $reporter->endLane(ScanPhase::mediaInfo());

        $reporter->setParentLane($radarr, 'titles not yet answered');
        $reporter->advanceLane($radarr, 3, 8);
        self::assertSame([3, 8], [$this->stage($reporter, 'radarr')->done, $this->stage($reporter, 'radarr')->total], 'a running pass counts its own work');
        $reporter->advanceLane($radarr, 8, 8);
        $reporter->endLane($radarr);
        $closed = $this->stage($reporter, 'radarr');
        $reporter->endConcurrentGroup();
        $row = $this->stage($reporter, 'radarr');

        foreach ([$closed, $row] as $stage) {
            self::assertSame([35733, 35733, ''], [$stage->done, $stage->total, $stage->figure]);
            self::assertSame('Radarr read 35,733 titles found by the file scan, then 8 titles not yet answered.', $stage->note);
        }
    }

    /**
     * A first pass held for the libraries an earlier scan left unfinished names its scope, not its
     * units, so a finished lane says what it read in a whole sentence. 704's lab scan's Radarr row
     * read "Radarr read 7 all but the unfinished libraries, then 162 titles not yet answered."
     */
    public function testAFinishedLaneSaysWhatAHeldFirstPassReadInAWholeSentence(): void
    {
        $radarr = ScanPhases::of('radarr');
        $reporter = $this->reporter(ScanGates::scan());
        ScanStepFeeds::owe($reporter, ['radarr' => 60.0]);
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $radarr], ScanPhase::mediaInfo());
        $reporter->advanceLane($radarr, 3, 7);
        self::assertSame('Pass 1: all but the unfinished libraries', $this->stage($reporter, 'radarr')->note, 'the running pass keeps its name');
        $reporter->advanceLane($radarr, 7, 7);
        $reporter->endLane($radarr);
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->setParentLane($radarr, 'titles not yet answered');
        $reporter->advanceLane($radarr, 162, 162);
        $reporter->endLane($radarr);
        $reporter->endConcurrentGroup();

        self::assertSame('Radarr read 7 titles in every library but the unfinished ones, then 162 titles not yet answered.', $this->stage($reporter, 'radarr')->note);
    }

    /**
     * A media server lane that ran in a process of its own says what it read on its row as soon as
     * its summary arrives, where its row kept its last note, "Finishing up", until every lane had
     * joined at the end of the scan.
     */
    public function testAMediaServerLaneSaysWhatItReadOnceItsSummaryArrives(): void
    {
        $jellyfin = ScanPhases::of('jellyfin');
        $plex = ScanPhases::of('plex');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $jellyfin, $plex], ScanPhase::mediaInfo());
        $coordinator = (new \ReflectionClass(\App\Library\Scanner\Parallel\ParallelEnrichmentCoordinator::class))->newInstanceWithoutConstructor();
        $coordinator->forwardEvent($reporter, $jellyfin, 'advance', 4, 4, 'finishing up');
        $coordinator->forwardEvent($reporter, $jellyfin, 'end', 0, 0, '');
        $coordinator->forwardEvent($reporter, $jellyfin, 'read', 4, 12, '');
        $coordinator->forwardEvent($reporter, $plex, 'advance', 1, 4, 'titles');

        $row = $this->stage($reporter, 'jellyfin');
        self::assertSame('4 titles, 12 files', $row->figure);
        self::assertStringNotContainsStringIgnoringCase('finishing up', $row->note);
    }

    /** A pass that stopped short says how far it got, beside the pass that finished. */
    public function testAPassThatStoppedShortSaysHowFarItGot(): void
    {
        $sonarr = ScanPhases::of('sonarr');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $sonarr], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($sonarr, 0.9);
        $reporter->advanceLane($sonarr, 900, 1000);
        $reporter->endLane($sonarr);
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->setParentLane($sonarr, 'titles not yet answered');
        $reporter->advanceLane($sonarr, 2, 2);
        $reporter->endLane($sonarr);
        $reporter->endConcurrentGroup();

        self::assertSame('Sonarr read 900 of 1,000 titles found by the file scan, then 2 titles not yet answered.', $this->stage($reporter, 'sonarr')->note);
    }

    /**
     * A pass that notes its work and counts nothing leaves the row the count it took over. A lab
     * scan's Sonarr and Radarr rows ended blank after an owed read pass that found no title.
     */
    public function testAPassThatCountsNothingLeavesTheRowItsEarlierCount(): void
    {
        $radarr = ScanPhases::of('radarr');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $radarr], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($radarr, 0.9);
        $reporter->advanceLane($radarr, 1048, 1058);
        $reporter->endLane($radarr);
        $reporter->endLane(ScanPhase::mediaInfo());

        $reporter->setParentLane($radarr, 'never matched titles');
        $reporter->note('checking never matched titles');
        $reporter->endLane($radarr);
        $reporter->endConcurrentGroup();
        $row = $this->stage($reporter, 'radarr');

        self::assertSame([1048, 1058], [$row->done, $row->total]);
    }

    /**
     * A held lane whose first pass ended waits for media info and says so, with no liveness
     * clause. A lab scan's finished lanes read `still working` while nothing ran.
     */
    public function testAHeldLaneThatEndedItsFirstPassWaitsForMediaInfo(): void
    {
        $radarr = ScanPhases::of('radarr');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $radarr], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($radarr, 0.9);
        $reporter->advanceLane($radarr, 1058, 1058, 'Some Movie');
        $reporter->endLane($radarr);
        $this->clock->advance(65.0);
        $reporter->advanceLane(ScanPhase::mediaInfo(), 5, 10);

        self::assertSame('Radarr reads the rest of its titles once MediaInfo has read the new files.', $this->stage($reporter, 'radarr')->note);
        self::assertSame(StageState::Pending, $this->stage($reporter, 'radarr')->state, 'a waiting lane is not the row doing work');

        // Wave 2 takes one lane at a time, so once media info ends the lane waits for its turn.
        $reporter->endLane(ScanPhase::mediaInfo());
        self::assertSame('Radarr reads the rest of its titles when the steps ahead of it are done.', $this->stage($reporter, 'radarr')->note);

        $reporter->setParentLane($radarr, 'never matched titles');
        self::assertStringNotContainsString('still working', $this->stage($reporter, 'radarr')->note, 'the pass has just started');
        $this->clock->advance(25.0);
        self::assertStringContainsString('still working', $this->stage($reporter, 'radarr')->note, 'the next pass is work');
    }

    /**
     * The lab's first scan: 4,946 files for media info and 141 albums held for wave 2. The
     * lanes end their first pass within a minute, and the bar stays with media info.
     */
    public function testALaneThatEndsItsFirstPassEarlyTakesNoShareAtOnce(): void
    {
        $radarr = ScanPhases::of('radarr');
        $lidarr = ScanPhases::of('lidarr');
        $lanes = [$radarr, ScanPhases::of('sonarr'), $lidarr, ScanPhases::of('plex'), ScanPhases::of('jellyfin'), ScanPhases::of('emby')];
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ...$lanes], ScanPhase::mediaInfo());
        foreach ($lanes as $lane) {
            $reporter->holdLaneAt($lane, 0.89, 141);
        }
        MediaInfoStep::in($reporter)?->size(1800, 3146);
        $reporter->advanceLane(ScanPhase::mediaInfo(), 0, 4946);
        $atStart = $this->listener->last()[1];

        $reporter->advanceLane($radarr, 1058, 1058);
        foreach ($lanes as $lane) {
            $reporter->endLane($lane);
        }
        self::assertSame($atStart, $this->listener->last()[1], 'media info has read nothing yet');

        foreach ([900 => true, 1573 => false] as $files => $audio) {
            for ($file = 0; $file < $files; $file++) {
                $reporter->countFile($audio);
            }
        }
        $reporter->advanceLane(ScanPhase::mediaInfo(), 2473, 4946);
        $halfWay = $this->listener->last()[1];
        $reporter->endLane(ScanPhase::mediaInfo());
        $waveOneDone = $this->listener->last()[1];

        // Media info's 183 s for 1,800 audio and 3,146 video files against 37 s of held albums
        // across Lidarr and the three servers: wave 1 is 83% of the group, and half of it is half
        // of that.
        $band = $reporter->plan()->endPercentOf(ScanPhases::of('emby')) - $atStart;
        self::assertEqualsWithDelta($atStart + $band * 0.416, $halfWay, 1.0);
        self::assertEqualsWithDelta($atStart + $band * 0.832, $waveOneDone, 1.0);

        $reporter->setParentLane($lidarr, 'held albums and new titles', 2);
        $reporter->advance(141, 141);
        self::assertGreaterThan($waveOneDone, $this->listener->last()[1], 'the held pass moves the bar');
    }

    /** Production's first scan: 133,989 media info files and 4,589 held albums. */
    public function testWaveTwoTakesTheShareItsHeldAlbumsTake(): void
    {
        $emby = ScanPhases::of('emby');
        $lanes = [ScanPhases::of('radarr'), ScanPhases::of('sonarr'), ScanPhases::of('lidarr'), ScanPhases::of('plex'), ScanPhases::of('jellyfin'), $emby];
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ...$lanes], ScanPhase::mediaInfo());
        foreach ($lanes as $lane) {
            $reporter->holdLaneAt($lane, 0.75, 4589);
            $reporter->endLane($lane);
        }
        MediaInfoStep::in($reporter)?->size(59_259, 74_730);
        $reporter->advanceLane(ScanPhase::mediaInfo(), 0, 133989);
        $atStart = $this->listener->last()[1];
        $reporter->endLane(ScanPhase::mediaInfo());

        // 6 h 28 min of media info against 1 h 40 min of wave 2.
        $band = $reporter->plan()->endPercentOf($emby) - $atStart;
        self::assertEqualsWithDelta($atStart + $band * 0.795, $this->listener->last()[1], 1.0);
    }

    /**
     * Lidarr's first pass has nothing, since every album is held, and its third finds no
     * never matched title. Its finished row names the one pass that worked.
     */
    public function testAFinishedRowNamesOnlyThePassesThatWorked(): void
    {
        $lidarr = ScanPhases::of('lidarr');
        $radarr = ScanPhases::of('radarr');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $radarr, $lidarr], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($radarr, 0.9);
        $reporter->holdLaneAt($lidarr, 0.0);
        $reporter->advanceLane($radarr, 1058, 1058, 'Some Movie');
        $reporter->endLane($radarr);
        $reporter->endLane($lidarr);
        $reporter->endLane(ScanPhase::mediaInfo());

        $reporter->setParentLane($radarr, 'titles media info added', 2);
        $reporter->setParentLane($radarr, 'never matched titles');
        $reporter->endLane($radarr);
        $reporter->setParentLane($lidarr, 'held albums and new titles', 2);
        $reporter->advance(0, 141);
        self::assertSame('Pass 2 of 3: held albums and new titles', $this->stage($reporter, 'lidarr')->note);
        $reporter->advance(141, 141);
        $reporter->setParentLane($lidarr, 'never matched titles');
        $reporter->endLane($lidarr);

        $radarrRow = $this->stage($reporter, 'radarr');
        self::assertSame([1058, 1058, 'Titles found by the file scan'], [$radarrRow->done, $radarrRow->total, $radarrRow->note]);
        $lidarrRow = $this->stage($reporter, 'lidarr');
        self::assertSame([141, 141, 'Held albums and new titles'], [$lidarrRow->done, $lidarrRow->total, $lidarrRow->note]);
    }

    public function testARowWhosePassesAllWorkedNamesTheLastOfThem(): void
    {
        $plex = ScanPhases::of('plex');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $plex], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($plex, 0.9);
        $reporter->noteLane($plex, 'Videos Anime: 500 of 935 movies');
        $reporter->endLane($plex);
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->setParentLane($plex, 'music', 2);
        $reporter->note('Music: reading the tracks of an artist');
        $reporter->setParentLane($plex, 'titles read during the scan');
        $reporter->note('Series: reading full metadata for matched titles');
        $reporter->endLane($plex);

        self::assertSame('Pass 3 of 3: titles read during the scan, Series: reading full metadata for matched titles', $this->stage($reporter, 'plex')->note);
    }

    /**
     * A media server counts no units, so its finished row keeps what its passes read, as the
     * figure the counter cell shows and not in the note.
     */
    public function testAFinishedMediaServerRowKeepsWhatItRead(): void
    {
        $plex = ScanPhases::of('plex');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $plex], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($plex, 0.9);
        $reporter->noteLane($plex, 'Videos Anime: 500 of 935 movies');
        $reporter->endLane($plex);
        $reporter->endLane(ScanPhase::mediaInfo());
        MediaServerStep::in($reporter, $plex)?->recordRead(1200, 3100);
        $reporter->setParentLane($plex, 'music');
        $reporter->note('Music: 500 of 1,850 tracks');
        MediaServerStep::in($reporter, $plex)?->recordRead(141, 1850);
        $reporter->endLane($plex);

        $closed = $this->stage($reporter, 'plex');
        self::assertSame(['Pass 2 of 2: music', '1,341 titles, 4,950 files'], [$closed->note, $closed->figure]);
        $reporter->endConcurrentGroup();
        $row = $this->stage($reporter, 'plex');
        self::assertSame([null, null, '', '1,341 titles, 4,950 files'], [$row->done, $row->total, $row->note, $row->figure]);
        self::assertSame('1,341 titles, 4,950 files', $row->countLabel());
    }

    /**
     * A recheck's finished row says what the source corrected beside what it read, so a clean
     * source reads none corrected rather than nothing. The note waits until every pass of every
     * source has reported, because a later pass adds to a source's count, and a row that said
     * none corrected before that would say something false while a person reads it.
     */
    public function testARecheckedRowSaysWhatItCorrectedOnceEveryPassReported(): void
    {
        $plex = ScanPhases::of('plex');
        $reporter = $this->reporter(ScanGates::deepScanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $plex], ScanPhase::mediaInfo());
        MediaServerStep::in($reporter, $plex)?->recordRead(1200, 3100);
        $reporter->recordCorrected($plex, 0, 1200);
        $reporter->endLane($plex);
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endConcurrentGroup();
        self::assertSame(['', '1,200 titles, 3,100 files'], [$this->stage($reporter, 'plex')->note, $this->stage($reporter, 'plex')->figure]);

        $reporter->showCorrections();
        self::assertSame('Plex checked 1,200 titles and corrected none.', $this->stage($reporter, 'plex')->note);

        $reporter->recordCorrected($plex, 1234, 1234);
        self::assertSame('Plex checked 2,434 titles and corrected 1,234.', $this->stage($reporter, 'plex')->note);
    }

    /**
     * A recheck's row says in sentences what its closing line says of a source that failed or
     * stopped: how many titles could not be checked, that the rest were not checked when the
     * source stopped answering, and no title checked rather than none corrected when it checked
     * none. Its counter counts the titles the source checked, because "none corrected" or
     * `134 / 134` beside a source that checked none reads as one that checked every title and
     * found nothing wrong.
     */
    public function testARecheckedRowSaysWhatItCouldNotCheckWhenTheSourceStopped(): void
    {
        $tvdb = ScanPhases::of('thetvdb');
        $tmdb = ScanPhases::of('themoviedb');
        $reporter = $this->reporter(ScanGates::deepScanAndUpdate(), ['thetvdb', 'themoviedb']);
        foreach ([$tvdb, $tmdb] as $phase) {
            $reporter->beginPhase($phase, 134);
            $reporter->advance(134, 134);
            $reporter->endPhase();
        }
        $reporter->recordCorrected($tvdb, 1, 24, 14, true);
        $reporter->recordCorrected($tmdb, 0, 12, 12, true);
        $reporter->showCorrections();

        self::assertSame('TVDB checked 10 titles and corrected 1. It could not check 14 titles, and it stopped answering before it checked the rest.', $this->stage($reporter, 'thetvdb')->note);
        self::assertSame([10, 134], [$this->stage($reporter, 'thetvdb')->done, $this->stage($reporter, 'thetvdb')->total]);
        self::assertSame('TMDB checked no title. It could not check 12 titles, and it stopped answering before it checked the rest.', $this->stage($reporter, 'themoviedb')->note);
        self::assertSame([0, 134], [$this->stage($reporter, 'themoviedb')->done, $this->stage($reporter, 'themoviedb')->total]);
        self::assertSame([StageState::Partial, StageState::Partial], [$this->stage($reporter, 'thetvdb')->state, $this->stage($reporter, 'themoviedb')->state], 'a row that could not check every title ends with errors');

        $reporter->recordCorrected($tvdb, 0, 3, 3, false);
        self::assertSame('TVDB checked 10 titles and corrected 1. It could not check 17 titles, and it stopped answering before it checked the rest.', $this->stage($reporter, 'thetvdb')->note);
    }

    /**
     * A step whose source could not check every title, or stopped answering, ends with errors
     * rather than with the check mark, on a plain scan and on a recheck, because a check mark says
     * every check ran without a problem. A step whose pass ran clean keeps its check mark.
     */
    public function testAStepWhoseSourceFailedOrStoppedEndsWithErrors(): void
    {
        $tvdb = ScanPhases::of('thetvdb');
        $tmdb = ScanPhases::of('themoviedb');
        foreach ([ScanGates::scan(), ScanGates::deepScanAndUpdate()] as $gates) {
            $reporter = $this->reporter($gates, ['thetvdb', 'themoviedb']);
            foreach ([$tvdb, $tmdb] as $phase) {
                $reporter->beginPhase($phase, 134);
                $reporter->advance(134, 134);
                $reporter->endPhase();
            }
            $reporter->recordProblems($tvdb, 14, true);
            $reporter->recordProblems($tmdb, 0, false);

            self::assertSame(StageState::Partial, $this->stage($reporter, 'thetvdb')->state);
            self::assertSame(StageState::Done, $this->stage($reporter, 'themoviedb')->state);
        }
    }

    /** A media server lane that could not read every title of its pass ends with errors once its group closes. */
    public function testALaneWhoseServerFailedEndsWithErrors(): void
    {
        $plex = ScanPhases::of('plex');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $plex], ScanPhase::mediaInfo());
        $reporter->recordProblems($plex, 3, false);
        $reporter->endLane($plex);
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endConcurrentGroup();

        self::assertSame(StageState::Partial, $this->stage($reporter, 'plex')->state);
        self::assertSame(StageState::Done, $this->stage($reporter, ScanPhase::mediaInfo()->value)->state);
    }

    /**
     * A source that had nothing in the scope, such as a Lidarr that serves no library of the scan,
     * keeps its row's own note, because "none corrected" would say it checked something.
     */
    public function testARecheckedSourceWithNothingToCheckSaysNothingOfCorrections(): void
    {
        $plex = ScanPhases::of('plex');
        $reporter = $this->reporter(ScanGates::deepScanAndUpdate());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $plex], ScanPhase::mediaInfo());
        $reporter->recordCorrected($plex, 0, 0);
        $reporter->endLane($plex);
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endConcurrentGroup();
        $reporter->showCorrections();

        self::assertStringNotContainsString('corrected', $this->stage($reporter, 'plex')->note);
    }

    /** A lane still reading has no figure yet, so the counter cell stays empty. */
    public function testAMediaServerRowStillReadingHasNoFigure(): void
    {
        $plex = ScanPhases::of('plex');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $plex], ScanPhase::mediaInfo());
        MediaServerStep::in($reporter, $plex)?->recordRead(40, 900);
        $reporter->noteLane($plex, 'Videos Anime: 500 of 935 movies');

        $row = $this->stage($reporter, 'plex');
        self::assertSame(['Videos Anime: 500 of 935 movies', ''], [$row->note, $row->figure]);
    }

    /**
     * A media server's walk inside one library shows its count in the count cell, as the other
     * lanes' counts stand there, and the message keeps the pass and the library. The next library
     * ends the count of the one before.
     */
    public function testAMediaServerWalkShowsItsCountInTheCountCell(): void
    {
        $plex = ScanPhases::of('plex');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $plex], ScanPhase::mediaInfo());
        $reporter->noteLane($plex, 'Music on Plex Music: 149,000 of 296,000 tracks', 0.5, new ProgressCount('Music on Plex Music', 149000, 296000, 'tracks'));

        $row = $this->stage($reporter, 'plex');
        self::assertSame([null, null, 'Music on Plex Music', '149,000 of 296,000 tracks'], [$row->done, $row->total, $row->note, $row->figure]);
        self::assertStringContainsString('149,000 of 296,000 tracks', $this->listener->last()[2], 'the line of the run still names the count');

        $reporter->advanceLane($plex, 1, 3, 'Movies on Plex Music');
        $row = $this->stage($reporter, 'plex');
        self::assertSame(['Movies on Plex Music', ''], [$row->note, $row->figure]);
    }

    /**
     * A wave-2 pass of a media server keeps its name in the message and its walk's count in the
     * count cell, and the read of titles by ID counts its titles there, where Emby's row read
     * `pass 2 of 2: titles read during the scan, titles` with no count.
     */
    public function testAWaveTwoPassOfAMediaServerShowsItsCountInTheCountCell(): void
    {
        $emby = ScanPhases::of('emby');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $emby], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($emby, 0.9);
        $reporter->endLane($emby);
        $reporter->endLane(ScanPhase::mediaInfo());

        $reporter->setParentLane($emby, 'music', 2);
        $reporter->note('Music: 500 of 1,850 tracks', 0.27, new ProgressCount('Music', 500, 1850, 'tracks'));
        $row = $this->stage($reporter, 'emby');
        self::assertSame(['Pass 2 of 3: music, Music', '500 of 1,850 tracks'], [$row->note, $row->figure]);

        $reporter->setParentLane($emby, 'titles read during the scan');
        $reporter->advance(0, 40, 'titles');
        $reporter->advance(10, 40, 'titles');
        $row = $this->stage($reporter, 'emby');
        self::assertSame([null, null, 'Pass 3 of 3: titles read during the scan', '10 of 40 titles'], [$row->done, $row->total, $row->note, $row->figure]);
    }

    /** A sequential media server phase shows its walk's count in the count cell too. */
    public function testASequentialMediaServerWalkShowsItsCountInTheCountCell(): void
    {
        $jellyfin = ScanPhases::of('jellyfin');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase($jellyfin, 4);
        $reporter->advance(1, 4, 'Music on Jellyfin');
        $reporter->note('Music on Jellyfin: 1,000 of 2,000 tracks', 0.5, new ProgressCount('Music on Jellyfin', 1000, 2000, 'tracks'));

        $row = $this->stage($reporter, 'jellyfin');
        self::assertSame([null, null, 'Music on Jellyfin', '1,000 of 2,000 tracks'], [$row->done, $row->total, $row->note, $row->figure]);
    }

    /** A counted row keeps its count, and a figure never joins it. */
    public function testACountedRowCarriesNoFigure(): void
    {
        $sonarr = ScanPhases::of('sonarr');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase($sonarr, 60);
        $reporter->advance(60, 60, 'Some Show');
        $reporter->endPhase();

        $row = $this->stage($reporter, 'sonarr');
        self::assertSame([60, 60, '', ''], [$row->done, $row->total, $row->note, $row->figure]);
    }

    public function testASequentialMediaServerRowKeepsWhatItRead(): void
    {
        $jellyfin = ScanPhases::of('jellyfin');
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase($jellyfin, 4);
        $reporter->advance(4, 4, 'Music');
        MediaServerStep::in($reporter, $jellyfin)?->recordRead(1, 12);
        $reporter->endPhase();

        $row = $this->stage($reporter, 'jellyfin');
        self::assertSame(['', '1 title, 12 files'], [$row->note, $row->figure]);
    }

    /**
     * The music pass walks every album wave 1 held, so it owns the lane's whole wave-2 share and
     * half of its walk is half of that share, while the pass after it takes seconds.
     */
    public function testThePassThatWalksTheHeldAlbumsOwnsTheLanesWholeShare(): void
    {
        $jellyfin = ScanPhases::of('jellyfin');
        $others = [ScanPhases::of('radarr'), ScanPhases::of('sonarr'), ScanPhases::of('lidarr'), ScanPhases::of('plex'), ScanPhases::of('emby')];
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $jellyfin, ...$others], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($jellyfin, 0.5, 2000);
        MediaInfoStep::in($reporter)?->size(0, 3418);
        $reporter->advanceLane(ScanPhase::mediaInfo(), 0, 3418);
        $atStart = $this->listener->last()[1];
        foreach ([$jellyfin, ...$others] as $lane) {
            $reporter->endLane($lane);
        }
        $reporter->endLane(ScanPhase::mediaInfo());
        $waveOneDone = $this->listener->last()[1];

        $reporter->setParentLane($jellyfin, 'music', 2, walksHeldWork: true);
        $reporter->advance(0, 1, 'Music');
        $reporter->note('Music: 925 of 1,850 tracks', 0.5);

        // 3,418 video files are 162 s of media info and 2,000 albums are 162 s of Jellyfin, so wave 1
        // is half the group and half the music walk is a quarter more.
        $band = $reporter->plan()->endPercentOf(ScanPhases::of('emby')) - $atStart;
        self::assertEqualsWithDelta($atStart + $band * 0.5, $waveOneDone, 1.0);
        self::assertEqualsWithDelta($atStart + $band * 0.75, $this->listener->last()[1], 1.0);
    }

    /**
     * A lane far slower than its estimate is sized by its pace, and the lanes still to come by
     * their estimates scaled by how far the lanes so far missed theirs. Plex's held albums here
     * take 31 times their 12.3 s, so its walk moves the bar across most of the band left rather
     * than the half its estimate gives it, and the bar never holds while it does.
     */
    public function testALaneSlowerThanItsEstimateIsSizedByItsPace(): void
    {
        $lidarr = ScanPhases::of('lidarr');
        $plex = ScanPhases::of('plex');
        $jellyfin = ScanPhases::of('jellyfin');
        $others = [ScanPhases::of('radarr'), ScanPhases::of('sonarr'), ScanPhases::of('emby')];
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), $lidarr, $plex, $jellyfin, ...$others], ScanPhase::mediaInfo());
        $reporter->holdLaneAt($lidarr, 0.5, 200);
        $reporter->holdLaneAt($plex, 0.5, 1000);
        $reporter->holdLaneAt($jellyfin, 0.5, 100);
        $reporter->advanceLane(ScanPhase::mediaInfo(), 0, 100);
        foreach ([$lidarr, $plex, $jellyfin, ...$others] as $lane) {
            $reporter->endLane($lane);
        }
        $reporter->endLane(ScanPhase::mediaInfo());

        // Lidarr's 200 albums take the 14.4 s they are estimated at.
        $reporter->setParentLane($lidarr, 'held albums and new titles', 1, walksHeldWork: true);
        for ($album = 20; $album <= 200; $album += 20) {
            $this->clock->advance(1.44);
            $reporter->advance($album, 200);
        }
        $reporter->endLane($lidarr);
        $plexStart = $this->listener->last()[1];

        $reporter->setParentLane($plex, 'music', 1, walksHeldWork: true);
        $reporter->advance(0, 1, 'Music');
        $percents = [];
        for ($tenth = 1; $tenth <= 10; $tenth++) {
            $this->clock->advance(38.0);
            $reporter->note(sprintf('Music: %d of 1,000 albums', $tenth * 100), $tenth / 10);
            $percents[] = $this->listener->last()[1];
        }
        $reporter->endLane($plex);

        $end = $reporter->plan()->endPercentOf(ScanPhases::of('emby'));
        self::assertGreaterThanOrEqual(0.6 * ($end - $plexStart), $this->listener->last()[1] - $plexStart);
        self::assertGreaterThanOrEqual(0.25 * ($end - $plexStart), $percents[4] - $plexStart);
        $sorted = $percents;
        sort($sorted);
        self::assertSame($sorted, $percents);
    }

    private function stage(ScanProgressReporter $reporter, string $key): \App\Core\Progress\Stage
    {
        foreach ($reporter->snapshot()->stages as $stage) {
            if ($stage->key === $key) {
                return $stage;
            }
        }
        self::fail('No stage ' . $key);
    }

    /** An omitted fraction means "no idea" and must leave the bar exactly where it was. */
    public function testALivenessOnlyNoteDoesNotMoveTheBar(): void
    {
        $reporter = $this->reporter(ScanGates::scan());
        $reporter->beginPhase(ScanPhases::of('jellyfin'), 4);
        $reporter->advance(1, 4, 'Music');
        $before = $this->listener->last()[1];

        $reporter->note('forgetting the items the server no longer lists');

        self::assertSame($before, $this->listener->last()[1]);
    }

    /**
     * The media server reads an earlier scan left are priced for the folders the walk reads, so a
     * trigger scan of one folder does not price the first fill of a library whose first scan it
     * does not finish. A walk of every library passes null.
     */
    public function testTheFillIsPricedForTheFoldersTheWalkReads(): void
    {
        $asked = [];
        $estimate = self::createStub(\App\MediaServer\Sync\MediaServerFillEstimate::class);
        $estimate->method('secondsByService')->willReturnCallback(static function (array $services, \App\Library\Scanner\ScanFence $fence) use (&$asked): array {
            $asked[] = $fence->paths();

            return [];
        });
        $logger = self::createStub(LoggerInterface::class);
        $counter = new \App\Library\Scanner\ScanWorkloadCounter(
            self::createStub(\App\Library\Scanner\ScanTitlePathCache::class),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            $estimate,
            new \App\MediaManager\MediaManagerScanSyncs([]),
            self::createStub(\App\Library\Libraries\LibraryFirstScans::class),
            self::createStub(\App\Library\Libraries\UnscannedFileCounter::class),
            self::createStub(\App\Library\Files\LiveFileSnapshotRepository::class),
            new \App\Core\Utils\ResultHandler($logger),
            self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
            self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class),
        );
        foreach ([['/s/Shows/Thirty'], []] as $directories) {
            $reporter = new ScanProgressReporter(ScanPlan::fromGates(ScanGates::scan(), ['plex']), $this->listener, $this->clock, $logger, workloadCounter: $counter);
            $reporter->walksIn($directories);
            $reporter->sizeWalk([], \App\Library\Scanner\LiveFileSnapshot::empty(), 0);
        }

        self::assertSame([['/s/Shows/Thirty'], null], $asked);
    }

    /**
     * A scan that reads the MediaInfo an earlier scan left unread counts those files in the
     * folders it walks before its walk's first slice is sized, so the walk keeps only its own
     * part of the bar. A scan that leaves MediaInfo unread asks nothing.
     */
    public function testTheWalkCountsTheFilesAnEarlierScanLeftWithoutMediaInfo(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        foreach ([true => 1, false => 0] as $reads => $expectedAsks) {
            $asked = [];
            $mediaInfo = self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class);
            $mediaInfo->method('countFilesWithoutMediaInfoUnder')->willReturnCallback(static function (array $directories) use (&$asked): \App\Core\Models\Result {
                $asked[] = $directories;

                return \App\Core\Models\Result::successWithArray(['files' => 20_000, 'audio' => 0]);
            });
            $counter = new \App\Library\Scanner\ScanWorkloadCounter(
                self::createStub(\App\Library\Scanner\ScanTitlePathCache::class),
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
                self::createStub(\App\MediaServer\Sync\MediaServerFillEstimate::class),
                new \App\MediaManager\MediaManagerScanSyncs([]),
                self::createStub(\App\Library\Libraries\LibraryFirstScans::class),
                self::createStub(\App\Library\Libraries\UnscannedFileCounter::class),
                self::createStub(\App\Library\Files\LiveFileSnapshotRepository::class),
                new \App\Core\Utils\ResultHandler($logger),
                self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
                $mediaInfo,
            );
            $listener = new RecordingScanProgressListener();
            $reporter = new ScanProgressReporter(ScanPlan::fromGates(ScanGates::scan(), []), $listener, $this->clock, $logger, new ScanStepCatalog(new MediaInfoReadCosts(8), (bool) $reads), $counter);
            $reporter->beginPhase(ScanPhase::reconcile());
            $reporter->walksIn(['/s/Shows']);
            $reporter->sizeWalk(array_map(static fn(int $i): string => '/s/Shows/Show/' . $i . '.mkv', range(1, 200)), \App\Library\Scanner\LiveFileSnapshot::empty(), 0);
            $this->clock->advance(10.0);
            $reporter->advance(200, 200);
            $reporter->endPhase();

            self::assertCount($expectedAsks, $asked);
            if ($reads) {
                self::assertSame([['/s/Shows']], $asked);
                self::assertLessThan(20, $listener->last()[1], 'The walk took the part of the bar its MediaInfo step needs.');
            }
        }
    }
}

/** A clock the test drives forward, so liveness is provable without sleeping. */
final class FakeMonotonicClock implements MonotonicClock
{
    private float $now = 1000.0;

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }

    #[Override]
    public function now(): float
    {
        return $this->now;
    }
}
