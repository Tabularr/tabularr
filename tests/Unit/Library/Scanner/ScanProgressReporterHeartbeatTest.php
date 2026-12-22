<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Library\Contracts\ScanProgressListener;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;

/**
 * The after-publish heartbeat. The hook that lets the parent's own progress double as
 * the signal to go and read the lane children's.
 *
 * What this is defending
 *
 * The lane drain used to be wired to individual callers, so it covered exactly the code
 * paths someone had remembered to wire it into. The two longest stretches were not among
 * them: the final merge (which notes the reporter through `MergeProgress`) and
 * wave 2's satellite walks (whose sync services hold the reporter as a plain
 * `WorkProgressListener` and know nothing about lanes). Both run for many minutes with
 * live children, and for their whole duration nobody read what those children were
 * writing. The exact "it looks hung" symptom, from the exact place the fix had not
 * reached.
 *
 * So the property under test is not "the hook can be called". It is that ANY published
 * line fires it, whatever call shape produced it, because that is what makes the coverage
 * structural rather than a list someone has to keep up to date.
 */
final class ScanProgressReporterHeartbeatTest extends TestCase
{
    private function reporter(): ScanProgressReporter
    {
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturn(0.0);

        return new ScanProgressReporter(
            ScanPlan::fromGates(
                new ScanGates(
                    reconcileFiles: true,
                    populateMediaInfo: true,
                    populateServarr: true,
                    populatePlex: true,
                ),
                ['sonarr', 'plex'],
            ),
            self::createStub(ScanProgressListener::class),
            $clock,
            self::createStub(LoggerInterface::class),
        );
    }

    public function testASequentialAdvanceFiresTheHeartbeat(): void
    {
        $beats = 0;
        $reporter = $this->reporter();
        $reporter->setPublishHeartbeat(static function () use (&$beats): void {
            $beats++;
        });

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $reporter->advance(1, 100);
        $reporter->advance(2, 100);

        self::assertSame(3, $beats, 'the phase opening publishes too, so three lines means three beats');
    }

    /**
     *  A bare `note()` is the shape the merge and every uncountable sweep use. The
     * stretches that were silent. If anything here regresses, it will be this.
     */
    public function testANoteFiresTheHeartbeat(): void
    {
        $beats = 0;
        $reporter = $this->reporter();
        $reporter->beginPhase(ScanPhase::mediaInfo(), 0, 'starting');
        $reporter->setPublishHeartbeat(static function () use (&$beats): void {
            $beats++;
        });

        $reporter->note('merging metadata — 3/42');

        self::assertSame(1, $beats);
    }

    public function testGroupModeNotesAndLaneEventsFireTheHeartbeat(): void
    {
        $beats = 0;
        $reporter = $this->reporter();
        $reporter->beginConcurrentGroup(
            [ScanPhase::mediaInfo(), ScanPhases::of('radarr'), ScanPhases::of('plex')],
            ScanPhase::mediaInfo(),
        );
        $reporter->setPublishHeartbeat(static function () use (&$beats): void {
            $beats++;
        });

        // The parent's own line, then a child's forwarded event: both are publishes, so
        // both are chances to hear from the lanes.
        $reporter->note('reconciling music tags — 12,400 examined');
        $reporter->advanceLane(ScanPhases::of('plex'), 3, 9, 'walking Music');

        self::assertSame(2, $beats);
    }

    /**
     *  The re-entrancy property, and the reason the hook needs no throttle of its own.
     *
     * A heartbeat exists to let the lane drain run, and a drain publishes lane events,
     * which land right back here. The recursion terminates because the drain stamps its
     * interval clock BEFORE it runs, so its own re-entry hits that guard and returns;
     * this test stands in for that with a one-shot latch and asserts the reporter neither
     * suppresses the nested publish nor loops on it.
     */
    public function testAHeartbeatThatItselfPublishesDoesNotRecurseForever(): void
    {
        $beats = 0;
        $reporter = $this->reporter();
        $reporter->beginConcurrentGroup([ScanPhase::mediaInfo(), ScanPhases::of('plex')], ScanPhase::mediaInfo());
        $reporter->setPublishHeartbeat(static function () use (&$beats, $reporter): void {
            $beats++;
            // Stands in for the real drain's interval guard: the first beat does the
            // work, and the beat its own publish triggers finds the guard closed and
            // returns. If the reporter looped instead, this would never come back.
            if ($beats > 1) {
                return;
            }
            $reporter->advanceLane(ScanPhases::of('plex'), 1, 4, 'walking Movies');
        });

        $reporter->note('reconciling metadata');

        self::assertSame(2, $beats, 'the note beat once, and the lane event it triggered beat once');
    }

    /**
     * Per-run state: a scan that hands its reporter back must be able to detach, or the
     * next pass keeps calling into a closure over children that are gone.
     */
    public function testClearingTheHeartbeatStopsIt(): void
    {
        $beats = 0;
        $reporter = $this->reporter();
        $reporter->setPublishHeartbeat(static function () use (&$beats): void {
            $beats++;
        });
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        self::assertSame(1, $beats);

        $reporter->setPublishHeartbeat(null);
        $reporter->advance(1, 100);

        self::assertSame(1, $beats, 'no beat after detaching');
    }

    /** The reporter passes a line that changes the work on to a listener that writes lines at once. */
    public function testALineThatChangesTheWorkReachesTheListenersWriter(): void
    {
        $listener = new class implements ScanProgressListener, \App\Core\Progress\LineChangeListener {
            public int $written = 0;

            public function onScanProgress(ScanPhase $phase, int $percent, string $message, ?\App\Core\Progress\ProgressCount $checked = null): void {}

            public function writeNextLine(): void
            {
                $this->written++;
            }
        };
        $clock = self::createStub(MonotonicClock::class);
        $reporter = new ScanProgressReporter(ScanPlan::fromGates(new ScanGates(reconcileFiles: true), []), $listener, $clock, self::createStub(LoggerInterface::class));

        $reporter->writeNextLine();

        self::assertSame(1, $listener->written);
    }

    /**
     * A step's opening line is asked to be written at once, before it goes to the listener, because
     * the step's first work may call nothing for a while and the line the step before ended with
     * falls within the cadence of this one.
     */
    public function testAStepsOpeningLineIsWrittenAtOnce(): void
    {
        $listener = new class implements ScanProgressListener, \App\Core\Progress\LineChangeListener {
            /** @var list<string> */
            public array $events = [];

            public function onScanProgress(ScanPhase $phase, int $percent, string $message, ?\App\Core\Progress\ProgressCount $checked = null): void
            {
                $this->events[] = 'line';
            }

            public function writeNextLine(): void
            {
                $this->events[] = 'write the next line at once';
            }
        };
        $clock = self::createStub(MonotonicClock::class);
        $reporter = new ScanProgressReporter(ScanPlan::fromGates(new ScanGates(reconcileFiles: true), []), $listener, $clock, self::createStub(LoggerInterface::class));

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list');

        self::assertSame(['write the next line at once', 'line'], $listener->events);
    }
}
