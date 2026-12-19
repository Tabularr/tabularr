<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Core\Utils\CountFormatter;
use App\Tasks\Jobs\TaskJob;
use App\Web\Presenters\TaskMessageText;

/**
 * Why each error run on a page of history rows failed: its leading failure reason and how
 * many other reasons it has.
 *
 * Only a run whose message is the failure count sentence carries one, because that
 * sentence repeats the counts the row already shows. The controller reads them for the
 * whole page in one statement, see
 * {@see \App\Tasks\Execution\History\TaskFileHistoryRepository::getFailureGroupsForJobs()}.
 */
final readonly class TaskFailureReasons
{
    /**
     * @param array<int, array{reason: string, others: int}> $reasons The leading reason and the count of the others, by job id.
     */
    public function __construct(private array $reasons = []) {}

    /** The empty set, for a render with no error rows. */
    public static function none(): self
    {
        return new self();
    }

    /**
     * The error runs among `$jobs` that need a reason, which are the ones whose row says their
     * message is the failure count sentence, as {@see \App\Tasks\Execution\Models\TaskRunSummary::messageIsFailureCount()}
     * decided when the run ended.
     *
     * @param array<int, TaskJob> $jobs
     * @return list<int>
     */
    public static function jobIdsNeedingReasons(array $jobs): array
    {
        $ids = [];
        foreach ($jobs as $job) {
            if ($job->isReviewable() && $job->messageIsFailureCount) {
                $ids[] = $job->id;
            }
        }

        return $ids;
    }

    /**
     * The reasons from each run's failure groups, the most common first, keeping the top
     * group and the count of the rest. A run whose top group reads only "Failed" has no
     * reason to show.
     *
     * @param array<int, list<array{reason: string, count: int, folder: string}>> $groupsByJob
     */
    public static function fromGroups(array $groupsByJob): self
    {
        $reasons = [];
        foreach ($groupsByJob as $jobId => $groups) {
            $reason = TaskMessageText::forDisplay($groups[0]['reason'] ?? '');
            if ($reason === '' || $reason === 'Failed') {
                continue;
            }
            $reasons[$jobId] = ['reason' => $reason, 'others' => count($groups) - 1];
        }

        return new self($reasons);
    }

    /** The row text for a run's failure, such as `Permission denied, and 2 other reasons`, or null when it has none. */
    public function describe(int $jobId): ?string
    {
        $entry = $this->reasons[$jobId] ?? null;
        if ($entry === null) {
            return null;
        }
        if ($entry['others'] === 0) {
            return $entry['reason'];
        }

        return rtrim($entry['reason'], '. ') . ', and ' . CountFormatter::withNoun($entry['others'], 'other reason', 'other reasons');
    }
}
