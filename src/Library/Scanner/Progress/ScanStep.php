<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Config\SettingsRegistry;
use App\Core\Progress\ProgressCount;
use App\Core\Utils\CountFormatter;
use App\Library\Scanner\ScanWorkloadCounter;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanWorkload;
use App\MediaManager\MediaManagerReadPace;

/**
 * One step of a library scan as its progress bar sees it: the work it declares, in seconds from
 * its own costs, and how far through that work it is.
 *
 * Each kind of step is a class of its own, which holds its costs, sizes itself from what the walk
 * found, {@see estimateFrom()}, or from its own count of the units it works, {@see sizeByCount()},
 * says how far it has got, {@see progress()}, and how long it will take now that it runs,
 * {@see runningSeconds()}. The progress reporter sums the steps' seconds into one bar through
 * {@see ScanTimeline}, and it knows no step by name: a new scan step is a new class and an entry
 * in {@see ScanStepCatalog}, and nothing else changes.
 *
 * A step also keeps its row on the scan's checklist: its counts while it runs, when it started,
 * how long it took, and what a recheck corrected.
 */
abstract class ScanStep
{
    /**
     * The share of a step's work, or of a lane's first pass, after which its own pace sizes what
     * is left of it.
     */
    public const float PACE_AFTER_SHARE = 0.1;

    protected ?ScanStepHost $host = null;

    /** The step's predicted seconds, or null while nothing has sized it. */
    protected ?float $estimate = null;

    /** Whether the step's own count of its units sized it, after which the walk's workload leaves it alone. */
    protected bool $sizedByCount = false;

    /**
     * The seconds the step owes for the reads an earlier scan left, which the database counted
     * before the walk's first slice, as a media server's libraries an earlier scan left
     * unsettled. See {@see owe()}.
     */
    protected float $fill = 0.0;

    /**
     * The seconds the step's first pass takes beside media info when it runs as a forced lane,
     * which wave 1 lasts at least as long as, or null for a step that runs no such pass. See
     * {@see firstPassSecondsFrom()}.
     */
    protected ?float $firstPassSeconds = null;

    /** The units the step has done of its total while it runs as the sequential step. */
    public int $done = 0;

    public int $total = 0;

    /** What the step says it does beside its count. */
    public string $detail = '';

    /** The count of the walk the step is inside, such as the tracks of one music library, or null. */
    public ?ProgressCount $walk = null;

    /**
     * How far into the current unit the step has got, from 0 to 1, which only grows within a
     * unit, because a step may cross one unit twice and the bar never walks back.
     */
    public float $within = 0.0;

    /** When the step first became active, by the monotonic clock, or null while it has not. */
    public ?float $startedAt = null;

    /** When the step's count or note last changed, which its row's liveness clause reads. */
    public ?float $changedAt = null;

    /** The seconds the finished step took, frozen at the boundary that ended it, or null. */
    public ?float $elapsed = null;

    /** Whether the step ran to its end, and of those whether it had nothing to do. */
    public bool $finished = false;

    public bool $skipped = false;

    /**
     * What the finished step's row keeps: its counts, its figure, or its last note.
     *
     * @var array{done: ?int, total: ?int, note: string, figure: string}|null
     */
    public ?array $finishedCounts = null;

    /** What a recheck of this step corrected, or null for a step that was not rechecked. */
    private ?int $corrected = null;

    /** @var array{checked: int, failed: int, stopped: bool} */
    private array $unchecked = ['checked' => 0, 'failed' => 0, 'stopped' => false];

    /** What the step's passes could not do, a title, a file, or a pass that stopped early each, see {@see recordProblems()}. */
    private int $problems = 0;

    public function __construct(public readonly ScanPhase $phase) {}

    /** Joins the step to the scan it belongs to, whose reporter answers what the step asks. */
    public function attach(ScanStepHost $host): void
    {
        $this->host = $host;
    }

    // Sizing.

    /** The step's predicted seconds, 0 while nothing has sized it. */
    public function estimate(): float
    {
        return $this->estimate ?? 0.0;
    }

    public function hasEstimate(): bool
    {
        return $this->estimate !== null;
    }

    public function isSizedByCount(): bool
    {
        return $this->sizedByCount;
    }

    /**
     * Sizes the step from the whole walk as it is now expected, unless its own count sized it.
     * Steps in the plan are sized, and any other keeps no first pass.
     */
    public function resize(ScanWorkload $whole, bool $inPlan): void
    {
        if (!$inPlan) {
            $this->firstPassSeconds = null;

            return;
        }
        if (!$this->sizedByCount) {
            $this->estimate = $this->estimateFrom($whole) + $this->fixedSeconds() + $this->extraSeconds();
        }
        $this->firstPassSeconds = $this->firstPassSecondsFrom($whole);
    }

