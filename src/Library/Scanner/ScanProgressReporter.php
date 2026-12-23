<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Progress\ChangeCountListener;
use App\Core\Progress\LineChangeListener;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Library\Contracts\ScanProgressListener;
use App\Library\Scanner\Progress\ScanInterlude;
use App\Library\Scanner\Progress\ScanLaneGroup;
use App\Library\Scanner\Progress\ScanStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\Progress\ScanStepHost;
use App\Library\Scanner\Progress\ScanTimeline;
use App\Library\Scanner\Progress\ScanWork;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use Override;

/**
 * The per-scan progress state: which step is running, how far into it the run is, and what that
 * means as one overall percent and one human line.
 *
 * It is handed to the enrichment services as a {@see WorkProgressListener}, which it implements
 * against the running step, so a service loops and calls `advance()` without knowing anything
 * about scans, steps or percentages.
 *
 * It knows no step by name. Each step of the plan is a {@see ScanStep} of its own, made by
 * {@see ScanStepCatalog}, which declares its work in seconds from its own costs and says how far
 * through it it is, and a caller that tells a step something step-specific asks for it with
 * {@see step()}. The bar of a scan that walks the files is spent by time once the walk's first
 * slice returns, {@see sizeWalk()}: {@see ScanTimeline} sums the steps' predicted and earned
 * seconds over the plan, with the steps that run at the same time as the lanes of one
 * {@see ScanLaneGroup}, and the bar is the time earned over the time predicted. On a large library's
 * first scans, one walk whole and one in 12 slices with the media servers' count, it stays within
 * 3 and 5 points of the elapsed time, and on its Scan & Update within 2. Every other scan shape
 * spends {@see ScanPlan}'s weights.
 *
 * The message carries a liveness suffix, because long stretches of a scan have no countable
 * units, such as building the file list, an API-bound Servarr page or a Plex section walk. Once
 * the current step has gone {@see LIVENESS_AFTER_SECONDS} without a change, the line says how
 * long it has been running, so a run that is working without counting still ticks.
 *
 * An instance is per-scan and short-lived, because {@see LibraryScanner} builds one at the top
 * of `scan()`, so no state survives into the next scan on a long-lived FrankenPHP worker.
 */
final class ScanProgressReporter implements WorkProgressListener, ChangeCountListener, LineChangeListener, ScanStepHost
{
    /**
     * How long a step may go without its unit count changing before the message starts reporting
     * elapsed time. It is short enough that a scan which looks stalled proves itself alive
     * quickly, and long enough that a healthy fast step never shows the suffix.
     */
    private const int LIVENESS_AFTER_SECONDS = 20;

    /**
     * Every step the scan has made, keyed by phase value, those of the plan made at the start in
     * its order and any other the first time it is asked for.
     *
     * @var array<string, ScanStep>
     */
    private array $steps = [];

    /**
     * {@see steps()} as it stands, kept between calls because the bar asks for it several times a
     * publish, and dropped when a step is made or the plan leaves one out.
     *
     * @var list<ScanStep>|null
     */
    private ?array $orderedSteps = null;

    private readonly ScanWork $work;

    private readonly ScanTimeline $timeline;

    /** The sequential step running now, or null between steps and while a group is open. */
    private ?ScanStep $current = null;

    /** The step last begun, whose counts {@see currentCounts()} gives. */
    private ?ScanStep $counted = null;

    /** The open concurrent group, or null. */
    private ?ScanLaneGroup $group = null;

    /** When the current step or group started, which the liveness suffix measures from. */
    private float $phaseStartedAt = 0.0;

    /** When the line's count or note last changed. */
    private float $lastChangeAt = 0.0;

    /** The furthest plan position begun, from 0. A step before it that never began ran no time. */
    private int $reachedIndex = -1;

    /**
     * The row that runs inside a step without being one of the plan's, or null on a scan that has
     * shown none. See {@see beginInterlude()}.
     */
    private ?ScanInterlude $interlude = null;

    /**
     * Whether every pass of every source has reported what it corrected, which
     * {@see showCorrections()} says. Until then no row says what it corrected, because a later pass
     * adds to a source's count.
     */
    private bool $correctionsShown = false;

    /**
     * Run after every line this reporter publishes, or null when nobody is listening.
     *
     * It is the hook that makes the parent saying something and the children getting a chance to
     * speak one event. A lane drain hung off individual callers covers only the steps someone
     * remembered to wire, and the stretches where the parent is busiest with its own uncounted
     * work, the final merge and wave 2's satellite walks, are the ones where it wired nothing and
     * three live children went unread for minutes. Attached here, every note, every advance and
     * every lane event is a heartbeat. See
     * {@see \App\Library\Scanner\ScanEnrichmentRunner::drainLaneEventsIfDue()}, which owns the
     * pacing. It is re-entrant and safe, because the drain stamps its clock before it runs.
     */
    private ?\Closure $publishHeartbeat = null;

    public function __construct(
        private ScanPlan                      $plan,
        private readonly ScanProgressListener $listener,
        private readonly MonotonicClock       $clock,
        private readonly LoggerInterface      $logger,
        private readonly ScanStepCatalog      $catalog = new ScanStepCatalog(),
        private readonly ?ScanWorkloadCounter $workloadCounter = null,
    ) {
        $this->work = new ScanWork();
        $this->timeline = new ScanTimeline();
        $this->timeline->attach($this);
        foreach ($plan->phases as $phase) {
            $this->step($phase);
        }
    }

    // What a step asks of its scan.

    #[Override]
    public function now(): float
    {
        return $this->clock->now();
    }

    #[Override]
    public function plan(): ScanPlan
    {
        return $this->plan;
    }

    #[Override]
    public function work(): ScanWork
    {
        return $this->work;
    }

    #[Override]
    public function step(ScanPhase $phase): ScanStep
    {
        $step = $this->steps[$phase->value] ?? null;
        if ($step === null) {
            $step = $this->catalog->stepFor($phase);
            $step->attach($this);
            $this->steps[$phase->value] = $step;
            $this->orderedSteps = null;
        }

        return $step;
    }

