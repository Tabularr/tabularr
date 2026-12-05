<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Progress\ChangeCountListener;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ProcessUtils;
use Override;

/**
 * The child's own reason to stop. See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in
 * parallel".
 *
 * Canceling a scan kills `jobs.worker_pid` and nothing else. The scan path carries no
 * cooperative cancellation token, and a parent's `finally` block does not run when the parent
 * is killed outright, so a lane child cannot be told to stop and has to notice. Two signals
 * cover it:
 *
 *  - The job was canceled, so the parent may still be winding down and the child stops making
 *    remote calls.
 *  - The parent is gone, so continuing would leave an orphan holding a database connection and
 *    calling Sonarr for a scan nobody is waiting on.
 *
 * It is polled from inside the sync services' own progress callbacks, the one hook that exists
 * between titles without changing those services. This class decorates the lane's
 * {@see WorkProgressListener}, so every `advance()` a service makes is a checkpoint. The
 * database read is throttled, because cancellation is a human action and a query per title
 * would be contention.
 *
 * The flag is honored at the lane runner's boundaries, before a sync pass and between
 * media-server providers, rather than inside a pass already running. Nothing here can
 * interrupt one: the sync services expose no cancellation input, and the only way out of their
 * loops from a progress callback would be to throw, which `NoThrowOutsideBootstrapRule`
 * forbids outside bootstrap.
 *
 * So a lane canceled mid-pass finishes that pass. That costs wasted work, and the rows it
 * writes are correct rather than wrong. The parent's escalating terminate stops it whenever
 * the parent survives to run its shutdown. The uncovered case is the parent killed outright
 * while the child is mid-pass, where the child runs to the end of that pass before noticing.
 * Closing it wants a cancellation token threaded through the sync services rather than a
 * change here.
 */
final class LaneAbortWatch implements WorkProgressListener, ChangeCountListener
{
    private ?float $lastPolledAt = null;
    private bool $aborted = false;
    private string $reason = '';

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly WorkProgressListener       $inner,
        private readonly JobCancelRequests          $jobs,
        private readonly LoggerInterface            $logger,
        private readonly int                        $cancelJobId,
        private readonly int                        $parentPid,
    ) {}

    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        $this->inner->advance($done, $total, $detail);
        $this->poll();
    }

    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        $this->inner->note($detail, $unitFraction, $count);
        $this->poll();
    }

    #[Override]
    public function countChanged(int $changed, int $checked): void
    {
        if ($this->inner instanceof ChangeCountListener) {
            $this->inner->countChanged($changed, $checked);
        }
    }

    /**
     * Whether the lane should stop. It polls the job and the parent each time, so two calls
     * can answer differently.
     *
     * @phpstan-impure
     */
    public function aborted(): bool
    {
        $this->poll();
        return $this->aborted;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    private function poll(): void
    {
        if ($this->aborted) {
            return;
        }

        $now = $this->monotonicClock->now();
        if ($this->lastPolledAt !== null && ($now - $this->lastPolledAt) < SettingsRegistry::SCAN_LANE_ABORT_POLL_SECONDS) {
            return;
        }
        $this->lastPolledAt = $now;

        // Parent liveness first, because it needs no query and a dead parent makes the job
        // read pointless.
        if ($this->parentPid > 0 && !ProcessUtils::isAlive($this->parentPid)) {
            $this->abort('the scan process is gone');
            return;
        }

        if ($this->cancelJobId < 1) {
            return;
        }

        $cancelResult = $this->jobs->isCancelRequested($this->cancelJobId);
        // A failed read is not an abort, because a transient busy timeout would truncate a
        // lane's work and leave the library looking enriched.
        if ($cancelResult->isSuccess() && $cancelResult->getValue() === true) {
            $this->abort('the scan was canceled');
        }
    }

    private function abort(string $reason): void
    {
        $this->aborted = true;
        $this->reason = $reason;
        $this->logger->warning('Stopping: ' . $reason . '.', LogChannel::SCAN_ENRICH_LANE);
    }
}
