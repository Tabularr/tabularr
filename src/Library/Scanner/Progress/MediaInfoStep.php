<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\Scanner\ScanProgressReporter;
use App\Library\Scanner\ScanWorkloadCounter;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanWorkload;
use Override;

/**
 * The MediaInfo read of the walk's new files, and of the files an earlier scan left unread,
 * priced per audio file and per video file at {@see MediaInfoReadCosts}.
 *
 * It earns its time file by file. In a concurrent group it is the group's own lane and opens
 * wave 1, which lasts as long as it does or as the slowest forced lane beside it. Its reads slow
 * while the media servers' lanes run their first pass beside it, and after a walk slower than its
 * estimate, because its files sit on the same share the walk listed. It waits while an interlude
 * row walks the folders that changed during the scan, because it reads the files that walk queues.
 */
final class MediaInfoStep extends ScanStep
{
    /**
     * Time in microseconds media info takes per audio file with {@see COST_WORKERS} workers at
     * Standard parse speed. Production read 296,000 in 1 h 33 min on 2026-11-17 and in
     * 1 h 30 min on 2026-11-20.
     */
    public const int AUDIO_FILE_COST_MICROSECONDS = 18_800;

    /**
     * Time in microseconds media info takes per video or other file with {@see COST_WORKERS}
     * workers at Standard parse speed. Production read 373,000 in 4 h 55 min on 2026-11-20, with
     * mediainfo run from the scan's own process.
     */
    public const int VIDEO_FILE_COST_MICROSECONDS = 47_400;

    /** The media info workers the two costs above were measured with. A file costs 8 / workers times as much. */
    public const int COST_WORKERS = 8;

    /**
     * How many times less media info takes per file at Fast parse speed than at Standard. The
     * lab's 5,090-file first scan read for 972 s and 987 s at Standard and 110 s at Fast.
     */
    public const int FAST_SPEEDUP = 9;

    /**
     * How many times its cost media info takes per file while the media servers' lanes run their
     * first pass beside it. A large library's repeat scan of 2026-11-20 read 211 video files in 41.9 s
     * where their cost is 10.0 s, and its first scan read 27 audio files a second beside six
     * lanes against 120 once the media servers' lanes had ended.
     */
    public const int BESIDE_SERVER_LANES_SLOWDOWN = 4;

    /** The seconds of reads media info has done, at its files' costs. */
    private float $secondsDone = 0.0;

    /** Seconds media info will spend on the files an earlier scan left unread. See {@see expectUnread()}. */
    private float $unreadSeconds = 0.0;

    /**
     * The time wave 1 is expected to take from the lane's own file count, for a lane
     * {@see size()} did not size, or 0 until the lane reports one. See {@see waveOneSeconds()}.
     */
    private float $laneWaveOneSeconds = 0.0;

    /**
     * Seconds the media servers' lanes are expected to run their first pass beside media info,
     * or 0 when none runs as a lane. See {@see sizeServerLanes()}.
     */
    private float $serverLaneSeconds = 0.0;

    /**
     * @param bool $readsUnread Whether the step reads the files an earlier scan left unread,
     *        which a plain scan and Scan & Update do, see {@see expectUnread()}.
     */
    public function __construct(
        ScanPhase $phase,
        private MediaInfoReadCosts $costs = new MediaInfoReadCosts(),
        private readonly bool $readsUnread = false,
    ) {
        parent::__construct($phase);
    }

    /** The media info step of the scan `$reporter` reports. */
    public static function in(ScanProgressReporter $reporter): ?self
    {
        $step = $reporter->step(ScanPhase::mediaInfo());

        return $step instanceof self ? $step : null;
    }

    public function costs(): MediaInfoReadCosts
    {
        return $this->costs;
    }

    /** Whether the step reads the files an earlier scan left unread, which the scan counts before its first write. */
    public function readsUnread(): bool
    {
        return $this->readsUnread;
    }

    /**
     * Sizes media info by the files it is about to read, which a later call adds to. Wave 1 of a
     * parallel scan lasts as long as this.
     *
     * `$inDetail` says the step reads its files in detail, as a scan that finds up to 100 new
     * files does while Detailed MediaInfo is Automatic, whose costs otherwise read at the fast
     * level, so the files are priced at the detailed cost from here on.
     */
    public function size(int $audioFiles, int $otherFiles, bool $inDetail = false): void
    {
        $this->costs = $this->costs->readingInDetail($inDetail);
        $seconds = max(0, $audioFiles) * $this->costs->fileSeconds(true)
            + max(0, $otherFiles) * $this->costs->fileSeconds(false);
        $this->estimate = $this->sizedByCount ? $this->estimate() + $seconds : $seconds;
        $this->sizedByCount = true;
    }