    #[Override]
    public function steps(): array
    {
        if ($this->orderedSteps !== null) {
            return $this->orderedSteps;
        }
        $steps = [];
        foreach ($this->plan->phases as $phase) {
            $steps[$phase->value] = $this->step($phase);
        }
        foreach ($this->steps as $key => $step) {
            $steps[$key] ??= $step;
        }
        $this->orderedSteps = array_values($steps);

        return $this->orderedSteps;
    }

    #[Override]
    public function isCurrent(ScanStep $step): bool
    {
        return $this->current === $step;
    }

    #[Override]
    public function runningInterlude(): ?ScanInterlude
    {
        return $this->interlude !== null && $this->interlude->isRunning() ? $this->interlude : null;
    }

    #[Override]
    public function inFirstPass(ScanStep $step): bool
    {
        return $this->group !== null && $this->group->inFirstPass($step->phase);
    }

    /**
     * One memory reading per step boundary, logged so it is present when a scan dies rather than
     * enabled afterwards against a reproduction. A scan is several steps long inside one worker
     * process, and PHP's fatal names only the allocation that crossed the line, so a step that
     * ends with a peak far above its own start is the step that grew it. `memory_limit` is logged
     * too, because the ceiling is the scan task's own `memory_limit_mb` option, applied by
     * {@see \App\Tasks\Execution\WorkerMemoryLimit}.
     */
    private function logMemory(ScanPhase $phase, string $boundary): void
    {
        $this->logger->debug(sprintf(
            'phase=%s %s: arena=%s peak=%s limit=%s',
            $phase->value,
            $boundary,
            $this->megabytes(memory_get_usage()),
            $this->megabytes(memory_get_peak_usage()),
            (string) ini_get('memory_limit'),
        ), LogChannel::SCAN_MEMORY);
    }

    private function megabytes(int $bytes): string
    {
        return sprintf('%.1f MB', $bytes / 1048576);
    }

    /**
     * The count of the step last begun as [done, total], which {@see ChangedFolderProgress} reads
     * off the walk of the changed folders to show it on the scan's own row.
     *
     * @return array{int, int}
     */
    public function currentCounts(): array
    {
        return $this->counted === null ? [0, 0] : [$this->counted->done, $this->counted->total];
    }

    /**
     * Drops steps that have not begun from the plan, so the checklist, the bar and the lanes read
     * the plan without them. It applies before the concurrent group opens, and a step that has
     * begun, or one at or before the furthest begun, stays.
     *
     * @param list<ScanPhase> $phases
     */
    public function leaveOut(array $phases): void
    {
        if ($this->group !== null) {
            return;
        }
        $leftOut = array_values(array_filter(
            $phases,
            fn(ScanPhase $phase): bool => $this->plan->positionOf($phase) - 1 > $this->reachedIndex
                && ($this->steps[$phase->value] ?? null)?->startedAt === null,
        ));
        if ($leftOut === []) {
            return;
        }
        $this->plan = $this->plan->without($leftOut);
        $this->orderedSteps = null;
        foreach ($leftOut as $phase) {
            ($this->steps[$phase->value] ?? null)?->leaveOut();
        }
        $this->publish();
    }

    /**
     * Attaches the after-publish hook, or clears it. It is per-run, and the caller clears it in
     * the same `finally` that tears down whatever it points at.
     */
    public function setPublishHeartbeat(?\Closure $heartbeat): void
    {
        $this->publishHeartbeat = $heartbeat;
    }

    /**
     * Enters a step. `$total` may be 0 when the size is not yet known, and the step then holds at
     * its start boundary until {@see advance()} supplies one.
     */
    public function beginPhase(ScanPhase $phase, int $total = 0, string $detail = ''): void
    {
        $step = $this->step($phase);
        $this->current = $step;
        $this->counted = $step;
        $step->done = 0;
        $step->total = max(0, $total);
        $step->detail = $detail;
        $step->walk = null;
        $step->within = 0.0;
        $this->phaseStartedAt = $this->clock->now();
        $this->lastChangeAt = $this->phaseStartedAt;
        $step->changedAt = $this->phaseStartedAt;
        $step->startedAt ??= $this->phaseStartedAt;
        $this->reachedIndex = max($this->reachedIndex, $this->plan->positionOf($phase) - 1);
        $this->logMemory($phase, 'begin');
        // A step's opening line is written at once, because the step's first work, such as a
        // request to a server or a walk of the library, may call nothing for a while, and the line
        // the step before ended with falls within the cadence of this one.
        $this->writeNextLine();
        $this->publish();
    }

    // What the walk found, which every step sizes itself by.

    /**
     * Asks the media servers how many files the scope's unscanned folders hold beyond what the
     * database holds, before a sliced walk reaches them, and returns that count. `$directories`
     * is the scope, and [] means every library. See {@see expectWalk()}.
     *
     * @param list<string> $directories
     */
    public function expectWalkIn(array $directories): int
    {
        if ($this->workloadCounter === null) {
            return 0;
        }
        [$files, $audioFiles] = $this->workloadCounter->unscannedFiles($directories);
        $this->expectWalk($files, $audioFiles);

        return $files;
    }

    /**
     * Notes the folders the walk reads, `$directories`, where [] means every library, so the
     * price of the reads an earlier scan left leaves out a library whose first scan this walk
     * does not finish. `$givenNoPaths` says the scan was given no paths, which keeps it a scan of
     * every library for those reads, as {@see \App\Library\ValueObjects\ScanScope::$givenNoPaths}
     * says.
     *
     * @param list<string> $directories
     */
    public function walksIn(array $directories, bool $givenNoPaths = false): void
    {
        $this->work->walkRoots = $directories === [] ? null : $directories;
        $this->work->givenNoPaths = $givenNoPaths;
    }

