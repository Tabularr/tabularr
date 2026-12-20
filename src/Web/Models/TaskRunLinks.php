<?php

declare(strict_types=1);

namespace App\Web\Models;

/**
 * The runs a page of history rows points at: each run's retries, which of them Run Again started,
 * and each unreviewed error run's first clean later run.
 *
 * The controller reads them for the whole page in three statements, see
 * {@see \App\Tasks\Jobs\TaskJobRepository::retryIdsFor()},
 * {@see \App\Tasks\Jobs\TaskJobRepository::ranAgainIdsFor()}, and
 * {@see \App\Tasks\Jobs\TaskJobRepository::laterSuccessesFor()}.
 */
final readonly class TaskRunLinks
{
    /** @var array<int, true> */
    private array $ranAgain;

    /**
     * @param array<int, list<int>> $retries        Retry ids newest first, by the run they retry.
     * @param array<int, int>       $laterSuccesses The first clean later run, by unreviewed error run.
     * @param list<int>             $ranAgain       The retries that Run Again started.
     */
    public function __construct(
        private array $retries = [],
        private array $laterSuccesses = [],
        array $ranAgain = [],
    ) {
        $this->ranAgain = array_fill_keys($ranAgain, true);
    }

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

    /**
     * Whether Run Again started the retry `$retryId`, so the run it retries says it ran again as it,
     * where a retry that Retry Failed or Retry Blocked started says the run was retried as it.
     */
    public function ranAgain(int $retryId): bool
    {
        return isset($this->ranAgain[$retryId]);
    }

    /** The first clean run of the same task and paths after this unreviewed error run. */
    public function laterSuccessOf(int $jobId): ?int
    {
        return $this->laterSuccesses[$jobId] ?? null;
    }
}
