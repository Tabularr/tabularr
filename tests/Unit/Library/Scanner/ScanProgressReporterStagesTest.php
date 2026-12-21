<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Progress\StageState;
use App\Core\Utils\MonotonicClock;
use App\Library\Contracts\ScanProgressListener;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

/**
 * The stage checklist a scan publishes for the monitor.
 *
 * The property under test throughout is that the list describes the PLAN, not the past:
 * every phase the scan will run is present from the first snapshot, including the ones
 * not yet started. That is what a per-file monitor can never do, and the reason a scan
 * gets a checklist rather than an empty file table.
 */
final class ScanProgressReporterStagesTest extends TestCase
{
    /**
     * The readings {@see reporter()}'s clock hands out, in order. A test that cares about
     * durations replaces this before building its reporter; the default is a clock that
     * never moves, which is what every pre-existing test in this file assumes.
     *
     * @var list<float>
     */
    private array $clockReadings = [];

    private function reporter(ScanGates $gates): ScanProgressReporter
    {
        $readings = $this->clockReadings;
        $index = 0;
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(static function () use ($readings, &$index): float {
            if ($readings === []) {
                return 0.0;
            }
            // The last reading repeats once the script runs out: a test scripts the
            // boundaries it cares about, not every internal call, and running dry must
            // not walk the clock backwards.
            $value = $readings[$index] ?? $readings[count($readings) - 1];
            $index++;

            return $value;
        });

        return new ScanProgressReporter(
            ScanPlan::fromGates($gates, ['sonarr', 'plex']),
            self::createStub(ScanProgressListener::class),
            $clock,
            self::createStub(LoggerInterface::class),
        );
    }

    /** Reconcile + mediainfo + Servarr + Plex. */
    private function fullGates(): ScanGates
    {
        return new ScanGates(
            reconcileFiles: true,
            populateMediaInfo: true,
            populateServarr: true,
            populatePlex: true,
        );
    }

    /** A phase left out before it begins has no row, and a phase already begun keeps its row. */
    public function testALeftOutPhaseLeavesTheChecklistBeforeItBegins(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginPhase(ScanPhase::reconcile());
        $reporter->endPhase();

        $reporter->leaveOut([ScanPhases::of('sonarr'), ScanPhase::reconcile()]);

        self::assertSame(
            ['reconcile', 'companions', 'mediainfo', 'plex', 'unlisted', 'merge'],
            array_map(static fn($stage): string => $stage->key, $reporter->snapshot()->stages),
        );
        self::assertSame(StageState::Done, $reporter->snapshot()->stages[0]->state);
    }

    /**
     * A provider whose lane fetches beside the group shows its count while the group runs, before
     * its stage begins, and its stage then starts from that count.
     */
    public function testAProviderLaneShowsItsCountBeforeItsStageBegins(): void
    {
        $gates = new ScanGates(
            reconcileFiles: true,
            populateMediaInfo: true,
            populateServarr: true,
            metadataProviderPasses: ['thetvdb' => \App\MetadataProvider\Models\MetadataProviderPassKind::Changed],
        );
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $reporter = new ScanProgressReporter(
            ScanPlan::fromGates($gates, ['sonarr', 'thetvdb']),
            self::createStub(ScanProgressListener::class),
            $clock,
            self::createStub(LoggerInterface::class),
        );
        $tvdb = ScanPhases::of('thetvdb');
        MetadataProviderStep::runAsLanes($reporter, [$tvdb]);
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo());
        $row = static fn(): \App\Core\Progress\Stage => array_values(array_filter($reporter->snapshot()->stages, static fn($stage): bool => $stage->key === 'thetvdb'))[0];

        self::assertSame(StageState::Pending, $row()->state, 'A lane that has counted nothing waits.');
        MetadataProviderStep::in($reporter, $tvdb)?->advanceLane(300, 800);
        MetadataProviderStep::in($reporter, $tvdb)?->advanceLane(200, 800);
        self::assertSame(StageState::Active, $row()->state);
        self::assertSame([300, 800, 'Tabularr asks TVDB about its titles while the other steps run.'], [$row()->done, $row()->total, $row()->note], 'The count never goes back.');
        $clock->advance(40.0);
        self::assertSame(40_000, $row()->elapsedMs, 'The row times the lane from the group\'s start.');