    /**
     * Asks the database how many titles of each kind the scope holds, which size a forced pass,
     * as Scan & Update and a deep scan run. `$directories` is the scope, and [] means every
     * library. A scan with no forced pass asks nothing.
     *
     * @param list<string> $directories
     */
    public function countTitlesIn(array $directories): void
    {
        if ($this->workloadCounter === null || !$this->plan->spendsByTime || !$this->plan->forcesAny()) {
            return;
        }
        $this->work->knownTitles = $this->workloadCounter->titlesInScope($directories);
    }

    /**
     * Sizes a forced pass by the titles of each kind the database holds in the scope, keyed by
     * {@see \App\Config\Model\MediaKind} value. See {@see countTitlesIn()}.
     *
     * @param array<string, int> $titles
     */
    public function expectTitles(array $titles): void
    {
        $this->work->knownTitles = array_map(static fn(int $count): int => max(0, $count), $titles);
    }

    /**
     * Sizes the slices a sliced walk has yet to reach: `$newFiles` new media files the media
     * servers count in the scope, of which `$newAudioFiles` are music.
     */
    public function expectWalk(int $newFiles, int $newAudioFiles): void
    {
        $this->work->expectedNewFiles = max(0, $newFiles);
        $this->work->expectedNewAudioFiles = min($this->work->expectedNewFiles, max(0, $newAudioFiles));
    }

    /**
     * Sizes a scan that walks by what one slice's walk found: `$files` are the slice's walked
     * files, `$known` the database's files in its scope, `$unwalkedFiles` the planner's count for
     * the slices after it, `$slicesLeft` their number, and `$emptySlicesLeft` those of them the
     * database holds no file in. Before the first slice each step is asked what it owes beyond
     * the walk's new files, and the reads an earlier scan left and the media managers' paces are
     * counted. From the first call the bar is spent by time. Any other scan shape ignores it.
     *
     * @param array<string> $files
     */
    public function sizeWalk(array $files, LiveFileSnapshot $known, int $unwalkedFiles, int $slicesLeft = 0, int $emptySlicesLeft = 0): void
    {
        $counter = $this->workloadCounter;
        if ($counter === null || !$this->plan->spendsByTime) {
            return;
        }
        $this->writeNextLine();
        $this->note('counting the new titles');
        if (!$this->work->walkReturned()) {
            foreach ($counter->fillSeconds($this->plan, $this->work->walkRoots, $this->work->givenNoPaths) as $phase => $seconds) {
                $owing = ScanPhase::tryFrom($phase);
                if ($owing !== null) {
                    $this->step($owing)->owe($seconds);
                }
            }
            foreach ($counter->readPaces($this->plan) as $phase => $pace) {
                $reading = ScanPhase::tryFrom($phase);
                if ($reading !== null) {
                    $this->step($reading)->readAt($pace);
                }
            }
            foreach ($this->steps() as $step) {
                $step->askBeforeFirstSize($counter);
            }
        }
        $this->sizeWorkload($counter->count($files, $known, $unwalkedFiles), $slicesLeft, $emptySlicesLeft);
    }

    /**
     * Sizes a scan that walks by one slice's counted workload, with the slices still to walk as
     * {@see sizeWalk()} counts them. Every step of the plan is sized for the whole walk, the slices
     * still to walk included. A step whose own count has sized it keeps that size.
     */
    public function sizeWorkload(ScanWorkload $slice, int $slicesLeft = 0, int $emptySlicesLeft = 0): void
    {
        if (!$this->plan->spendsByTime) {
            return;
        }
        $whole = $this->work->addSlice($slice, $slicesLeft, $emptySlicesLeft);
        foreach ($this->steps() as $step) {
            $step->walkSlice($slice);
        }
        foreach ($this->steps() as $step) {
            $step->resize($whole, $this->plan->includes($step->phase));
        }
    }

    /** Whether the bar is spent by time, which a walking scan's is once its walk returns. */
    private function spendsByTime(): bool
    {
        return $this->work->walkReturned();
    }

    /**
     * Counts one file the walk's comparison or media info has finished, at its class's cost, on
     * the running step, or on the parent's own lane in wave 1. It publishes nothing, because it
     * runs once per file and the caller's own advance publishes.
     */
    public function countFile(bool $audio): void
    {
        if ($this->current !== null) {
            $this->current->countFile($audio);

            return;
        }
        $parent = $this->group?->parentLane();
        if ($this->group !== null && !$this->group->hasOpenPasses() && $parent !== null) {
            $this->step($parent)->countFile($audio);
        }
    }

    /**
     * Progress within the current step. It is called from inside the services' hot loops, and
     * the downstream {@see \App\Tasks\Execution\Support\TaskProgressReporter} owns write
     * coalescing, so this stays a cheap format and forward.
     */
    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        if ($this->group !== null) {
            $parent = $this->group->parentLane();
            if ($parent !== null && $this->group->hasOpenPass($parent)) {
                $this->advanceLanePass($parent, $done, $total, $detail);
            } elseif ($parent !== null) {
                $this->advanceLane($parent, $done, $total, $detail);
            }

            return;
        }

        $step = $this->current;
        if ($step === null) {
            return;
        }

        [$detail, $step->walk] = $step->walkOfAdvance($done, $total, $detail, $step->walk);

        // An empty `$detail` leaves the existing one in place, so it is not a change and must not
        // reset the liveness clock, or a service that keeps calling advance() with the same
        // numbers would suppress the still working suffix for good.
        $newDetail = $detail !== '' ? $detail : $step->detail;
        $changed = $done !== $step->done || $newDetail !== $step->detail;

