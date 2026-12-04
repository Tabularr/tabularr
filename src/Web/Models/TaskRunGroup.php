<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Tasks\Jobs\TaskJob;

/**
 * One row of the Tasks history: a single run, or adjacent error runs that failed the same way.
 *
 * Runs group when they sit next to each other on the page and share the task, the status,
 * the dry run flag and the cleaned message the row shows. Grouping reads only the page, so
 * pagination and the counts never change. The first run is the newest, because the history
 * lists the newest first, and its row stands for the group.
 */
final readonly class TaskRunGroup
{
    /**
     * @param non-empty-list<TaskJob> $runs The runs, newest first.
     */
    private function __construct(public array $runs) {}

    /**
     * The page's rows, with each stretch of adjacent runs that failed the same way folded into one.
     *
     * Only error runs with a message group. `$messageOf` returns the full, unclipped text the
     * row shows for a run, which for a run whose message only repeats its counts is the
     * failure reason read from its files.
     *
     * @param array<int, TaskJob> $jobs The page, in the order the history lists it.
     * @param callable(TaskJob): string $messageOf
     * @return list<self>
     */
    public static function adjacent(array $jobs, callable $messageOf): array
    {
        $groups = [];
        $runs = [];
        $key = null;
        foreach ($jobs as $job) {
            $jobKey = self::keyOf($job, $messageOf($job));
            if ($runs !== [] && ($jobKey === null || $jobKey !== $key)) {
                $groups[] = new self($runs);
                $runs = [];
            }
            $runs[] = $job;
            $key = $jobKey;
        }
        if ($runs !== []) {
            $groups[] = new self($runs);
        }

        return $groups;
    }

    /** What two runs share when they group, or null for a run that stays on its own. */
    private static function keyOf(TaskJob $job, string $message): ?string
    {
        if (!$job->isReviewable() || $message === '') {
            return null;
        }

        return implode("\0", [$job->taskKey, $job->status, $job->isDryRun() ? '1' : '0', $message]);
    }

    /** The newest run, whose row stands for the group. */
    public function head(): TaskJob
    {
        return $this->runs[0];
    }

    /**
     * The runs the row's disclosure lists, which are every run but the newest.
     *
     * @return list<TaskJob>
     */
    public function others(): array
    {
        return array_slice($this->runs, 1);
    }

    /** Whether the row stands for more than one run. */
    public function isGroup(): bool
    {
        return count($this->runs) > 1;
    }

    public function count(): int
    {
        return count($this->runs);
    }

    /**
     * Every run's id, newest first, which is what the row's checkbox and review button act on.
     *
     * @return list<int>
     */
    public function jobIds(): array
    {
        return array_map(static fn(TaskJob $job): int => $job->id, $this->runs);
    }

    /** Whether every run is reviewed, which is when the row is dimmed. */
    public function allReviewed(): bool
    {
        foreach ($this->runs as $job) {
            if (!$job->isReviewed()) {
                return false;
            }
        }

        return true;
    }
}