    /**
     * Sizes the files in the scan's scope that an earlier scan indexed and left without media
     * info, which the step reads beside the walk's new files. The walk counts only what it finds
     * new, so without this a scan that reads 20,000 such files spends its bar on the walk and
     * shows 97% while its media info step reads them. It is asked before the walk's first slice
     * is sized, and {@see size()} replaces the estimate with the files the step is about to read.
     */
    public function expectUnread(int $audioFiles, int $otherFiles): void
    {
        $this->unreadSeconds = max(0, $audioFiles) * $this->costs->fileSeconds(true)
            + max(0, $otherFiles) * $this->costs->fileSeconds(false);
    }

    /**
     * Prices the files left with the number of reads at once in use, which Automatic settles on
     * during the step and which is often fewer than the most it may use. The time the step has
     * earned stays as it is, and the part of its estimate still to come is scaled by the change,
     * so the bar slows rather than running ahead of a step that reads with 2 where it reckoned
     * with 8.
     */
    public function useReads(int $reads): void
    {
        $reads = max(1, $reads);
        if ($reads === $this->costs->workers()) {
            return;
        }
        $this->rescale($this->costs->workers() / $reads);
        $this->costs = $this->costs->withWorkers($reads);
    }

    /**
     * Sizes how long the media servers' lanes run their first pass beside media info, from the
     * title paths in their scope. Media info reads slower while they run, so the part of wave 1
     * left inside that time takes longer. A group whose lanes hold no media server is not asked.
     */
    public function sizeServerLanes(int $titles): void
    {
        $window = 0.0;
        foreach ($this->host()->steps() as $step) {
            $window = max($window, $step->besideWindow($titles, null) ?? 0.0);
        }
        $this->serverLaneSeconds = $window;
    }

    /** Seconds the media servers' lanes are expected to run their first pass beside media info, see {@see sizeServerLanes()}. */
    public function serverLaneSeconds(): float
    {
        return $this->serverLaneSeconds;
    }

    /**
     * Prices the files left by the walk's pace when the walk ran slower than its estimate, see
     * {@see WalkStep::beforeTick()}. The time media info has earned stays as it is, and the part
     * of its estimate still to come is scaled, as {@see useReads()} scales it.
     */
    #[Override]
    public function onSlowShare(float $slowdown, int $newFiles): void
    {
        if ($slowdown === $this->costs->slowdown()) {
            return;
        }
        $scale = $this->costs->slowdownScale($slowdown, $newFiles);
        $this->rescale($scale);
        $this->unreadSeconds *= $scale;
        $this->costs = $this->costs->withSlowdown($slowdown);
    }

    /** Scales the part of the estimate still to come and wave 1's own count by `$scale`. */
    private function rescale(float $scale): void
    {
        if ($this->estimate !== null) {
            $done = min($this->secondsDone, $this->estimate);
            $this->estimate = $done + ($this->estimate - $done) * $scale;
            $this->secondsDone = $done;
        }
        $this->laneWaveOneSeconds *= $scale;
    }

    /**
     * Media info over the workload's new files. A plan with a media server runs its lane beside
     * media info over the new titles, or for as long as its forced pass when it is forced.
     */
    #[Override]
    protected function estimateFrom(ScanWorkload $whole): float
    {
        $costs = $this->costs->pricedFor($whole->newAudioFiles + $whole->newVideoFiles);
        $seconds = $whole->newAudioFiles * $costs->fileSeconds(true)
            + $whole->newVideoFiles * $costs->fileSeconds(false);
        $window = null;
        $host = $this->host();
        foreach ($host->steps() as $step) {
            $beside = $host->plan()->includes($step->phase) ? $step->besideWindow($whole->newTitles(), $whole) : null;
            if ($beside !== null) {
                $window = max($window ?? 0.0, $beside);
            }
        }

        return $window === null ? $seconds : self::besideServerLanes($seconds, $window);
    }

    #[Override]
    protected function extraSeconds(): float
    {
        return parent::extraSeconds() + $this->unreadSeconds;
    }

    #[Override]
    public function countFile(bool $audio): void
    {
        $this->secondsDone += $this->costs->fileSeconds($audio);
    }

    #[Override]
    public function progress(): float
    {
        $estimate = $this->estimate();
        if ($this->isCounted($estimate)) {
            return min(1.0, $this->secondsDone / $estimate);
        }

        return parent::progress();
    }

    /**
     * The reads are sized by their pace when that pace is slower than their estimate, because
     * their costs were measured on a fast disk and a read from a slow share takes far longer. On
     * a lab guest at 2 Mbit/s a scan of 400 new files stood at 96% at 70% of its time and then at
     * 96 to 98% while the reads took the rest. A pace faster than the estimate is not used, so a
     * fast disk keeps the bar its costs give.
     */
    #[Override]
    public function runningSeconds(float $progress, float $ran): float
    {
        $estimated = parent::runningSeconds($progress, $ran);
        if ($progress >= self::PACE_AFTER_SHARE && $ran >= self::paceEvidence()) {
            return max($estimated, $ran / $progress);
        }

        return $estimated;
    }

    /** A group opens, and its wave 1 is sized afresh from the lane's own count and the server lanes beside it. */
    #[Override]
    public function onGroupBegins(float $now): void
    {
        $this->laneWaveOneSeconds = 0.0;
        $this->serverLaneSeconds = 0.0;
    }