    /** The seconds the step's work takes for the whole walk, before its opening reads. */
    abstract protected function estimateFrom(ScanWorkload $whole): float;

    /** The seconds the step takes before its first unit, its opening reads. Most steps have none. */
    public function fixedSeconds(): float
    {
        return 0.0;
    }

    /**
     * Adds to the step's estimate `$seconds` for the reads an earlier scan left, which the
     * database counted before the scan's first write. A media server's lane holds its first pass
     * short of its end for them, so that time is spent in wave 2, where it is read.
     */
    public function owe(float $seconds): void
    {
        if ($seconds > 0.0) {
            $this->fill = $seconds;
        }
    }

    /** Seconds the step owes beside what the walk found, see {@see owe()}. */
    protected function extraSeconds(): float
    {
        return $this->fill;
    }

    /** The seconds of the step's first pass as a forced lane, from the whole walk, or null. */
    protected function firstPassSecondsFrom(ScanWorkload $whole): ?float
    {
        return null;
    }

    public function firstPassSeconds(): ?float
    {
        return $this->firstPassSeconds;
    }

    /** The seconds one counted unit costs, for a step whose own count replaces its estimate, or null. */
    public function unitSeconds(): ?float
    {
        return null;
    }

    /**
     * Sizes a running step by its own count of `$total` units, when each unit has a cost. A step
     * with no cost per unit keeps the estimate the walk gave it.
     */
    public function sizeByCount(int $total): void
    {
        $unit = $this->unitSeconds();
        if ($unit === null) {
            return;
        }
        $this->estimate = $total * $unit + ($total > 0 ? $this->fixedSeconds() : 0.0);
        $this->sizedByCount = true;
    }

    /** Forgets the step's size, when the scan leaves the step out of its plan before it begins. */
    public function leaveOut(): void
    {
        $this->estimate = null;
        $this->sizedByCount = false;
        $this->fill = 0.0;
    }

    // Progress.

    /**
     * How far the running sequential step has got, from 0 to 1. A step that earns its work file
     * by file, as the walk and media info do, says it by the seconds it earned.
     */
    public function progress(): float
    {
        return $this->total > 0 ? min(1.0, ($this->done + $this->within) / $this->total) : 0.0;
    }

    /**
     * The running step's whole predicted time: the time it has run plus its estimate's share for
     * the work left. A step whose own pace says more than its estimate overrides it.
     */
    public function runningSeconds(float $progress, float $ran): float
    {
        return $ran + (1.0 - $progress) * $this->estimate();
    }

    /**
     * The total an advance of `$done` of `$total` units stands for, which a step that counts more
     * than the advance names, as the merge counts the owed titles after its own, gives.
     */
    public function countedTotal(int $done, int $total): int
    {
        return $total;
    }

    /** The walk is about to compare the files of `$slice`, which a step that earns by them prices. */
    public function walkSlice(ScanWorkload $slice): void {}

    /**
     * Asks the database, before the walk's first slice is sized, what this step owes beyond the
     * walk's new files, as the files an earlier scan left without MediaInfo.
     */
    public function askBeforeFirstSize(ScanWorkloadCounter $counter): void {}

    /** Counts one file the step has finished, at its class's cost. Only a step that earns by files counts it. */
    public function countFile(bool $audio): void {}

    /** Whether the step's own time caps the bar while it runs, as the walk's does. */
    public function capsTheBar(): bool
    {
        return false;
    }

    /** Runs before the bar is spent while this step is the running one, so the step can read its own pace. */
    public function beforeTick(): void {}

    /**
     * A step whose reads come from the scan's shares learns that the walk found them `$slowdown`
     * times slower than its estimate, `$newFiles` new files in all. See {@see WalkStep}.
     */
    public function onSlowShare(float $slowdown, int $newFiles): void {}

    /** Another step changed what it knows of the titles it changed, which a step priced by them reads. */
    public function onSourcesChanged(): void {}

    /**
     * The share of the titles it checked that this step found changed, or null for a step that
     * changes no titles or has counted none.
     */
    public function changedShare(): ?float
    {
        return null;
    }

    /**
     * The time wave 1 of a concurrent group is expected to take when this step is the group's own
     * lane, or 0 for a step that does not size wave 1.
     */
    public function waveOneSeconds(): float
    {
        return 0.0;
    }

    /** How far wave 1 has got by this step's own measure of its work, or null to let its lane's count say. */
    public function waveOneProgress(): ?float
    {
        return null;
    }

