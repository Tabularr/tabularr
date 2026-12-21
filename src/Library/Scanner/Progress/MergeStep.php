<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanWorkload;
use Override;

/**
 * The final merge of what every source said about each title, priced per title: a title no source
 * changed this run is read and left, and a changed title is written again with each of its files.
 *
 * Until the scan counts what its sources changed, the share a metadata provider has found changed
 * so far prices the merge, because a deep scan whose providers change every title merges for
 * minutes where one that changes none merges in seconds, and the bar holds no step at its end for
 * that time. After its own titles the merge repays the titles owed a merge, which it counts on.
 */
final class MergeStep extends ScanStep
{
    /** Time in microseconds the final merge takes per title. Production merged 13,800 in about 15.7 s on 2026-11-20. */
    public const int TITLE_COST_MICROSECONDS = 1_130;

    /**
     * Time in microseconds the final merge takes for each title a source changed this run, which it
     * writes again, besides its files, which {@see CHANGED_FILE_COST_MICROSECONDS} prices.
     * Guest 941's Deep Scan & Update of 2026-12-05 merged 938 series whose provider data every one
     * changed, 34,923 files, in about 5.5 s, about five times what a title no source changed costs.
     */
    public const int CHANGED_TITLE_COST_MICROSECONDS = 5_000;

    /** Time in microseconds the final merge takes for each file of a title a source changed this run. See the title's cost above. */
    public const int CHANGED_FILE_COST_MICROSECONDS = 25;

    /** The titles the sources changed this run, which the scan counts as the merge starts, or null before. */
    private ?int $changedTitles = null;

    /** The titles owed a merge, which the merge repays after its own titles. */
    private int $owedTitles = 0;

    /** The merge's own titles, which it counts before the owed ones it repays. */
    private int $ownTotal = 0;

    /** The merge step of the scan `$reporter` reports. */
    public static function in(ScanProgressReporter $reporter): ?self
    {
        $step = $reporter->step(ScanPhase::merge());

        return $step instanceof self ? $step : null;
    }

    /**
     * Seconds the merge takes over `$titles` titles, `$changed` of them titles a source changed
     * this run, which hold `$filesPerTitle` files each on average.
     */
    public static function mergeSeconds(int $titles, float $changed, float $filesPerTitle): float
    {
        $titles = max(0, $titles);
        $changed = min((float) $titles, max(0.0, $changed));

        return self::seconds(
            ($titles - $changed) * self::TITLE_COST_MICROSECONDS
            + $changed * (self::CHANGED_TITLE_COST_MICROSECONDS + max(1.0, $filesPerTitle) * self::CHANGED_FILE_COST_MICROSECONDS),
        );
    }

    /**
     * A forced pass merges every title in scope, and until a source says what it changed none
     * counts as changed.
     */
    #[Override]
    protected function estimateFrom(ScanWorkload $whole): float
    {
        return self::mergeSeconds($whole->newTitles() + ($this->host()->plan()->forcesAny() ? $this->host()->work()->knownTitleCount() : 0), 0.0, 1.0);
    }

    #[Override]
    public function resize(ScanWorkload $whole, bool $inPlan): void
    {
        parent::resize($whole, $inPlan);
        if ($inPlan && !$this->sizedByCount && ($this->changedTitles !== null || $this->anySourceChanged())) {
            $this->sizeAgain();
        }
    }

    #[Override]
    public function unitSeconds(): float
    {
        return self::seconds(self::TITLE_COST_MICROSECONDS);
    }

    /** The merge counted its titles, the owed ones after its own, which size it. */
    #[Override]
    public function sizeByCount(int $total): void
    {
        $this->estimate = $this->secondsOver(max(0, $total - $this->owedTitles));
        $this->sizedByCount = true;
    }

    /**
     * Prices the merge about to start by the titles the sources changed this run, `$changedTitles`,
     * which the scan counts from what each source reported it changed.
     */
    public function expectChanged(int $changedTitles): void
    {
        $this->changedTitles = max(0, $changedTitles);
        $this->sizeAgain();
    }

    /**
     * Prices the repayment of the `$titles` titles owed a merge, which the merge makes after its
     * own titles, see {@see \App\Library\Merge\MediaTitleOwedMerges::repay()}. A connection turned
     * on or off owes a merge of every title it touches, and on a lab guest's Deep Scan & Update
     * over 938 series the repayment of about 69,000 such titles held the bar at 99% for 92 s.
     */
    public function expectOwed(int $titles): void
    {
        $this->owedTitles = max(0, $titles);
        $this->sizeAgain();
    }

    /**
     * Counts the owed titles the merge has repaid so far after its own, so its count runs on
     * through the repayment, see {@see expectOwed()}.
     */
    public function advanceOwed(int $repaid): void
    {
        if (!$this->host()->isCurrent($this) || $this->owedTitles <= 0) {
            return;
        }
        $this->host()->advance($this->ownTotal + min(max(0, $repaid), $this->owedTitles), $this->ownTotal);
    }

    /**
     * The count an advance of the merge's own titles stands for: its own titles and then the
     * owed ones it repays.
     */
    #[Override]
    public function countedTotal(int $done, int $total): int
    {
        if ($this->owedTitles > 0 && ($total > 0 || $done > 0)) {
            $this->ownTotal = $total;

            return $total + $this->owedTitles;
        }

        return $total;
    }

    #[Override]
    public function onSourcesChanged(): void
    {
        $this->sizeAgain();
    }

    /** Sizes the merge again from what the sources changed, before the merge counts its titles. */
    private function sizeAgain(): void
    {
        $host = $this->host();
        if (!$host->plan()->includes($this->phase) || $this->sizedByCount || $this->finished || $host->isCurrent($this)) {
            return;
        }
        $this->estimate = $this->secondsOver($this->titles());
    }

    /** The titles the merge will take: every title in scope after a forced pass, the walk's new titles otherwise. */
    private function titles(): int
    {
        $work = $this->host()->work();
        $new = $work->walked?->newTitles() ?? 0;

        return $new + ($this->host()->plan()->forcesAny() ? $work->knownTitleCount() : 0);
    }

    /**
     * Seconds the merge takes over `$titles` titles, of which the scan's count before the merge,
     * or else the largest share a source has found changed so far, are changed titles, each with
     * the scope's average files, and then the owed titles it repays.
     */
    private function secondsOver(int $titles): float
    {
        $changed = $this->changedTitles;
        if ($changed === null) {
            $share = 0.0;
            foreach ($this->host()->steps() as $step) {
                $share = max($share, $step->changedShare() ?? 0.0);
            }
            $changed = $share * $titles;
        }

        return self::mergeSeconds($titles, (float) $changed, $this->host()->work()->filesPerTitle())
            + self::mergeSeconds($this->owedTitles, 0.0, 1.0);
    }

    private function anySourceChanged(): bool
    {
        foreach ($this->host()->steps() as $step) {
            if ($step->changedShare() !== null) {
                return true;
            }
        }

        return false;
    }
}
