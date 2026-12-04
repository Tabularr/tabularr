<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\SettingsRegistry;
use App\Core\Utils\CountFormatter;

/**
 * How much of the live library one unattended pass is about to soft-delete, measured against
 * the threshold that decides whether it may.
 *
 * The two passes this guards are correct on the inputs they are given and catastrophic on
 * inputs neither can recognize as wrong. A config.json that does not know about this database
 * names no libraries, so every library in the database reads as removed. A library root that
 * is mounted but empty offers no files, so every file under it reads as gone. Both produce a
 * well-formed instruction to delete nearly everything, and the instruction itself does not
 * say it is wrong.
 *
 * A share does say it. Removing one library of eleven lands well under half, and losing the
 * database's whole idea of itself lands at nearly all of it. That distance is the signal,
 * which is why the threshold is a fraction of the live library rather than a row count that
 * would have to be re-guessed for every library size.
 *
 * It is arithmetic over the caller's counts, with no database and no `Result`. Each caller
 * counts its own affected rows with the predicate it is about to write through, so the
 * assessment measures the set that would change rather than an approximation of it.
 *
 * An automatic scan also passes the files earlier automatic scans marked missing, so a run of
 * small scans is judged as the one scan it adds up to. The sum stops a scan only past
 * {@see SettingsRegistry::BULK_DELETE_GUARD_SUM_MIN_FILES}.
 *
 * @see BulkDeletionGuard  the reader that supplies the threshold
 */
final readonly class BulkDeletionAssessment
{
    /**
     * @param int $affected         Live rows this pass would soft-delete.
     * @param int $liveTotal        Live rows in the library before the pass.
     * @param int $thresholdPercent Share of $liveTotal that may go in one pass; 100 disables.
     * @param int $earlier          Rows earlier automatic scans marked missing that still are.
     */
    public function __construct(
        public int $affected,
        public int $liveTotal,
        public int $thresholdPercent,
        public int $earlier = 0,
    ) {}

    /**
     * Whether this pass stops and asks rather than writing.
     *
     * Four cases answer no. A threshold of 100 is the off switch. A library with no live rows
     * has nothing to protect and would divide by zero. A pass that removes nothing is not a
     * removal. Equalling the threshold is not exceeding it, so the setting means that much is
     * allowed.
     */
    public function trips(): bool
    {
        return $this->tripsAlone() || $this->tripsWithEarlier();
    }

    /** Whether this pass's own rows are past the threshold. */
    public function tripsAlone(): bool
    {
        return $this->applies() && $this->exceeds($this->affected, $this->liveTotal);
    }

    /** This pass without the earlier ones, for the sentence when it is past the threshold by itself. */
    public function alone(): self
    {
        return new self($this->affected, $this->liveTotal, $this->thresholdPercent);
    }

    /** The live rows before this pass and the earlier ones. */
    public function liveBefore(): int
    {
        return $this->liveTotal + $this->earlier;
    }

    /** The share of the live library this pass and the earlier ones remove, for display only. */
    public function percent(): float
    {
        if ($this->liveBefore() <= 0) {
            return 0.0;
        }

        return ($this->affected + $this->earlier) * 100 / $this->liveBefore();
    }

    private function tripsWithEarlier(): bool
    {
        return $this->applies()
            && $this->earlier > 0
            && $this->affected + $this->earlier > SettingsRegistry::BULK_DELETE_GUARD_SUM_MIN_FILES
            && $this->exceeds($this->affected + $this->earlier, $this->liveBefore());
    }

    private function applies(): bool
    {
        return $this->thresholdPercent < 100 && $this->liveTotal > 0 && $this->affected > 0;
    }

    private function exceeds(int $removed, int $live): bool
    {
        // Multiplied out rather than divided, so integer counts stay integers and a library
        // whose percentage lands on a float boundary cannot round across the threshold in
        // either direction.
        return $removed * 100 > $live * $this->thresholdPercent;
    }

    /**
     * The sentence a log line and a health issue both use, so the number the user reads in the
     * topbar is the number the log recorded rather than a second rounding of it.
     */
    public function describe(): string
    {
        if ($this->earlier > 0) {
            return sprintf(
                '%s now and %s that automatic scans marked missing in the last 24 hours, together'
                . ' %s of %s indexed files (%.1f%%), past the %d%% limit for automatic scans',
                CountFormatter::format($this->affected),
                CountFormatter::format($this->earlier),
                CountFormatter::format($this->affected + $this->earlier),
                CountFormatter::format($this->liveBefore()),
                $this->percent(),
                $this->thresholdPercent,
            );
        }

        return sprintf(
            '%s of %s indexed files (%.1f%%), past the %d%% limit for one unattended pass',
            CountFormatter::format($this->affected),
            CountFormatter::format($this->liveTotal),
            $this->percent(),
            $this->thresholdPercent,
        );
    }
}
