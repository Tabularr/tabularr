<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionScanWeights;
use App\Core\Progress\StageState;
use App\Core\Utils\ListWords;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanWorkload;
use App\MetadataProvider\MetadataProviderRateLimiter;
use Override;

/**
 * A metadata provider's pass, priced by the titles it fetches, a series and any other title each
 * at its own cost, and the titles it holds and passes by. Scan & Update counts every title in
 * scope and fetches only those due, which no count gives before the pass, so a running pass is
 * sized by its own pace once it has shown one.
 *
 * A provider may run as a lane beside the scan's other steps before its own stage begins, in
 * which case its stage counts only what the lane has left once the steps before it end, see
 * {@see runAsLane()}. Its share of the titles it found changed prices the merge.
 */
final class MetadataProviderStep extends ScanStep
{
    /**
     * Time in microseconds a metadata provider's scan pass takes per title it holds and does not
     * owe. A large library's plain scan after its first passed 9,200 such titles through TheTVDB in
     * about 0.6 s and 9,200 through TMDB in about 2 s, and this is TMDB's, the slower.
     */
    public const int HELD_TITLE_COST_MICROSECONDS = 220;

    /**
     * Time in microseconds a metadata provider's scan pass takes before any title, in its opening
     * reads and searches. On a large library's repeat scan of 2026-11-20 TheTVDB took 4.3 s for 6
     * titles fetched and TMDB 2.7 s for none.
     */
    public const int FIXED_COST_MICROSECONDS = 3_500_000;

    /**
     * The pass's titles and the fetches counted before it, with the series among them, or null
     * while nothing counted them. A pass with a count is sized by it, not by the walk.
     *
     * @var array{titles: int, due: int, dueSeries: int}|null
     */
    private ?array $due = null;

    /**
     * How many of the titles the pass checked so far it found changed, as [changed, checked], or null.
     *
     * @var array{int, int}|null
     */
    private ?array $changes = null;

    /** How far the provider's lane has got through its pass, from 0 to 1, or null when it runs no lane. */
    private ?float $laneShare = null;

    /**
     * The lane's last count, which the row shows before its stage begins, or null.
     *
     * @var array{int, int}|null
     */
    private ?array $laneCounts = null;

    /** When the lane started, and how long it ran once its stage ended. */
    private ?float $laneStartedAt = null;

    private ?float $laneElapsed = null;

    /** Whether the lane's process has ended to wait, until its next count. */
    private bool $laneEnded = false;

    /** The provider step of `$phase` in the scan `$reporter` reports, or null for a phase that is no provider. */
    public static function in(ScanProgressReporter $reporter, ScanPhase $phase): ?self
    {
        $step = $reporter->step($phase);

        return $step instanceof self ? $step : null;
    }

    /**
     * Runs the providers of `$phases` as lanes beside the concurrent group, and every other
     * provider the scan knows as a step of its own. See {@see runAsLane()}.
     *
     * @param list<ScanPhase> $phases
     */
    public static function runAsLanes(ScanProgressReporter $reporter, array $phases): void
    {
        foreach ($reporter->steps() as $step) {
            if ($step instanceof self) {
                $step->runAsLane(in_array($step->phase, $phases, true));
            }
        }
        foreach ($phases as $phase) {
            if ($phase->metadataProviderType() !== null) {
                self::in($reporter, $phase)?->runAsLane(true);
            }
        }
    }

    /**
     * Sizes the pass by the titles it covers and the fetches counted before it, `$dueSeries` of
     * them series, in place of the walk's new titles. Scan & Update counts every title in scope
     * and fetches the due ones, which can be every one of them after an update that makes rows
     * due. See docs/LIBRARY_SCAN_CONTRACT.md "The progress bar spends time".
     */
    public function expectFetches(int $titles, int $due, int $dueSeries): void
    {
        $host = $this->host();
        if (!$host->plan()->includes($this->phase)) {
            return;
        }
        $this->due = ['titles' => max(0, $titles), 'due' => max(0, $due), 'dueSeries' => max(0, min($due, $dueSeries))];
        if (!$this->finished && !$host->isCurrent($this)) {
            $this->estimate = $this->secondsFor(max(0, $titles));
        }
    }

    /**
     * The pass's titles and the fetches counted before it, with the series among them, or null
     * while nothing counted them. See {@see expectFetches()}.
     *
     * @return array{titles: int, due: int, dueSeries: int}|null
     */
    public function expectedFetches(): ?array
    {
        return $this->due;
    }

    /**
     * Runs the provider as a lane beside the concurrent group, or not, so its stage still to come
     * counts only what its lane will have left once the group and the stages before it end. A
     * scan expects its providers as lanes from its start when it runs its enrichment in lanes, and
     * says which ran as lanes when it decides. See docs/LIBRARY_SCAN_CONTRACT.md "A provider's lane".
     */
    public function runAsLane(bool $lane): void
    {
        $this->laneShare = $lane ? ($this->laneShare ?? 0.0) : null;
    }

