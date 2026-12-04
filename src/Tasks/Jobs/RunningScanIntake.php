<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\CountFormatter;

/**
 * The queued scans a running library scan takes in at the end of its media info pass. A list of
 * the active runs still gives each of them a card, which names the scan it joins, and the running
 * scan's card says how many folders it takes in. See docs/LIBRARY_SCAN_CONTRACT.md "A full scan
 * takes in the folders that changed while it ran". {@see RunningScanIntakeReader} builds it.
 */
final readonly class RunningScanIntake
{
    /**
     * @param array<int, array{int, int}> $takenIn Each queued job the running scan takes in,
     *        keyed by its id, with the running scan's id and the job's count of folders.
     */
    public function __construct(private array $takenIn = []) {}

    /** Whether a running scan takes in every folder of this queued job. */
    public function takesIn(int $jobId): bool
    {
        return isset($this->takenIn[$jobId]);
    }

    /** The running scan that takes in this queued job, or 0 when none does. */
    public function runningJobOf(int $jobId): int
    {
        return $this->takenIn[$jobId][0] ?? 0;
    }

    /**
     * The queued jobs this running scan takes in.
     *
     * @return list<int>
     */
    public function queuedJobsOf(int $runningJobId): array
    {
        $jobs = [];
        foreach ($this->takenIn as $queuedJobId => [$runningJob]) {
            if ($runningJob === $runningJobId) {
                $jobs[] = $queuedJobId;
            }
        }

        return $jobs;
    }

    /** The folders this running scan takes in, as in "3 folders changed during the running scan", or ''. */
    public function lineForRunningJob(int $runningJobId): string
    {
        $folders = 0;
        foreach ($this->takenIn as [$runningJob, $count]) {
            if ($runningJob === $runningJobId) {
                $folders += $count;
            }
        }

        return self::line($folders);
    }

    /** The folders of this queued job, in the same words, or '' when no running scan takes it in. */
    public function lineForQueuedJob(int $queuedJobId): string
    {
        return self::line($this->takenIn[$queuedJobId][1] ?? 0);
    }

    /**
     * What the card of a queued job says when a running scan takes it in, as in "Joins Library
     * Scan #12", or '' when none does.
     *
     * @param string $runningTitle The task label of the running scan, such as "Library Scan".
     */
    public function joinsLine(int $queuedJobId, string $runningTitle): string
    {
        $runningJobId = $this->runningJobOf($queuedJobId);

        return $runningJobId === 0 ? '' : 'Joins ' . $runningTitle . ' #' . $runningJobId;
    }

    private static function line(int $folders): string
    {
        if ($folders === 0) {
            return '';
        }

        return CountFormatter::withNoun($folders, 'folder', 'folders') . ' changed during the running scan';
    }
}