    /**
     * Wave 1's work in seconds, as [done, left], at `$pass` of its `$seconds`, `$elapsed` seconds
     * after the group began.
     *
     * @return array{float, float}
     */
    public function waveOneWork(float $pass, float $seconds, float $elapsed): array
    {
        return [$pass * $seconds, (1.0 - $pass) * $seconds];
    }

    /** The seconds wave 1 has left at the pace this step has shown, or 0 until it has shown one. */
    public function pacedLeft(?float $pass, float $elapsed): float
    {
        return 0.0;
    }

    /** How a lane that waits for this step names it, in a sentence's middle. */
    public function waitName(): string
    {
        return $this->phase->laneLabel();
    }

    /** Whether the step opens wave 1 of a concurrent group, whose length its own estimate sets. */
    public function opensWaveOne(): bool
    {
        return false;
    }

    /**
     * How long the step's lane runs its first pass beside the reads of the files, over `$titles`
     * titles and, when given, the whole walk `$whole`, for a step whose lane slows those reads,
     * or null.
     */
    public function besideWindow(int $titles, ?ScanWorkload $whole): ?float
    {
        return null;
    }

    /** Prices the step's new albums at the pace its connection measured on its last pass. Only a lane reads at one. */
    public function readAt(MediaManagerReadPace $pace): void {}

    // The concurrent group.

    /** Whether the step slows the reads of the files while its lane runs its first pass. */
    public function slowsTheReadsBeside(): bool
    {
        return false;
    }

    /**
     * The name of a held lane's first pass, which says what the lane leaves for wave 2, as in
     * `pass 1: all but music`.
     */
    public function heldPassName(): string
    {
        return 'titles found by the file scan';
    }

    /** The microseconds each album wave 2 walks for this lane takes. */
    public function heldAlbumMicroseconds(): int
    {
        return 0;
    }

    /** The seconds this lane's wave-2 pass spends on the reads an earlier scan left, see {@see owe()}. */
    public function fillSeconds(): float
    {
        return $this->fill;
    }

    /** The lane counted `$total` units in its first pass, which a step that opens wave 1 sizes it by. */
    public function onLaneCount(int $total): void {}

    /** The concurrent group begins at `$now`, which a step that runs ahead as a lane starts its time from. */
    public function onGroupBegins(float $now): void {}

    /** The running step counted `$changed` changed titles of the `$checked` it checked so far. Only a source counts them. */
    public function countChanges(int $changed, int $checked): void {}

    /** Whether a step that runs beside the scan as a lane before its stage begins is counted that way. */
    public function runsAhead(): bool
    {
        return false;
    }

    /** The seconds a step that runs ahead still takes beyond the `$ahead` seconds the steps before it take. */
    public function aheadSecondsLeft(float $ahead): float
    {
        return 0.0;
    }

    // Text.

    /**
     * The detail an advance leaves and the walk count it gives. A step that counts its own units
     * keeps both as they are, and any other advance with a detail ends the walk count.
     *
     * @return array{string, ProgressCount|null}
     */
    public function walkOfAdvance(int $done, int $total, string $detail, ?ProgressCount $walk): array
    {
        if ($this->phase->showsUnitCount() || $detail === '') {
            return [$detail, $walk];
        }

        return [$detail, null];
    }

    /** What the step's row says it waits for while it is active and not working, or ''. */
    public function waitSentence(): string
    {
        return '';
    }

    /** Whether the step waits for an interlude row that runs inside it, as media info waits for the changed folders. */
    public function waitsForInterludes(): bool
    {
        return false;
    }

    /** Whether the step goes over files, so an interlude that walks files again shows its row after it. */
    public function goesOverFiles(): bool
    {
        return false;
    }

    /** Whether the step answers for the titles the metadata providers wait for. */
    public function answersBeforeProviders(): bool
    {
        return false;
    }

    /**
     * What the line says once a concurrent group this step belongs to ends, or null to let
     * another member name it. See {@see ScanLaneGroup::completionBody()}.
     */
    public function groupCompletionBody(): ?string
    {
        return null;
    }

    /**
     * The walk's count of the files it has checked, which the run's results bar shows, or null
     * for a step whose count stays in its line.
     */
    public function checkedCount(): ?ProgressCount
    {
        return null;
    }

    /** The figure a finished row shows in place of a count, as in `203 titles, 4,946 files`, or ''. */
    public function readFigure(): string
    {
        return '';
    }

    // The checklist.

    /**
     * What the finished step's row keeps: its counts, its figure, or the last note when it had
     * neither and the note carries a number.
     *
     * @return array{done: ?int, total: ?int, note: string, figure: string}
     */
    public function finishedCountsOf(int $done, int $total, string $note): array
    {
        $counted = $total > 0 && $this->phase->showsUnitCount();
        $read = $this->readFigure();

        return [
            'done' => $counted ? $done : null,
            'total' => $counted ? $total : null,
            'note' => $counted || $read !== '' || preg_match('/\d/', $note) !== 1 ? '' : $note,
            'figure' => $counted ? '' : $read,
        ];
    }