    /** Notes how far the lane has got through its pass, which never goes back. */
    public function advanceLane(int $done, int $total): void
    {
        if ($total <= 0 || $this->laneShare === null) {
            return;
        }
        $this->laneShare = max($this->laneShare, min(1.0, $done / $total));
        $this->laneCounts = [max($this->laneCounts[0] ?? 0, min($done, $total)), $total];
        // A lane that counts works again.
        $this->laneEnded = false;
    }

    /**
     * Notes that the lane ended its process to wait for the media managers and the media
     * servers, so its row keeps its count and says that it waits, until the lane counts again.
     */
    public function endLane(): void
    {
        if ($this->laneShare !== null) {
            $this->laneEnded = true;
        }
    }

    /** The lane starts with the concurrent group. */
    #[Override]
    public function onGroupBegins(float $now): void
    {
        if ($this->laneShare !== null) {
            $this->laneStartedAt ??= $now;
        }
    }

    /**
     * Notes how many of the titles the pass checked so far it found changed, and has the steps
     * priced by it priced again. A changed title costs the merge its files too.
     */
    #[Override]
    public function countChanges(int $changed, int $checked): void
    {
        $this->changes = [max(0, $changed), max(0, $checked)];
        foreach ($this->host()->steps() as $step) {
            $step->onSourcesChanged();
        }
    }

    #[Override]
    public function changedShare(): ?float
    {
        if ($this->changes === null) {
            return null;
        }
        [$found, $checked] = $this->changes;

        return $checked > 0 ? $found / $checked : 0.0;
    }

    /**
     * A pass that asks about every title fetches the database's titles in scope too, at the
     * requests a title takes.
     */
    #[Override]
    protected function estimateFrom(ScanWorkload $whole): float
    {
        $known = $this->host()->work()->knownTitles;

        return $this->host()->plan()->forces($this->phase)
            ? $this->fetchSeconds(
                ($known[MediaKind::Series->value] ?? 0) + $whole->newSeriesTitles,
                ($known[MediaKind::Movie->value] ?? 0) + $whole->newOtherTitles - $whole->newSeriesTitles,
                true,
            )
            : $this->fetchSeconds($whole->newSeriesTitles, $whole->newOtherTitles - $whole->newSeriesTitles);
    }

    #[Override]
    public function fixedSeconds(): float
    {
        return self::seconds(self::FIXED_COST_MICROSECONDS);
    }

    #[Override]
    public function unitSeconds(): float
    {
        return self::seconds($this->phase->scanWeights()->titleMicroseconds);
    }

    #[Override]
    public function sizeByCount(int $total): void
    {
        $this->estimate = $this->secondsFor($total);
        $this->sizedByCount = true;
    }

    /**
     * A pass that has worked {@see ScanStep::paceEvidence()} seconds and
     * {@see ScanStep::PACE_AFTER_SHARE} of its titles is sized by its own pace, because only the
     * pass learns which titles are due. A large library's Scan & Update of 2026-11-24 found every
     * series due and fetched them all.
     */
    #[Override]
    public function runningSeconds(float $progress, float $ran): float
    {
        if ($progress >= self::PACE_AFTER_SHARE && $ran >= self::paceEvidence()) {
            return $ran / $progress;
        }

        return parent::runningSeconds($progress, $ran);
    }

    #[Override]
    public function runsAhead(): bool
    {
        return $this->laneShare !== null;
    }

    /**
     * Seconds the stage still to come takes when the lane runs beside the steps before it: its
     * opening reads, and what the lane has left of its pass beyond the `$ahead` seconds those
     * steps still take. A first scan's lanes finish beside media info, so their stages count
     * their opening reads alone.
     */
    #[Override]
    public function aheadSecondsLeft(float $ahead): float
    {
        $fixed = $this->fixedSeconds();
        $work = max(0.0, $this->estimate() - $fixed);

        return $fixed + max(0.0, $work * (1.0 - ($this->laneShare ?? 0.0)) - $ahead);
    }

    /**
     * The lane's row before its stage begins: its count and what it does, or no count and no note
     * once its process has ended to wait, when its row says what it waits for. Null while the
     * lane has counted nothing.
     */
    #[Override]
    public function aheadRow(): ?array
    {
        if ($this->laneShare === null || $this->laneCounts === null) {
            return null;
        }
        if ($this->laneEnded) {
            return [null, null, ''];
        }

        return [$this->laneCounts[0], $this->laneCounts[1], 'Tabularr asks ' . $this->phase->laneLabel() . ' about its titles while the other steps run.'];
    }

    #[Override]
    public function aheadStartedAt(): ?float
    {
        return $this->laneStartedAt;
    }

    #[Override]
    public function aheadElapsed(): ?float
    {
        return $this->laneElapsed;
    }