    /** Asks for the files an earlier scan left unread in the walk's folders, when the step reads them. */
    #[Override]
    public function askBeforeFirstSize(ScanWorkloadCounter $counter): void
    {
        $host = $this->host();
        if (!$this->readsUnread || !$host->plan()->includes($this->phase)) {
            return;
        }
        $work = $host->work();
        $this->expectUnread(...$counter->unreadMediaInfoFiles($work->givenNoPaths ? null : $work->walkRoots));
    }

    #[Override]
    public function opensWaveOne(): bool
    {
        return true;
    }

    #[Override]
    public function onLaneCount(int $total): void
    {
        if ($total > 0) {
            $this->laneWaveOneSeconds = max($this->laneWaveOneSeconds, $total * $this->costs->fileSeconds(false));
        }
    }

    /**
     * The time wave 1 is expected to take: the step's size from {@see size()}, else the larger of
     * the walk's estimate and the lane's file count at the cost of a video file.
     */
    #[Override]
    public function waveOneSeconds(): float
    {
        if ($this->sizedByCount) {
            return $this->estimate();
        }

        return max($this->laneWaveOneSeconds, $this->estimate());
    }

    /** How far wave 1 has got by the files read at their costs, or null when the step has no size of its own. */
    #[Override]
    public function waveOneProgress(): ?float
    {
        $seconds = $this->waveOneSeconds();

        return $this->isCounted($seconds) ? min(1.0, $this->secondsDone / $seconds) : null;
    }

    /**
     * The seconds wave 1 has left at the pace the reads have shown, or 0 until they have shown
     * one: once they have run {@see ScanStep::paceEvidence()} seconds and done
     * {@see ScanStep::PACE_AFTER_SHARE} of their files' cost, the rest is priced at their pace.
     * The caller takes it only when it is more than the estimate, so a fast disk keeps the bar its
     * costs give.
     */
    #[Override]
    public function pacedLeft(?float $pass, float $elapsed): float
    {
        if ($pass === null || !$this->isCounted($this->waveOneSeconds())) {
            return 0.0;
        }
        if ($pass < self::PACE_AFTER_SHARE || $elapsed < self::paceEvidence()) {
            return 0.0;
        }

        return $elapsed * (1.0 - $pass) / $pass;
    }

    /**
     * Wave 1's work in seconds, as [done, left]: what the reads have done at their files' costs,
     * and what is left. The part of what is left that the media servers' lanes are expected to
     * run beside takes {@see BESIDE_SERVER_LANES_SLOWDOWN} times as long. A file read beside them
     * earns only its cost, because a large library's first scan read its music there at about twice
     * its cost, not four times, and earning four put the bar 4 points ahead.
     *
     * @return array{float, float}
     */
    #[Override]
    public function waveOneWork(float $pass, float $seconds, float $elapsed): array
    {
        $done = $pass * $seconds;
        $left = (1.0 - $pass) * $seconds;
        if (!$this->serverLanesRunBeside()) {
            return [$done, $left];
        }

        return [$done, self::besideServerLanes($left, max(0.0, $this->serverLaneSeconds - $elapsed))];
    }

    /** Whether a media server's lane is still in its first pass beside media info. */
    private function serverLanesRunBeside(): bool
    {
        if ($this->serverLaneSeconds <= 0.0) {
            return false;
        }
        $host = $this->host();
        foreach ($host->steps() as $step) {
            if ($step->slowsTheReadsBeside() && $host->inFirstPass($step)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Seconds media info takes over work that costs `$seconds`, when the media servers' lanes run
     * beside it for the first `$window` seconds of it.
     */
    public static function besideServerLanes(float $seconds, float $window): float
    {
        $slowdown = self::BESIDE_SERVER_LANES_SLOWDOWN;
        if ($seconds * $slowdown <= $window) {
            return $seconds * $slowdown;
        }

        return $window + $seconds - $window / $slowdown;
    }

    /** Whether the step's progress is its counted files' time, which needs its own size. */
    private function isCounted(float $seconds): bool
    {
        return $this->sizedByCount && $seconds > 0.0;
    }

    #[Override]
    public function waitName(): string
    {
        return 'media info';
    }

    #[Override]
    public function waitsForInterludes(): bool
    {
        return true;
    }

    /** Media info waits while an interlude row runs, because it reads the files that walk queues. */
    #[Override]
    public function waitSentence(): string
    {
        $interlude = $this->host()->runningInterlude();

        return $interlude === null ? '' : $this->phase->laneLabel() . ' waits for Tabularr to ' . $interlude->task . '.';
    }

    /**
     * Names the group as the settings do, in their MediaInfo and Matching section. A scan leaves
     * the MediaInfo step out while Read MediaInfo in Library Scans is off.
     */
    #[Override]
    public function groupCompletionBody(): string
    {
        return 'MediaInfo and matching done';
    }
}
