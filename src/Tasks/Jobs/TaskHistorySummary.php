<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * The counts beside the Task Dashboard history, from {@see TaskJobRepository::summarizeHistory()}.
 *
 * `counts` holds every run per status and `unreviewed` the unreviewed runs per error status,
 * both within the source, range and kind. `reviewedMatching` and `olderUnreviewed` read the
 * whole filter and stay 0 outside the error filters.
 */
final readonly class TaskHistorySummary
{
    /**
     * @param array<string, int> $counts Runs per status.
     * @param array<string, int> $unreviewed Unreviewed runs per error status.
     * @param int $reviewedMatching Reviewed runs the filter matches.
     * @param int $olderUnreviewed Unreviewed runs the filter matches that finished before the range.
     */
    public function __construct(
        public array $counts = [],
        public array $unreviewed = [],
        public int $reviewedMatching = 0,
        public int $olderUnreviewed = 0,
    ) {}

    /** Every run with this status. */
    public function count(string $status): int
    {
        return $this->counts[$status] ?? 0;
    }

    /** The unreviewed runs with this error status. */
    public function unreviewedCount(string $status): int
    {
        return $this->unreviewed[$status] ?? 0;
    }
}
