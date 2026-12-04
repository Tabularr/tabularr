<?php

declare(strict_types=1);

namespace App\Web\Models;

/**
 * The runs a page of history rows points at: each run's retries and each unreviewed error
 * run's first clean later run.
 *
 * The controller reads both for the whole page in two statements, see
 * {@see \App\Tasks\Jobs\TaskJobRepository::retryIdsFor()} and
 * {@see \App\Tasks\Jobs\TaskJobRepository::laterSuccessesFor()}.
 */
final readonly class TaskRunLinks
{
    /**
     * @param array<int, list<int>> $retries        Retry ids newest first, by the run they retry.
     * @param array<int, int>       $laterSuccesses The first clean later run, by unreviewed error run.
     */
    public function __construct(
        private array $retries = [],
        private array $laterSuccesses = [],
    ) {}

    /** The empty set, for a render with no history rows. */
    public static function none(): self
    {
        return new self();
    }

    /** The newest retry of a run, which its row links. */
    public function newestRetryOf(int $jobId): ?int
    {
        return $this->retries[$jobId][0] ?? null;
    }

    /** The first retry of a run, which the Reviewed badge names when a retry reviewed the run. */
    public function firstRetryOf(int $jobId): ?int
    {
        $retries = $this->retries[$jobId] ?? [];

        return $retries === [] ? null : $retries[count($retries) - 1];
    }

    /** The first clean run of the same task and paths after this unreviewed error run. */
    public function laterSuccessOf(int $jobId): ?int
    {
        return $this->laterSuccesses[$jobId] ?? null;
    }
}
