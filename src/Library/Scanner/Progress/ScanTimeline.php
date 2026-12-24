<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\ValueObjects\ScanPlan;

/**
 * The one sum of a scan's time: the seconds every step of the plan is predicted to take and the
 * seconds it has earned, over a tree whose leaves are the steps and whose one inner node is the
 * concurrent group, the steps that run at the same time as its lanes. The bar is the time earned
 * over the time predicted.
 *
 * It knows no step by name. A finished step counts the time it took, the running step what its
 * own progress and pace say, a step still to come its estimate, and a step that runs ahead of its
 * stage as a lane only what that lane has left. The open group counts {@see ScanLaneGroup::groupTime()},
 * and a closed one its own length once, because its members overlap.
 */
final class ScanTimeline
{
    /** The scan's time earned at the last update, in seconds. See {@see timePercent()}. */
    private float $timeEarned = 0.0;

    /** How far along the band the bar last stood, from 0 to 1, on a scan spent by time. */
    private float $timeShare = 0.0;

    /** The last percent a scan spent by time published, which the bar never goes below. */
    private int $timePercent = 0;

    /** The last percent the open group published, which a larger estimate holds rather than rewinds. */
    private int $groupPercent = 0;

    /** The group's time earned at the last update, and how far along its band the bar last stood. */
    private float $lastEarned = 0.0;

    private float $lastDisplay = 0.0;

    /**
     * The closed group's members, keyed by phase value, and how long the group ran.
     *
     * @var array<string, true>
     */
    private array $closedGroup = [];

    private float $closedGroupSeconds = 0.0;

    /** The scan whose time this sums, which {@see attach()} joins it to. */
    private ?ScanStepHost $scan = null;

    public function attach(ScanStepHost $host): void
    {
        $this->scan = $host;
    }

    private function host(): ScanStepHost
    {
        $host = $this->scan;
        \assert($host !== null);

        return $host;
    }

    /** A group opens, and the bar spends its band from its start. */
    public function groupBegins(): void
    {
        $this->closedGroup = [];
        $this->groupPercent = 0;
        $this->lastEarned = 0.0;
        $this->lastDisplay = 0.0;
    }

    /**
     * The group closed after `$seconds` seconds, which the bar counts once for its members.
     *
     * @param list<\App\Library\ValueObjects\ScanPhase> $members
     */
    public function groupCloses(array $members, float $seconds): void
    {
        foreach ($members as $member) {
            $this->closedGroup[$member->value] = true;
        }
        $this->closedGroupSeconds = max(0.0, $seconds);
    }

    /**
     * The percent the open group shows on a scan whose bar is spent by its plan's weights, which
     * approaches the group's last boundary and never claims it, and never goes back.
     */
    public function groupPercent(ScanPlan $plan, ScanLaneGroup $group): int
    {
        $groupEnd = $plan->endPercentOf($group->last());
        $this->groupPercent = max($this->groupPercent, min(
            max($plan->startPercentOf($group->first()), $groupEnd - 1),
            $plan->percentForGroupShare($group->members, $this->groupDisplay($group)),
        ));

        return $this->groupPercent;
    }

    /** Holds the group's percent at `$percent`, which a scan spent by time gave it. */
    public function holdGroupPercent(int $percent): void
    {
        $this->groupPercent = $percent;
    }

    /**
     * How far along the open group's band the bar stands, from 0 to 1. Each update spends the band
     * left in proportion to the time earned since the last update over the time now left, so when
     * a lane's pace shows more time left than its estimate said the bar slows rather than holding
     * or rewinding, and it still ends at the band's end.
     */
    private function groupDisplay(ScanLaneGroup $group): float
    {
        [$earned, $total] = $group->groupTime(false);
        $gained = $earned - $this->lastEarned;
        $left = $total - $this->lastEarned;
        if ($gained > 0.0 && $left > 0.0) {
            $this->lastDisplay += (1.0 - $this->lastDisplay) * min(1.0, $gained / $left);
        }
        $this->lastEarned = $earned;

        return $this->lastDisplay;
    }