        $reporter->endConcurrentGroup();
        $reporter->beginPhase($tvdb);
        $reporter->advance(790, 800);
        $clock->advance(5.0);
        $reporter->endPhase();
        self::assertSame([StageState::Done, 790, 800, 45_000], [$row()->state, $row()->done, $row()->total, $row()->elapsedMs]);
    }

    /**
     * A provider's lane that ended its process to wait is drawn as waiting rather than as the row
     * doing work, counts nothing, and says in a whole sentence which media managers and media
     * servers it waits for, by name, until the lane counts again.
     */
    public function testAnEndedProviderLaneWaitsAndNamesWhatItWaitsFor(): void
    {
        $gates = new ScanGates(
            reconcileFiles: true,
            populateMediaInfo: true,
            populateServarr: true,
            metadataProviderPasses: ['thetvdb' => \App\MetadataProvider\Models\MetadataProviderPassKind::Changed],
        );
        $reporter = new ScanProgressReporter(
            ScanPlan::fromGates($gates, ['sonarr', 'thetvdb']),
            self::createStub(ScanProgressListener::class),
            new \Tests\Support\Clock\SettableMonotonicClock(),
            self::createStub(LoggerInterface::class),
        );
        $tvdb = ScanPhases::of('thetvdb');
        MetadataProviderStep::runAsLanes($reporter, [$tvdb]);
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo());
        $row = static fn(): \App\Core\Progress\Stage => array_values(array_filter($reporter->snapshot()->stages, static fn($stage): bool => $stage->key === 'thetvdb'))[0];

        MetadataProviderStep::in($reporter, $tvdb)?->advanceLane(800, 800);
        MetadataProviderStep::in($reporter, $tvdb)?->endLane();
        self::assertSame([StageState::Pending, null, null, 'TVDB waits for Sonarr to answer first.'], [$row()->state, $row()->done, $row()->total, $row()->note]);

        $reporter->endLane(ScanPhases::of('sonarr'));
        self::assertSame('TVDB waits for the steps before it to finish.', $row()->note, 'A source that has answered is not waited for.');

        MetadataProviderStep::in($reporter, $tvdb)?->advanceLane(800, 900);
        self::assertSame([StageState::Active, 800, 900, 'Tabularr asks TVDB about its titles while the other steps run.'], [$row()->state, $row()->done, $row()->total, $row()->note], 'A lane that counts works again.');
    }

    /**
     * A provider's row goes by the short name its scan lane has, so TheTVDB's row reads TVDB
     * beside TMDB, before the scan starts and while it runs.
     */
    public function testAProviderRowGoesByItsLaneName(): void
    {
        $gates = new ScanGates(
            reconcileFiles: true,
            populateMediaInfo: true,
            metadataProviderPasses: [
                'themoviedb' => \App\MetadataProvider\Models\MetadataProviderPassKind::Changed,
                'thetvdb' => \App\MetadataProvider\Models\MetadataProviderPassKind::Changed,
            ],
        );
        $plan = ScanPlan::fromGates($gates, ['themoviedb', 'thetvdb']);
        $live = new ScanProgressReporter($plan, self::createStub(ScanProgressListener::class), new \Tests\Support\Clock\SettableMonotonicClock(), self::createStub(LoggerInterface::class));
        $labels = static fn(\App\Core\Progress\StageSnapshot $snapshot): array => array_column(
            array_map(static fn($stage): array => [$stage->key, $stage->label], $snapshot->stages),
            1,
            0,
        );

        foreach ([ScanProgressReporter::pendingSnapshot($plan), $live->snapshot()] as $snapshot) {
            self::assertSame('TVDB', $labels($snapshot)['thetvdb']);
            self::assertSame('TMDB', $labels($snapshot)['themoviedb']);
        }
    }

    /** The lanes are fixed once the concurrent group opens, so a later leave-out changes nothing. */
    public function testALeaveOutInsideTheConcurrentGroupChangesNothing(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo());

        $reporter->leaveOut([ScanPhases::of('plex')]);

        self::assertTrue($reporter->plan()->includes(ScanPhases::of('plex')));
    }

    /**
     *  The whole point. A checklist is only worth showing if it can say what has NOT
     * happened yet. Otherwise it is a log with ticks on it.
     */
    public function testEveryPlannedPhaseIsPresentBeforeAnyOfThemHasRun(): void
    {
        $snapshot = $this->reporter($this->fullGates())->snapshot();

        self::assertSame(
            ['reconcile', 'companions', 'mediainfo', 'sonarr', 'plex', 'unlisted', 'merge'],
            array_map(static fn($stage): string => $stage->key, $snapshot->stages),
        );
        foreach ($snapshot->stages as $stage) {
            self::assertSame(StageState::Pending, $stage->state, $stage->key . ' has not started');
        }
    }

    /**
     * A lane's note, which the media server and media manager reads write as a phrase in lower case,
     * starts with a capital on the step's row, where it has a line of its own under the step's name.
     */
    public function testALanesNoteStartsWithACapitalOnItsRow(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('plex')], ScanPhase::mediaInfo(), 'starting');
        $reporter->noteLane(ScanPhases::of('plex'), 'reading full metadata: 3 of 10 matched titles');

        self::assertSame('Reading full metadata: 3 of 10 matched titles', $this->byKey($reporter->snapshot())['plex']->note);
    }

    public function testTheRunningPhaseIsActiveAndCarriesItsCounter(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->advance(120, 4000, 'comparing against the database');

        $stages = $this->byKey($reporter->snapshot());

        self::assertSame(StageState::Active, $stages['reconcile']->state);
        self::assertSame(120, $stages['reconcile']->done);
        self::assertSame(4000, $stages['reconcile']->total);
        self::assertSame('Comparing against the database', $stages['reconcile']->note);
        self::assertSame(StageState::Pending, $stages['mediainfo']->state, 'a later phase must not be credited early');
    }

    public function testAFinishedPhaseKeepsItsFinalCounter(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->advance(4000, 4000, 'comparing against the database');
        $reporter->endPhase();

        $stages = $this->byKey($reporter->snapshot());

        self::assertSame(StageState::Done, $stages['reconcile']->state);
        self::assertSame(4000, $stages['reconcile']->done);
        self::assertSame(4000, $stages['reconcile']->total);
        self::assertSame('', $stages['reconcile']->note);
    }

    /**
     *  Skipped is NOT Done, and it is told rather than guessed.
     *
     * A media server that answered from its watermark, or a provider with nothing in
     * scope, did no work. Checking it would make the checklist claim work that never
     * happened, and since a phase with no work is still credited its full share of the
     * percent bar, the bar cannot be used to tell the two apart either.
     */
    public function testAPhaseThatHadNothingToDoIsSkippedNotDone(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginPhase(ScanPhases::of('plex'), 0, 'contacting server');
        $reporter->note('nothing changed, skipping');
        $reporter->endPhase(skipped: true);

        $stages = $this->byKey($reporter->snapshot());

        self::assertSame(StageState::Skipped, $stages['plex']->state);
    }

    public function testAPhaseThatRanIsNotMarkedSkipped(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginPhase(ScanPhases::of('plex'), 0, 'contacting server');
        $reporter->advance(2, 2, 'walking sections');
        $reporter->endPhase();

        self::assertSame(StageState::Done, $this->byKey($reporter->snapshot())['plex']->state);
    }

    /** Lanes run at once, so several rows are legitimately Active together. */
    public function testConcurrentLanesAreAllActiveAndReportSeparately(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('sonarr'), ScanPhases::of('plex')],
            ScanPhase::mediaInfo(),
            'starting',
        );
        $reporter->advanceLane(ScanPhase::mediaInfo(), 300, 34346);
        $reporter->advanceLane(ScanPhases::of('sonarr'), 12, 934);

        $stages = $this->byKey($reporter->snapshot());

        self::assertSame(StageState::Active, $stages['mediainfo']->state);
        self::assertSame(StageState::Active, $stages['sonarr']->state);
        self::assertSame(300, $stages['mediainfo']->done);
        self::assertSame(12, $stages['sonarr']->done);
    }

    public function testAClosedLaneIsDoneWhileTheOthersKeepRunning(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('sonarr')],
            ScanPhase::mediaInfo(),
            'starting',
        );
        $reporter->advanceLane(ScanPhases::of('sonarr'), 5, 10);
        $reporter->endLane(ScanPhase::mediaInfo());

        $stages = $this->byKey($reporter->snapshot());

        self::assertSame(StageState::Done, $stages['mediainfo']->state);
        self::assertSame(StageState::Active, $stages['sonarr']->state);
    }

    /**
     * A lane held for a later pass is not finished, and while it waits for that pass it is not
     * the row doing work either, so it is drawn as waiting and says what for.
     *
     * holdLaneAt() exists because a satellite phase is not finished when its wave-1 lane
     * exits. Wave 2 walks whatever that lane's scope did not cover. Reading such a lane
     * as Done is the checklist version of the bug that once showed five finished lanes
     * for 89 of a 90-minute scan.
     */
    public function testALaneHeldBackForWaveTwoWaitsAndIsNotDone(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('plex')], ScanPhase::mediaInfo(), 'starting');
        $reporter->holdLaneAt(ScanPhases::of('plex'), 0.5);
        $reporter->endLane(ScanPhases::of('plex'));

        $plex = $this->byKey($reporter->snapshot())['plex'];
        self::assertSame(StageState::Pending, $plex->state);
        self::assertSame('Plex reads the rest of its titles once MediaInfo has read the new files.', $plex->note);
    }

    /**
     * Work belonging to no lane. The final merge runs after every lane has closed,
     * and used to display as five "done"s and nothing else for hours.
     */
    public function testGroupTailWorkIsReportedSeparatelyFromTheStages(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('sonarr')], ScanPhase::mediaInfo(), 'starting');
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endLane(ScanPhases::of('sonarr'));
        $reporter->note('reconciling metadata — 42/173');

        $snapshot = $reporter->snapshot();
        $stages = $this->byKey($snapshot);

        self::assertSame('reconciling metadata — 42/173', $snapshot->tail);
        // The tail belongs to no lane: the two that ran stay closed rather than one of
        // them being re-opened to host it, which would rewind that lane's "done" and lie
        // about which phase is running.
        self::assertSame(StageState::Done, $stages['mediainfo']->state);
        self::assertSame(StageState::Done, $stages['sonarr']->state);
        self::assertSame('', $stages['mediainfo']->note);
        self::assertSame('', $stages['sonarr']->note);
    }

    /** A group that ends leaves its members finished, not back at pending. */
    public function testEndingTheGroupLeavesItsMembersDone(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('sonarr')], ScanPhase::mediaInfo(), 'starting');
        $reporter->advanceLane(ScanPhase::mediaInfo(), 7, 9);
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endLane(ScanPhases::of('sonarr'));
        $reporter->endConcurrentGroup();

        $stages = $this->byKey($reporter->snapshot());

        self::assertSame(StageState::Done, $stages['mediainfo']->state);
        self::assertSame(7, $stages['mediainfo']->done);
        self::assertSame(9, $stages['mediainfo']->total);
        self::assertSame(StageState::Done, $stages['sonarr']->state);
    }

    /**
     *  The checklist PUBLISHED when a phase ends already says the phase ended.
     *
     * Not the same claim as {@see testAFinishedPhaseKeepsItsFinalCounter()}, and the
     * difference is the whole bug. What the monitor stores is not this object's state
     * afterwards. It is the snapshot taken DURING the listener's write
     * ({@see \App\Tasks\Execution\Support\TaskProgressReporter::emit()} asks for one on
     * its way past). Publishing before recording the phase as finished therefore stored
     * "still running" underneath a message reading "done". Every phase but the last got
     * corrected by whatever emitted next; the last had no next, so a finished scan's
     * final row sat spinning forever.
     */
    public function testTheChecklistPublishedWhenAPhaseEndsAlreadySaysDone(): void
    {
        [$reporter, $published] = $this->reporterCapturingPublishedSnapshots();
        $reporter->beginPhase(ScanPhases::of('sonarr'), 0, 'contacting server');
        $reporter->advance(18, 18, 'reading full metadata for matched titles');
        $reporter->endPhase();

        $stages = $this->byKey($this->lastPublished($published));

        self::assertSame(StageState::Done, $stages['sonarr']->state);
        self::assertSame(18, $stages['sonarr']->done);
        self::assertSame('', $stages['sonarr']->note);
    }

    /** The same, for the ONE emit that ends a parallel scan. */
    public function testTheChecklistPublishedWhenTheGroupEndsAlreadySaysDone(): void
    {
        [$reporter, $published] = $this->reporterCapturingPublishedSnapshots();
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('sonarr'), ScanPhases::of('plex')],
            ScanPhase::mediaInfo(),
            'starting',
        );
        $reporter->advanceLane(ScanPhase::mediaInfo(), 924, 942);
        $reporter->advanceLane(ScanPhases::of('sonarr'), 18, 18, 'reading full metadata for matched titles');
        $reporter->endLane(ScanPhase::mediaInfo());
        $reporter->endConcurrentGroup();

        // The reported symptom, exactly: five lanes frozen mid-count under a job that
        // had finished, because this emit is the last one a parallel scan makes.
        $stages = $this->byKey($this->lastPublished($published));
        foreach (['mediainfo', 'sonarr', 'plex'] as $key) {
            self::assertSame(StageState::Done, $stages[$key]->state, $key . ' is over when the group is');
            self::assertSame('', $stages[$key]->note);
        }
        self::assertSame(924, $stages['mediainfo']->done);
        self::assertSame(18, $stages['sonarr']->done);
    }

    /**
     * A reporter whose listener grabs the checklist as each line goes out, which is what
     * the task's progress reporter does, and therefore the only thing that can observe
     * the ordering these two tests are about.
     *
     * @return array{0: ScanProgressReporter, 1: \ArrayObject<int, \App\Core\Progress\StageSnapshot>}
     */
    private function reporterCapturingPublishedSnapshots(): array
    {
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturn(0.0);

        /** @var \ArrayObject<int, \App\Core\Progress\StageSnapshot> $published */
        $published = new \ArrayObject();
        $reporter = null;

        $listener = self::createStub(ScanProgressListener::class);
        $listener->method('onScanProgress')->willReturnCallback(
            static function () use (&$reporter, $published): void {
                self::assertInstanceOf(ScanProgressReporter::class, $reporter);
                $published[] = $reporter->snapshot();
            },
        );

        $reporter = new ScanProgressReporter(
            ScanPlan::fromGates($this->fullGates(), ['sonarr', 'plex']),
            $listener,
            $clock,
            self::createStub(LoggerInterface::class),
        );

        return [$reporter, $published];
    }

    /** @param \ArrayObject<int, \App\Core\Progress\StageSnapshot> $published */
    private function lastPublished(\ArrayObject $published): \App\Core\Progress\StageSnapshot
    {
        $lines = $published->getArrayCopy();
        self::assertNotSame([], $lines, 'nothing was published at all');

        return $lines[count($lines) - 1];
    }

    /** The checklist survives a round trip through the column it is stored in. */
    public function testASnapshotSurvivesSerialization(): void
    {
        $reporter = $this->reporter($this->fullGates());
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->advance(7, 9, 'comparing against the database');

        $json = json_encode($reporter->snapshot()->toArray());
        self::assertIsString($json);

        $restored = \App\Core\Progress\StageSnapshot::fromJson($json, $jsonProblem);

        self::assertEquals($reporter->snapshot()->stages, $restored->stages);
    }

    /**
     *  The checklist a run can publish BEFORE it has done anything. The fix for a
     * Monitor button that stayed dead through the longest silence a scan has.
     *
     * The dashboard offers the monitor only to a job that has WRITTEN a checklist, and a
     * checklist is only written when the run emits progress. A scan's first emit and its
     * first reported unit are minutes apart on a large library: `scan()` opens the
     * reconcile phase and then walks the whole tree building a file list before it can
     * count anything. So for exactly the stretch during which someone would go looking
     * for reassurance, the job had published nothing and the button was disabled.
     *
     * A plan does not need the scan to have started, so the whole list can go out with
     * the opening milestone emit, which is what {@see LibraryScanSystemTask} now does.
     */
    public function testAPlanYieldsAChecklistBeforeAnyScanHasStarted(): void
    {
        $plan = ScanPlan::fromGates($this->fullGates(), ['sonarr', 'plex']);

        $snapshot = ScanProgressReporter::pendingSnapshot($plan);

        self::assertFalse($snapshot->isEmpty(), 'an empty snapshot is never written, so the button would stay dead');
        self::assertSame(
            ['reconcile', 'companions', 'mediainfo', 'sonarr', 'plex', 'unlisted', 'merge'],
            array_map(static fn($stage): string => $stage->key, $snapshot->stages),
        );
    }

    /**
     *  The keys and labels have to match the live reporter's exactly. The monitor patches
     * rows BY KEY, so a pre-scan list keyed differently would render rows that the first
     * live event could never update. A checklist frozen at "starting" for the whole run.
     */
    public function testThePreScanChecklistMatchesTheLiveOneRowForRow(): void
    {
        $gates = $this->fullGates();
        $live = $this->reporter($gates)->snapshot();
        $pending = ScanProgressReporter::pendingSnapshot(ScanPlan::fromGates($gates, ['sonarr', 'plex']));

        self::assertSame(
            array_map(static fn($stage): array => [$stage->key, $stage->label], $live->stages),
            array_map(static fn($stage): array => [$stage->key, $stage->label], $pending->stages),
        );
    }

    /**
     * The first phase is shown as running, not waiting. This snapshot is only ever on
     * screen between "the job went running" and "the scan reported its first unit", and
     * for all of that window the first phase is what is actually happening. A list of
     * nothing-has-started would recreate the impression the panel exists to remove.
     */
    public function testThePreScanChecklistShowsTheFirstPhaseAsRunning(): void
    {
        $snapshot = ScanProgressReporter::pendingSnapshot(ScanPlan::fromGates($this->fullGates(), ['sonarr', 'plex']));
        $byKey = $this->byKey($snapshot);

        self::assertSame(StageState::Active, $byKey['reconcile']->state);
        self::assertSame(StageState::Pending, $byKey['mediainfo']->state);
        self::assertSame(StageState::Pending, $byKey['sonarr']->state);
        self::assertSame(StageState::Pending, $byKey['plex']->state);
    }

    /** A plan with no phases has nothing to offer, and must not light the button. */
    public function testAnEmptyPlanYieldsAnEmptyChecklist(): void
    {
        $plan = ScanPlan::fromGates(new ScanGates(), []);

        self::assertTrue($plan->isEmpty());
        self::assertTrue(ScanProgressReporter::pendingSnapshot($plan)->isEmpty());
    }

    // Durations

    /**
     * A phase that is over keeps the figure it ended on. This is the half a reader opens
     * a finished job for, which step took the time, and it is only answerable because
     * the duration is frozen at the boundary rather than recomputed from `now`.
     */
    public function testAFinishedPhaseKeepsTheDurationItEndedOn(): void
    {
        // begin(2 reads: start + lastChange) … end(1 read) … then snapshot() reads on.
        $this->clockReadings = [100.0, 100.0, 142.0, 999.0];
        $reporter = $this->reporter($this->fullGates());

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->endPhase();

        $reconcile = $this->byKey($reporter->snapshot())['reconcile'];
        self::assertSame(42000, $reconcile->elapsedMs);
        self::assertSame('42s', $reconcile->elapsedLabel(), 'and it renders as a duration, not a float');
    }

    /** The row doing work reports a LIVE figure, recomputed on every snapshot. */
    public function testTheRunningPhaseReportsTimeSoFar(): void
    {
        $this->clockReadings = [10.0, 10.0, 70.0];
        $reporter = $this->reporter($this->fullGates());

        $reporter->beginPhase(ScanPhase::reconcile());

        self::assertSame(60000, $this->byKey($reporter->snapshot())['reconcile']->elapsedMs);
    }

    /**
     *  A phase the run never reached has no duration, and `null` is the whole point.
     * `0` would read as "this ran, instantly", which is a different and untrue claim
     * about a step that did not happen.
     */
    public function testAPhaseThatNeverStartedHasNoDuration(): void
    {
        $this->clockReadings = [10.0, 10.0, 70.0];
        $reporter = $this->reporter($this->fullGates());

        $reporter->beginPhase(ScanPhase::reconcile());

        $stages = $this->byKey($reporter->snapshot());
        self::assertNull($stages['mediainfo']->elapsedMs);
        self::assertSame('', $stages['mediainfo']->elapsedLabel());
    }

    /**
     *  An Active row on a run that ENDED is where the run stopped, and its recorded
     * duration is the true one. Recomputing from `now` would grow the number of a phase
     * that has not existed for hours. The timing equivalent of the spinner that used to
     * turn forever on finished jobs.
     */
    public function testAStoppedPhaseDoesNotKeepAccruingTime(): void
    {
        $this->clockReadings = [0.0, 0.0, 30.0, 100000.0];
        $reporter = $this->reporter($this->fullGates());

        $reporter->beginPhase(ScanPhase::reconcile());
        $reporter->endPhase();

        $first = $this->byKey($reporter->snapshot())['reconcile']->elapsedMs;
        $second = $this->byKey($reporter->snapshot())['reconcile']->elapsedMs;

        self::assertSame(30000, $first);
        self::assertSame($first, $second);
    }

    /**
     * @return array<string, \App\Core\Progress\Stage>
     */
    private function byKey(\App\Core\Progress\StageSnapshot $snapshot): array
    {
        $byKey = [];
        foreach ($snapshot->stages as $stage) {
            $byKey[$stage->key] = $stage;
        }

        return $byKey;
    }
}