    /**
     * Notes that a pass of the step's source could not check `$failed` of its titles or files, or
     * stopped before it reached them all, which ends the step with errors, see {@see hadProblems()}.
     */
    public function recordProblems(int $failed, bool $stopped): void
    {
        $this->problems += max(0, $failed) + ($stopped ? 1 : 0);
    }

    /**
     * Whether a pass of the step's source failed some of its work or stopped early, so its row ends
     * with errors rather than with the check mark, which says every check ran without a problem.
     */
    public function hadProblems(): bool
    {
        return $this->problems > 0 || $this->unchecked['failed'] > 0 || $this->unchecked['stopped'];
    }

    /**
     * Adds what one pass of a recheck corrected to the step's total. A pass that checked nothing
     * and corrected nothing adds nothing, so a source with nothing in the scope keeps its row's
     * own note.
     */
    public function recordCorrected(int $corrected, int $checked, int $failed = 0, bool $stopped = false): void
    {
        if ($checked <= 0 && $corrected <= 0 && !$stopped) {
            return;
        }
        $this->corrected = ($this->corrected ?? 0) + max(0, $corrected);
        $this->unchecked = [
            'checked' => $this->unchecked['checked'] + max(0, $checked),
            'failed' => $this->unchecked['failed'] + max(0, $failed),
            'stopped' => $this->unchecked['stopped'] || $stopped,
        ];
    }

    /**
     * A finished row's count and note with what a recheck checked and corrected. The count
     * becomes the titles the source checked, the ones it could not check left out, and the note
     * says in sentences what it corrected, how many titles it could not check, and whether it
     * stopped before it checked the rest. A step that was not rechecked keeps its count and note.
     *
     * @return array{0: ?int, 1: string} [done, note]
     */
    public function withCorrected(?int $done, string $note): array
    {
        $corrected = $this->corrected;
        if ($corrected === null) {
            return [$done, $note];
        }
        $unchecked = $this->unchecked;
        $checked = max(0, $unchecked['checked'] - $unchecked['failed']);
        $label = $this->phase->laneLabel();
        $said = match (true) {
            $checked === 0 => $label . ' checked no title.',
            $corrected > 0 => sprintf('%s checked %s and corrected %s.', $label, CountFormatter::withNoun($checked, 'title', 'titles'), CountFormatter::format($corrected)),
            default => sprintf('%s checked %s and corrected none.', $label, CountFormatter::withNoun($checked, 'title', 'titles')),
        };
        $failed = $unchecked['failed'] > 0 ? 'could not check ' . CountFormatter::withNoun($unchecked['failed'], 'title', 'titles') : '';
        $stopped = $unchecked['stopped'] ? 'stopped answering before it checked the rest' : '';
        $more = match (true) {
            $failed !== '' && $stopped !== '' => ' It ' . $failed . ', and it ' . $stopped . '.',
            $failed !== '' => ' It ' . $failed . '.',
            $stopped !== '' => ' It ' . $stopped . '.',
            default => '',
        };

        return [$done !== null ? min($done, $checked) : null, $note === '' ? $said . $more : $note . ' ' . $said . $more];
    }

    /**
     * The row of a step that runs ahead of its stage, before that stage begins, as [done, total,
     * note], or null for a step that is not working ahead. Such a row is active.
     *
     * @return array{0: ?int, 1: ?int, 2: string}|null
     */
    public function aheadRow(): ?array
    {
        return null;
    }

    /** When a step that runs ahead of its stage started its lane, or null for a step that does not. */
    public function aheadStartedAt(): ?float
    {
        return null;
    }

    /** How long a step that runs ahead of its stage ran, frozen once its stage ended, or null while it runs. */
    public function aheadElapsed(): ?float
    {
        return null;
    }

    /** Freezes how long the step ran, at the boundary that ends it. */
    public function recordElapsed(float $now): void
    {
        if ($this->startedAt === null) {
            return;
        }
        $this->elapsed = max(0.0, $now - $this->startedAt);
    }

    /**
     * Seconds a lane or a pace must have run before the scan's bar trusts its pace over its
     * estimate.
     */
    protected static function paceEvidence(): int
    {
        return SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS;
    }

    protected static function seconds(int|float $microseconds): float
    {
        return $microseconds / 1_000_000;
    }

    protected function host(): ScanStepHost
    {
        $host = $this->host;
        \assert($host !== null);

        return $host;
    }
}