    #[Override]
    public function recordElapsed(float $now): void
    {
        parent::recordElapsed($now);
        if ($this->startedAt !== null && $this->laneStartedAt !== null) {
            $this->laneElapsed = max(0.0, $now - $this->laneStartedAt);
        }
    }

    /**
     * A lane that has ended its process waits for the media managers and the media servers still
     * reading, which its row names.
     */
    #[Override]
    public function waitSentence(): string
    {
        $host = $this->host();
        if (!$this->laneEnded || $host->isCurrent($this)) {
            return '';
        }
        $label = $this->phase->laneLabel();
        $sources = [];
        foreach ($host->steps() as $step) {
            if ($step->answersBeforeProviders() && $host->plan()->includes($step->phase)
                && !in_array($host->stateOf($step->phase), [StageState::Done, StageState::Skipped], true)) {
                $sources[] = $step->phase->laneLabel();
            }
        }

        return $sources === []
            ? $label . ' waits for the steps before it to finish.'
            : $label . ' waits for ' . ListWords::joined($sources) . ' to answer first.';
    }

    /**
     * Seconds the pass takes over the `$total` titles it counted, of which it owes the walk's new
     * titles that are not music, each series at a series' cost. A count made before the pass
     * sizes it instead.
     */
    private function secondsFor(int $total): float
    {
        $everyTitle = $this->host()->plan()->forces($this->phase);
        $counted = $this->due;
        if ($counted !== null) {
            return $this->passSeconds(max($total, $counted['due']), $counted['due'], $counted['due'] > 0 ? $counted['dueSeries'] / $counted['due'] : 0.0, $everyTitle);
        }
        $work = $this->host()->work();
        $walked = $work->walked;
        $newSeries = $walked->newSeriesTitles ?? 0;
        $newOther = $walked->newOtherTitles ?? 0;
        if ($everyTitle) {
            // A pass that asks about every title fetches each one it counts, the database's too.
            $series = ($work->knownTitles[MediaKind::Series->value] ?? 0) + $newSeries;
            $titles = $series + ($work->knownTitles[MediaKind::Movie->value] ?? 0) + $newOther - $newSeries;

            return $this->passSeconds($total, $total, $titles > 0 ? $series / $titles : 0.0, true);
        }

        return $this->passSeconds($total, $walked->newOtherTitles ?? $total, $newOther > 0 ? $newSeries / $newOther : 0.0);
    }

    /**
     * Seconds the pass takes over the titles it counted, of which it owes and fetches at most
     * `$owed`, `$seriesShare` of them series. Every other title it holds and passes by at
     * {@see HELD_TITLE_COST_MICROSECONDS}, which is most of a repeat scan's count. A pass with
     * titles to count adds its opening reads.
     */
    public function passSeconds(int $titles, int $owed, float $seriesShare = 0.0, bool $everyTitle = false): float
    {
        if ($titles <= 0) {
            return 0.0;
        }
        $fetched = min($titles, max(0, $owed));
        $share = min(1.0, max(0.0, $seriesShare));
        [$series, $other] = $this->titleCosts($everyTitle);

        return self::seconds(
            $fetched * ($share * $series + (1.0 - $share) * $other)
            + ($titles - $fetched) * self::HELD_TITLE_COST_MICROSECONDS,
        ) + $this->fixedSeconds();
    }

    /** Seconds the pass takes to fetch `$series` series and `$others` other titles that are not music. */
    private function fetchSeconds(int $series, int $others, bool $everyTitle = false): float
    {
        [$seriesCost, $otherCost] = $this->titleCosts($everyTitle);

        return self::seconds(max(0, $series) * $seriesCost + max(0, $others) * $otherCost);
    }

    /**
     * The microseconds the pass takes to fetch a series and another title. A pass that fetches
     * only the titles due takes its type's measured costs. A pass that asks about every title in
     * scope, as a deep scan's does, takes as long as its rate limiter spaces out its requests,
     * which are {@see ConnectionScanWeights::$recheckRequestsPerSeries} and
     * {@see ConnectionScanWeights::$recheckRequestsPerTitle} at
     * {@see MetadataProviderRateLimiter::REQUESTS_PER_SECOND}: on the lab's large copy 50 ms a
     * movie and about 200 ms a series, where the due costs price a TheTVDB series at 123 ms.
     *
     * @return array{float, float}
     */
    private function titleCosts(bool $everyTitle): array
    {
        $weights = $this->phase->scanWeights();
        if (!$everyTitle) {
            return [(float) $weights->seriesTitleCost(), (float) $weights->titleMicroseconds];
        }
        $request = 1_000_000 / MetadataProviderRateLimiter::REQUESTS_PER_SECOND;

        return [$weights->recheckRequestsPerSeries * $request, $weights->recheckRequestsPerTitle * $request];
    }
}