        if ($done !== $step->done) {
            // A new unit started, so whatever fraction described the old one is spent.
            $step->within = 0.0;
        }
        $total = $step->countedTotal($done, $total);
        $step->done = max(0, $done);
        if ($total > 0) {
            $step->total = $total;
            $step->sizeByCount($total);
        }
        $step->detail = $newDetail;
        if ($changed) {
            $this->lastChangeAt = $this->clock->now();
            $step->changedAt = $this->lastChangeAt;
        }
        $this->publish();
    }

    /**
     * Replaces the current step's description without touching the unit counts, for the
     * uncountable stretches inside a step such as building the file list or reconciling music
     * tags. The liveness clock restarts, because this is observable movement.
     */
    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        if ($this->group !== null) {
            // A note belongs to the parent's lane only while that lane is open. Once it has closed
            // the caller is doing the group's tail work, the final merge, which a four-hour merge
            // once showed as five finished lanes and nothing else.
            $parent = $this->group->parentLane();
            if ($parent !== null && $this->group->parentLaneIsOpen()) {
                $this->noteLane($parent, $detail, $unitFraction, $count);

                return;
            }
            $this->group->setTail($detail);
            $this->lastChangeAt = $this->clock->now();
            $this->publishGroup();

            return;
        }

        $step = $this->current;
        if ($step === null) {
            return;
        }
        $step->detail = $detail;
        $step->walk = $count;
        $step->within = max($step->within, min(1.0, max(0.0, $unitFraction)));
        $this->lastChangeAt = $this->clock->now();
        $step->changedAt = $this->lastChangeAt;
        $this->publish();
    }

    /** The next line goes to the listener's own writer at once, when the listener has one. */
    #[Override]
    public function writeNextLine(): void
    {
        if ($this->listener instanceof LineChangeListener) {
            $this->listener->writeNextLine();
        }
    }

    /** The running step's count of what it changed, which a source tells the steps priced by it. */
    #[Override]
    public function countChanged(int $changed, int $checked): void
    {
        $this->current?->countChanges($changed, $checked);
    }

    /**
     * Marks the current step complete, moving the bar to that step's boundary so a skipped or
     * instant step after it never appears to go backwards.
     *
     * `$skipped` records that the step was reached and had nothing to do, such as a provider
     * whose scope was empty or a media server unchanged since its watermark. It changes no
     * arithmetic, and the checklist says the step was skipped rather than check a box for work
     * that never happened. It is passed in rather than inferred, because the only honest source
     * for there being nothing here is the code that looked.
     *
     * The step stops being current before the line goes out, because the listener's write stores
     * the checklist and asks this object for a {@see snapshot()} on its way, and a checklist taken
     * while the step was still current read active underneath a message reading done, which left
     * the last row of a finished scan spinning.
     */
    public function endPhase(bool $skipped = false): void
    {
        $step = $this->current;
        if ($step === null) {
            return;
        }
        $phase = $step->phase;
        $step->skipped = $skipped;
        $step->finished = true;
        $step->finishedCounts = $step->finishedCountsOf($step->done, $step->total, $step->detail);
        $step->recordElapsed($this->clock->now());
        $percent = $this->spendsByTime()
            ? $this->timePercent($this->isLastPhase($phase))
            : $this->plan->endPercentOf($phase);
        // Composed while the step's counts are still current, because the sentence reports what
        // the step did and its count.
        $message = $this->completionMessage($step);
        $checked = $step->checkedCount();

        $this->current = null;
        $step->detail = '';

        $this->listener->onScanProgress($phase, $percent, $message, $checked);
        $this->logMemory($phase, 'end');
    }

    // The checklist.

    /**
     * The run's whole checklist as it stands, built from the plan, so every step a scan is going
     * to take is on screen from the first emit, including the ones still pending. It is called
     * only on a real flush, see {@see \App\Tasks\Execution\Support\TaskProgressReporter::emit()}.
     */
    public function snapshot(): StageSnapshot
    {
        $stages = [];
        // An interlude that goes over files again shows its row after the last step that goes
        // over files.
        $interlude = $this->interludeStage();
        foreach ($this->plan->phases as $phase) {
            $step = $this->step($phase);
            if ($interlude !== null && !$step->goesOverFiles()) {
                $stages[] = $interlude;
                $interlude = null;
            }
            $state = $this->stateOf($phase);
            [$done, $total, $note, $figure] = $this->countsFor($step);
            // A waiting step's time runs on, so it is read before the row is drawn as waiting.
            $elapsedMs = $this->elapsedMsFor($step, $state);
            if (($state === StageState::Done || $state === StageState::Partial) && $this->correctionsShown) {
                [$done, $note] = $step->withCorrected($done, $note);
            }
            $waitsFor = $state === StageState::Active ? $this->waitSentence($step) : '';
            if ($waitsFor !== '') {
                // A step that waits is not the row doing work, so it is drawn as waiting, and its
                // note says what for.
                $state = StageState::Pending;
                $note = $waitsFor;
            } elseif ($state === StageState::Active) {
                $note = $this->withStageLiveness($step, $note);
            }
            $stages[] = self::stageFor($phase, $state, $done, $total, $note, $figure)
                ->withElapsedMs($elapsedMs);
        }
        if ($interlude !== null) {
            $stages[] = $interlude;
        }

        return new StageSnapshot($stages, $this->group?->tailText() ?? '');
    }

    /** What an active step waits for, as a sentence its row shows in place of its note, or '' for a step that is working. */
    private function waitSentence(ScanStep $step): string
    {
        $sentence = $step->waitSentence();
        if ($sentence !== '') {
            return $sentence;
        }

        return $this->group?->waitSentence($step->phase) ?? '';
    }

    /**
     * An active row's note with how long the step has gone without a change, once that passes
     * {@see LIVENESS_AFTER_SECONDS}, so a row whose count sits still for an hour says it is still
     * working and since when, rather than looking stopped.
     */
    private function withStageLiveness(ScanStep $step, string $note): string
    {
        $changedAt = $step->changedAt;
        if ($changedAt === null) {
            return $note;
        }
        $quietFor = $this->clock->now() - $changedAt;
        if ($quietFor < self::LIVENESS_AFTER_SECONDS) {
            return $note;
        }
        $clause = self::stillWorking($this->elapsed($quietFor));

        return $note === '' ? $clause : self::ended(self::capitalized($note)) . ' ' . $clause;
    }

    /** The sentence a row whose count has sat still for `$elapsed` adds to its note. */
    private static function stillWorking(string $elapsed): string
    {
        return 'It is still working, and its count last changed ' . $elapsed . ' ago.';
    }

    /**
     * A row's note starting with a capital. The media server and media manager reads write their
     * notes as phrases in lower case, because the live line joins them to other text, and the row
     * shows each one on a line of its own under the step's name.
     */
    private static function capitalized(string $note): string
    {
        $note = trim($note);

        return $note === '' ? '' : mb_strtoupper(mb_substr($note, 0, 1)) . mb_substr($note, 1);
    }

    /** The note with a period at its end, so a sentence can follow it. */
    private static function ended(string $note): string
    {
        return $note === '' || in_array(substr($note, -1), ['.', '!', '?'], true) ? $note : $note . '.';
    }

    /**
     * Lets every finished row of a recheck say what its source corrected, once every pass of
     * every source has reported. The scan calls it before its final merge.
     */
    public function showCorrections(): void
    {
        $this->correctionsShown = true;
    }

    /**
     * Adds what one pass of a recheck corrected to the step's total, which its finished row then
     * says beside what it read. See {@see ScanStep::recordCorrected()}.
     *
     * @param int $checked the titles or files the pass checked, the failed ones included
     * @param int $failed the titles among `$checked` the pass could not check
     * @param bool $stopped whether the pass ended before it reached every title
     */
    public function recordCorrected(ScanPhase $phase, int $corrected, int $checked, int $failed = 0, bool $stopped = false): void
    {
        $this->step($phase)->recordCorrected($corrected, $checked, $failed, $stopped);
    }

    /**
     * Notes that a pass of `$phase`'s source could not check some of its titles or files, or
     * stopped before it reached them all, so the step's row ends with errors. See
     * {@see ScanStep::recordProblems()}.
     */
    public function recordProblems(ScanPhase $phase, int $failed, bool $stopped): void
    {
        $this->step($phase)->recordProblems($failed, $stopped);
    }

    // An interlude row.

    /**
     * Shows `$row`, active, which runs inside a step. While it runs, the steps that wait for
     * interludes and the lanes waiting for the group's own lane say that they wait for it.
     */
    public function beginInterlude(ScanInterlude $row): void
    {
        $now = $this->clock->now();
        $row->begin($now);
        $this->interlude = $row;
        $this->group?->refreshWaitingNotes();
        $this->lastChangeAt = $now;
        $this->publishAny();
    }

    /**
     * Moves the interlude's count of `$unit`, and its note when `$note` is not ''. A total of 0
     * leaves the row without a count.
     */
    public function advanceInterlude(int $done, int $total, string $note = '', string $unit = 'files'): void
    {
        $row = $this->runningInterlude();
        if ($row === null) {
            return;
        }
        if ($row->advance($done, $total, $note, $unit, $this->clock->now())) {
            $this->lastChangeAt = $row->changedAt;
        }
        $this->publishAny();
    }

    /**
     * Ends the interlude with `$figure`, its totals, or with `$note` when it has none, and freezes
     * its time. The steps that waited for it go back to their own work.
     */
    public function endInterlude(string $figure, string $note = ''): void
    {
        $row = $this->runningInterlude();
        if ($row === null) {
            return;
        }
        $now = $this->clock->now();
        $row->end($figure, $note, $now);
        $this->group?->refreshWaitingNotes();
        // A step that waited while the interlude ran starts its own quiet again now.
        foreach ($this->steps as $step) {
            if ($step->waitsForInterludes()) {
                $step->changedAt = $now;
            }
        }
        $this->lastChangeAt = $now;
        $this->publishAny();
    }

    /** Publishes the open group's line, or the current step's. */
    private function publishAny(): void
    {
        if ($this->group !== null) {
            $this->publishGroup();

            return;
        }
        $this->publish();
    }

    /** The interlude's row, or null on a scan that has shown none. */
    private function interludeStage(): ?Stage
    {
        $row = $this->interlude;
        if ($row === null) {
            return null;
        }
        if ($row->elapsed !== null) {
            return new Stage($row->key, $row->label, StageState::Done, null, null, self::capitalized($row->note), (int) round($row->elapsed * 1000), $row->figure);
        }
        $quietFor = $this->clock->now() - $row->changedAt;
        $note = $quietFor < self::LIVENESS_AFTER_SECONDS
            ? self::capitalized($row->note)
            : self::ended(self::capitalized($row->note)) . ' ' . self::stillWorking($this->elapsed($quietFor));
        $counted = $row->total > 0;

        return new Stage(
            $row->key,
            $row->label,
            StageState::Active,
            $counted ? $row->done : null,
            $counted ? $row->total : null,
            $note,
            (int) round(max(0.0, $this->clock->now() - $row->startedAt) * 1000),
        );
    }

    /**
     * The running interlude's segment of the live line, in the group's form, `Changed Folders
     * 40/120 walking …`, or in a step's, `Changed Folders 40 of 120 files, walking …`, or ''.
     */
    private function interludeSegment(bool $inGroup): string
    {
        $row = $this->runningInterlude();
        if ($row === null) {
            return '';
        }
        if ($row->total <= 0) {
            return $row->label . ($inGroup ? ' ' : ': ') . $row->note;
        }

        return $inGroup
            ? $row->label . ' ' . $this->count($row->done) . '/' . $this->count($row->total) . ' ' . $row->note
            : $row->label . ' ' . $this->count($row->done) . ' of ' . $this->count($row->total) . ' ' . $row->unit . ', ' . $row->note;
    }

    /**
     * How long this step has been running, or ran for, in milliseconds: live for the step that is
     * working, frozen at its recorded value once it is over, and null for a step that never
     * started. A recorded time comes first, because an active row on a finished run is where a
     * killed scan stopped, and recomputing from now would grow a step that has not existed for
     * hours. A step that ran ahead of its stage shows its lane's time.
     */
    private function elapsedMsFor(ScanStep $step, StageState $state): ?int
    {
        $aheadSince = $step->aheadStartedAt();
        if ($aheadSince !== null) {
            $aheadElapsed = $step->aheadElapsed() ?? ($state === StageState::Active ? $this->clock->now() - $aheadSince : null);

            return $aheadElapsed === null ? null : (int) round(max(0.0, $aheadElapsed) * 1000);
        }
        $recorded = $step->elapsed;
        if ($recorded !== null) {
            // A wave-2 pass working this lane adds to its recorded time as it goes.
            $live = $this->group?->workedPassSeconds($step->phase) ?? 0.0;

            return (int) round(($recorded + $live) * 1000);
        }

        if ($step->startedAt === null || $state !== StageState::Active) {
            return null;
        }

        return (int) round(max(0.0, $this->clock->now() - $step->startedAt) * 1000);
    }

    /**
     * The checklist for a plan whose scan has not started yet, published on the run's opening
     * emit, because a scan's first progress line and its first useful checklist are minutes apart
     * while the walk builds its file list. The first step is reported as active, because for all
     * of that window it is what is happening.
     */
    public static function pendingSnapshot(ScanPlan $plan): StageSnapshot
    {
        $stages = [];
        foreach ($plan->phases as $index => $phase) {
            $stages[] = self::stageFor($phase, $index === 0 ? StageState::Active : StageState::Pending);
        }

        return new StageSnapshot($stages);
    }

    /**
     * One checklist row for a step. It is the single place a step's stage key and label are
     * decided, so the pre-scan list and the live one cannot disagree about which row is which.
     * The key is what `src/Web/Views/partials/task-monitor-stages-modal.php` patches by.
     */
    private static function stageFor(ScanPhase $phase, StageState $state, ?int $done = null, ?int $total = null, string $note = '', string $figure = ''): Stage
    {
        return new Stage($phase->value, $phase->laneLabel(), $state, $done, $total, self::capitalized($note), null, $figure);
    }

    #[Override]
    public function stateOf(ScanPhase $phase): StageState
    {
        if ($this->group !== null && $this->group->has($phase)) {
            // A lane that has closed is done. One held short of its end is still active, because
            // the pass that owns its remainder has not run yet.
            if (!$this->group->isClosed($phase)) {
                return StageState::Active;
            }

            return ($this->steps[$phase->value] ?? null)?->hadProblems() === true ? StageState::Partial : StageState::Done;
        }
        $step = $this->steps[$phase->value] ?? null;
        if ($step === null) {
            return StageState::Pending;
        }
        if ($step === $this->current) {
            return StageState::Active;
        }
        if ($step->skipped) {
            return StageState::Skipped;
        }
        if ($step->finished) {
            return $step->hadProblems() ? StageState::Partial : StageState::Done;
        }
        // A step that works ahead of its stage, as a provider's lane, is active before its stage begins.
        if ($step->aheadRow() !== null) {
            return StageState::Active;
        }

        return StageState::Pending;
    }

    /**
     * @return array{0: ?int, 1: ?int, 2: string, 3: string} [done, total, note, figure]
     */
    private function countsFor(ScanStep $step): array
    {
        $phase = $step->phase;
        if ($this->group !== null && $this->group->has($phase)) {
            return $this->group->rowOf($phase);
        }

        if ($step === $this->current) {
            $counted = $step->total > 0 && $phase->showsUnitCount();
            if (!$counted && $step->walk !== null) {
                return [null, null, $step->walk->label, $step->walk->figure()];
            }

            return [
                $counted ? $step->done : null,
                $counted ? $step->total : null,
                $step->detail,
                '',
            ];
        }

        if ($step->finishedCounts !== null) {
            $counts = $step->finishedCounts;

            return [$counts['done'], $counts['total'], $counts['note'], $counts['figure']];
        }

        $ahead = $step->aheadRow();
        if ($ahead !== null) {
            return [$ahead[0], $ahead[1], $ahead[2], ''];
        }

        return [null, null, '', ''];
    }

    // The concurrent group.

    /**
     * Opens a group of steps that run at the same time rather than in sequence. Inside a group
     * the members share one band, spent by time through {@see ScanLaneGroup::groupTime()}, and the
     * bar only moves forwards.
     *
     * `$parentLane` is the step this process works itself. `advance()` and `note()` keep meaning
     * this process's own progress and route there, so the step bodies that already treat this
     * object as a {@see WorkProgressListener} need no changes. A member outside the plan is
     * dropped, and when none survive no group opens.
     *
     * @param list<ScanPhase> $phases
     */
    public function beginConcurrentGroup(array $phases, ScanPhase $parentLane, string $detail = ''): void
    {
        $members = $this->plan->orderedMembers($phases);
        if ($members === []) {
            return;
        }

        $this->current = null;
        $group = new ScanLaneGroup($members, $parentLane, $this->clock->now());
        $group->open($this);
        $this->group = $group;
        $this->timeline->groupBegins();
        $this->reachedIndex = max($this->reachedIndex, $this->plan->positionOf($group->last()) - 1);
        $this->phaseStartedAt = $this->clock->now();
        $this->lastChangeAt = $this->phaseStartedAt;
        // Every member starts together, because that is what a concurrent group is. A lane spawned
        // as a child process is running from this moment whether or not the parent has heard from
        // it yet.
        foreach ($members as $member) {
            $step = $this->step($member);
            $step->startedAt ??= $this->phaseStartedAt;
            $step->changedAt = $this->phaseStartedAt;
        }
        foreach ($this->steps as $step) {
            $step->onGroupBegins($this->phaseStartedAt);
        }
        $this->logMemory($group->ownLane(), 'group-begin');
        $this->publishGroup();
    }

    public function inConcurrentGroup(): bool
    {
        return $this->group !== null;
    }

    /** Caps how much of a lane the current pass may be credited for. See {@see ScanLaneGroup::holdLaneAt()}. */
    public function holdLaneAt(ScanPhase $phase, float $ceiling, int $heldAlbums = 0): void
    {
        $this->group?->holdLaneAt($phase, $ceiling, $heldAlbums);
    }

    /**
     * Points `advance()` and `note()` at a different lane for one wave-2 pass, see
     * {@see ScanLaneGroup::openLanePass()}.
     */
    public function setParentLane(ScanPhase $phase, string $name = '', int $passesLeft = 1, bool $walksHeldWork = false): void
    {
        if ($this->group === null || !$this->group->has($phase)) {
            return;
        }
        $this->group->setParentLane($phase, $name, $passesLeft, $walksHeldWork);
        $this->passOpened($phase);
    }

    /**
     * Opens a wave-2 pass over a lane without pointing `advance()` and `note()` at it, because a
     * wave 2 lane in its own process makes the pass and its events arrive through
     * {@see advanceLaneFromChild()} and {@see noteLane()}.
     */
    public function openLanePass(ScanPhase $phase, string $name = '', int $passesLeft = 1, bool $walksHeldWork = false): void
    {
        if ($this->group === null || !$this->group->has($phase)) {
            return;
        }
        $this->group->openLanePass($phase, $name, $passesLeft, $walksHeldWork);
        $this->passOpened($phase);
    }

    /** A pass's liveness counts from its own start, never from the lane's last change in wave 1. */
    private function passOpened(ScanPhase $phase): void
    {
        $this->lastChangeAt = $this->clock->now();
        $this->step($phase)->changedAt = $this->lastChangeAt;
    }

    /**
     * Progress a lane's process reports, which counts toward the lane's open wave-2 pass when it
     * has one, as the scanning process's own progress does, and toward the lane otherwise.
     */
    public function advanceLaneFromChild(ScanPhase $phase, int $done, int $total, string $note = ''): void
    {
        if ($this->group !== null && $this->group->hasOpenPass($phase)) {
            $this->advanceLanePass($phase, $done, $total, $note);

            return;
        }
        $this->advanceLane($phase, $done, $total, $note);
    }

    /** Progress from a wave-2 pass, counted on its own once the pass takes its lane over. */
    private function advanceLanePass(ScanPhase $phase, int $done, int $total, string $detail): void
    {
        if ($this->group === null || ($done <= 0 && $total <= 0)) {
            return;
        }
        $this->group->claimLaneForPass($phase);
        $this->advanceLane($phase, $done, $total, $detail);
    }

    /**
     * Progress for one lane of the open group. It is the forwarding point for a child process's
     * IPC events and for the parent's own lane.
     */
    public function advanceLane(ScanPhase $phase, int $done, int $total, string $note = ''): void
    {
        if ($this->group === null || !$this->group->has($phase)) {
            return;
        }
        if ($this->group->advanceLane($phase, $done, $total, $note)) {
            $this->lastChangeAt = $this->clock->now();
            $this->step($phase)->changedAt = $this->lastChangeAt;
        }
        $this->publishGroup();
    }

    /**
     * Replaces one lane's description without completing any of its units. `$unitFraction` moves
     * the bar within the lane's current unit.
     */
    public function noteLane(ScanPhase $phase, string $note, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        if ($this->group === null || !$this->group->has($phase)) {
            return;
        }
        $this->group->noteLane($phase, $note, $unitFraction, $count);
        $this->lastChangeAt = $this->clock->now();
        $this->step($phase)->changedAt = $this->lastChangeAt;
        $this->publishGroup();
    }

    /**
     * A pass over a lane finished, and its share is credited in full. See
     * {@see ScanLaneGroup::endLane()}. The lane's first close records its own run.
     */
    public function endLane(ScanPhase $phase, string $note = ''): void
    {
        if ($this->group === null || !$this->group->endLane($phase, $note)) {
            return;
        }
        $step = $this->step($phase);
        if ($step->elapsed === null) {
            $step->recordElapsed($this->clock->now());
        }
        $this->lastChangeAt = $this->clock->now();
        $step->changedAt = $this->lastChangeAt;
        $this->logMemory($phase, 'lane-end');
        $this->publishGroup();
    }

    /**
     * Says that the group's own lane has ended and the scan waits for the lanes still working,
     * which the line names, as in "waiting for Plex and Emby", until the next note or until each
     * has ended.
     */
    public function waitForLanes(): void
    {
        if ($this->group === null) {
            return;
        }
        $this->group->waitForLanes();
        $this->lastChangeAt = $this->clock->now();
        $this->publishGroup();
    }

    /**
     * Tells the bar how many of wave 2's held lanes run at once, so their time is the slowest run
     * of them rather than their sum. It may only shorten wave 2's time.
     */
    public function waveTwoRunsAtOnce(int $lanes): void
    {
        $this->group?->waveTwoRunsAtOnce($lanes);
        $this->publishGroup();
    }

    /**
     * Closes the group, moving the bar to the last member's boundary, the only emit allowed to
     * claim that boundary. The group is torn down before the line goes out, for the reason given
     * on {@see endPhase()}, because on a parallel scan this is the last emit the run makes and the
     * checklist it writes is the one the monitor keeps.
     */
    public function endConcurrentGroup(): void
    {
        $group = $this->group;
        if ($group === null) {
            return;
        }

        $last = $group->last();
        $reported = $group->parentLane() ?? $last;
        // Composed while the group still exists, because the sentence carries its step range.
        $message = $this->compose($group->completionBody(), $this->groupStepSuffix($group));

        // Every member is over and the lane state is about to be discarded, so it is recorded
        // now. A lane keeps the time it recorded when it closed, and only one that never closed,
        // a lane whose child died before its end event, is timed here.
        $group->endOpenPasses();
        $now = $this->clock->now();
        foreach ($group->members as $member) {
            $step = $this->step($member);
            $step->finished = true;
            if ($step->elapsed === null) {
                $step->recordElapsed($now);
            }
            $counts = $group->finishedCountsOf($member);
            if ($counts !== null) {
                $step->finishedCounts = $counts;
            }
        }
        $this->timeline->groupCloses($group->members, $this->clock->now() - $group->startedAt);
        $this->group = null;

        // Read after the teardown, so a scan spent by time counts the group by its own length.
        $percent = $this->spendsByTime()
            ? $this->timePercent($this->isLastPhase($last))
            : $this->plan->endPercentOf($last);
        $this->listener->onScanProgress($last, $percent, $message);
        $this->logMemory($reported, 'group-end');
    }

    private function publishGroup(): void
    {
        $group = $this->group;
        if ($group === null) {
            return;
        }
        // The same rule as publish(): approach the boundary and never claim it. Only
        // endConcurrentGroup() may.
        if ($this->spendsByTime()) {
            $percent = $this->timePercent(false);
            $this->timeline->holdGroupPercent($percent);
        } else {
            $percent = $this->timeline->groupPercent($this->plan, $group);
        }

        $reported = $group->parentLane() ?? $group->first();
        $this->listener->onScanProgress($reported, $percent, $this->compose($group->body($this->interludeSegment(true)), $this->groupStepSuffix($group)));
        $this->beat();
    }

    private function timePercent(bool $complete): int
    {
        return $this->timeline->timePercent($complete, $this->current, $this->group, $this->reachedIndex, $this->phaseStartedAt);
    }

    private function isLastPhase(ScanPhase $phase): bool
    {
        return ($this->plan->phases[count($this->plan->phases) - 1] ?? null) === $phase;
    }

    /** Gives the after-publish hook its turn, after the line has gone out. See {@see $publishHeartbeat}. */
    private function beat(): void
    {
        if ($this->publishHeartbeat !== null) {
            ($this->publishHeartbeat)();
        }
    }

    /**
     * The step range, as in "steps 2-6 of 6", spelled with "of" rather than a slash, because
     * `steps 2-6/6` read as two numbers over a denominator.
     */
    private function groupStepSuffix(ScanLaneGroup $group): string
    {
        $from = $this->plan->positionOf($group->first());
        $to = $this->plan->positionOf($group->last());
        $count = $this->plan->phaseCount();

        if ($count <= 1 || $from < 1) {
            return '';
        }
        if ($from === $to) {
            return sprintf('step %d of %s', $from, CountFormatter::format($count));
        }

        return sprintf('steps %d-%d of %s', $from, $to, CountFormatter::format($count));
    }

    /**
     * Assembles a published line: what is happening, then how alive it is, then where in the scan
     * it is. The step counter goes last, because leading with it spent the chip's whole visible
     * width on what never changes during a step before reaching the counts.
     */
    private function compose(string $body, string $stepSuffix): string
    {
        $line = $body;
        $liveness = $this->livenessSuffix();
        if ($liveness !== '') {
            $line .= ' ' . $liveness;
        }

        return $stepSuffix === '' ? $line : $line . ', ' . $stepSuffix;
    }

    private function publish(): void
    {
        $step = $this->current;
        if ($step === null) {
            return;
        }
        $phase = $step->phase;
        // A service's countable loop may finish before its uncounted tail does, such as a stale
        // sweep, a metadata merge or Lidarr artist resolution. Only endPhase() knows the whole
        // step is over, so advance() may approach the boundary and never claim it.
        $phaseEnd = $this->plan->endPercentOf($phase);
        $percent = $this->spendsByTime() ? $this->timePercent(false) : min(
            max($this->plan->startPercentOf($phase), $phaseEnd - 1),
            // `+ within` makes a coarse unit's interior visible.
            $this->plan->percentForUnits($phase, $step->done + $step->within, $step->total),
        );
        $this->listener->onScanProgress($phase, $percent, $this->message($step), $step->checkedCount());
        $this->beat();
    }

    private function message(ScanStep $step): string
    {
        return $this->compose($this->body($step), $this->stepSuffix($step->phase));
    }

    private function completionMessage(ScanStep $step): string
    {
        $phase = $step->phase;
        $body = $phase->label() . ' done';
        if ($step->total > 0 && $phase->showsUnitCount() && $step->checkedCount() === null) {
            $body .= ' (' . $this->count($step->total) . ' ' . $phase->unit() . ')';
        }

        return $this->compose($body, $this->stepSuffix($phase));
    }

    /**
     * The step position, as in "step 2 of 4", when several steps run, so the line says where in
     * the scan the run is. It is empty on a single-step plan.
     */
    private function stepSuffix(ScanPhase $phase): string
    {
        $position = $this->plan->positionOf($phase);
        $count = $this->plan->phaseCount();
        if ($count <= 1 || $position < 1) {
            return '';
        }

        return sprintf('step %d of %s', $position, CountFormatter::format($count));
    }

    private function body(ScanStep $step): string
    {
        // An interlude runs at the end of the step it runs inside, whose count is full by then.
        $interlude = $this->interludeSegment(false);
        if ($interlude !== '') {
            return $interlude;
        }
        $phase = $step->phase;
        $label = $phase->label();
        if ($step->checkedCount() !== null) {
            // The results bar counts the walk's files, so the line says only what the walk does.
            return $step->detail !== '' ? $label . ', ' . $step->detail : $label;
        }
        if ($step->total > 0 && $phase->showsUnitCount()) {
            // The count reads as a position, "13,000 of 34,000". Where the label does not name the
            // unit, for titles and libraries, the noun is worth the characters.
            $counts = $label . ' ' . $this->count($step->done) . ' of ' . $this->count($step->total);
            if (!str_ends_with(strtolower($label), $phase->unit())) {
                $counts .= ' ' . $phase->unit();
            }

            return $step->detail !== '' ? $counts . ', ' . $step->detail : $counts;
        }

        return $label . ': ' . ($step->detail !== '' ? $step->detail : 'working…');
    }

    /**
     * The elapsed time of the current step, appended once that step has gone quiet for longer
     * than {@see LIVENESS_AFTER_SECONDS}. The number changes on every emit, which is what makes a
     * step with no counts visibly alive.
     */
    private function livenessSuffix(): string
    {
        $quietFor = $this->clock->now() - $this->lastChangeAt;
        if ($quietFor < self::LIVENESS_AFTER_SECONDS) {
            return '';
        }

        return '(still working, ' . $this->elapsed($this->clock->now() - $this->phaseStartedAt) . ')';
    }

    /** A time in whole words, to the minute past an hour, because seconds then change the line for nothing. */
    private function elapsed(float $seconds): string
    {
        $whole = max(0, (int) round($seconds));

        return DurationFormatter::words($whole < 3600 ? $whole : $whole - $whole % 60);
    }

    private function count(int $value): string
    {
        return CountFormatter::format($value);
    }
}