    /**
     * The percent of a scan spent by time, which never goes below the last one. `$complete` says
     * the plan's last step just ended, the one case that reaches 100.
     *
     * Each update spends the band left in proportion to the time earned since the last update over
     * the time now left, both from {@see scanTime()}. With estimates that hold this is the time
     * earned over the time predicted. While a step whose time caps the bar runs, as the walk's
     * does, the bar stays within that step's share of the predicted time, because a walk that
     * finds more files than it was sized for grows that time behind a bar that keeps what it spent.
     * A large library's sliced first scan read 85% when its walk ended at a third. Each step still to
     * come keeps its part of the bar, {@see ScanPlan::timeShareCeiling()}.
     */
    public function timePercent(bool $complete, ?ScanStep $current, ?ScanLaneGroup $group, int $reachedIndex, float $phaseStartedAt): int
    {
        $current?->beforeTick();
        [$earned, $total, $cap] = $this->scanTime($current, $group, $reachedIndex, $phaseStartedAt);
        $gained = $earned - $this->timeEarned;
        $left = $total - $this->timeEarned;
        if ($gained > 0.0 && $left > 0.0) {
            $this->timeShare += (1.0 - $this->timeShare) * min(1.0, $gained / $left);
        }
        if ($cap > 0.0 && $total > 0.0) {
            $this->timeShare = min($this->timeShare, $cap / $total);
        }
        $plan = $this->host()->plan();
        $this->timeShare = min($this->timeShare, $plan->timeShareCeiling($reachedIndex + 1));
        $this->timeEarned = $earned;
        $this->timePercent = max($this->timePercent, $plan->percentForTimeShare($this->timeShare, $complete));

        return $this->timePercent;
    }

    /**
     * The scan's time earned and its whole predicted time, in seconds, and the time of the running
     * step whose time caps the bar, or 0.
     *
     * A finished step counts the time it took. The running step counts the time it has run plus
     * its estimate for the work left, and has earned its progress's share of that. A step still
     * to come counts its estimate, and one the scan passed without beginning counts nothing. A
     * step that runs ahead of its stage counts {@see ScanStep::aheadSecondsLeft()} beyond the time
     * the steps before it still take. Wave 1 lasts as long as the slowest forced lane when that
     * outlasts the step that opens it.
     *
     * @return array{float, float, float}
     */
    private function scanTime(?ScanStep $current, ?ScanLaneGroup $group, int $reachedIndex, float $phaseStartedAt): array
    {
        $host = $this->host();
        $plan = $host->plan();
        $earned = 0.0;
        $total = 0.0;
        $cap = 0.0;
        $groupCounted = false;
        // The time the steps before the one counted still take, which a step running ahead runs beside.
        $ahead = 0.0;
        $firstGroupMember = $plan->enrichmentPhases()[0] ?? null;
        foreach ($plan->phases as $index => $phase) {
            $key = $phase->value;
            $step = $host->step($phase);
            if (isset($this->closedGroup[$key]) || ($group !== null && $group->has($phase))) {
                if (!$groupCounted) {
                    $groupCounted = true;
                    [$groupEarned, $groupTotal] = $group !== null
                        ? $group->groupTime(true)
                        : [$this->closedGroupSeconds, $this->closedGroupSeconds];
                    $earned += $groupEarned;
                    $total += $groupTotal;
                    $ahead += max(0.0, $groupTotal - $groupEarned);
                }
                continue;
            }
            if ($step->finished && $step->elapsed !== null) {
                $earned += $step->elapsed;
                $total += $step->elapsed;
                continue;
            }
            if ($step === $current) {
                $progress = $step->progress();
                $ran = max(0.0, $host->now() - ($step->startedAt ?? $phaseStartedAt));
                $predicted = $step->runningSeconds($progress, $ran);
                $earned += $progress * $predicted;
                $total += $predicted;
                $ahead += (1.0 - $progress) * $predicted;
                if ($step->capsTheBar()) {
                    $cap = $predicted;
                }
                continue;
            }
            if ($index > $reachedIndex && $step->runsAhead()) {
                $left = $step->aheadSecondsLeft($ahead);
                $total += $left;
                $ahead += $left;
                continue;
            }
            if ($index > $reachedIndex) {
                $total += $step->estimate();
                $ahead += $step->estimate();
                if ($phase === $firstGroupMember) {
                    $total += max(0.0, $this->forcedWaveOneSeconds() - $this->waveOneOpenerSeconds());
                }
            }
        }

        return [$earned, $total, $cap];
    }

    /** The seconds the slowest forced lane is expected to take over its first pass, or 0. */
    private function forcedWaveOneSeconds(): float
    {
        $seconds = 0.0;
        foreach ($this->host()->steps() as $step) {
            $seconds = max($seconds, $step->firstPassSeconds() ?? 0.0);
        }

        return $seconds;
    }

    /** The estimate of the plan's steps that open wave 1, which the forced lanes run beside. */
    private function waveOneOpenerSeconds(): float
    {
        $seconds = 0.0;
        $plan = $this->host()->plan();
        foreach ($this->host()->steps() as $step) {
            if ($step->opensWaveOne() && $plan->includes($step->phase)) {
                $seconds += $step->estimate();
            }
        }

        return $seconds;
    }
}
