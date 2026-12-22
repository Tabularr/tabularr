<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * What the runs of one read were given to work on, read from `job_inputs` when a reader first asks.
 *
 * A list of runs asks for no file list, so the pages, the queue, and the background runner read the
 * runs alone. The first run asked for its list reads the lists of every run of the same read with one
 * query, so a page that needs them all still asks once. A plan is read for the one run that is asked,
 * because only a run's own work, a retry, and an undo need it, and one plan can be many megabytes.
 */
final class JobInputs
{
    /** @var Result<array<int, string>>|null the stored lists by job id once they were read */
    private ?Result $targetPaths = null;

    /** @var Result<array<int, string>>|null the plans without their entries by job id once they were read */
    private ?Result $planChoices = null;

    /** @param list<int> $jobIds the runs of the read */
    private function __construct(
        private readonly JobInputRepository $repository,
        private readonly array $jobIds,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @param list<int> $jobIds every run of the read, so the first one asked reads the lists of all */
    public static function from(JobInputRepository $repository, array $jobIds, ResultHandler $resultHandler): self
    {
        return new self($repository, $jobIds, $resultHandler);
    }

    /**
     * The stored list of one run, as the JSON text of the column, or an empty text when it has none.
     *
     * @return Result<string>
     */
    public function targetPaths(int $jobId): Result
    {
        $this->targetPaths ??= $this->repository->targetPaths($this->jobIds)->log($this->resultHandler, __METHOD__);
        if ($this->targetPaths->isFailure()) {
            return $this->targetPaths;
        }

        return Result::successWithString($this->targetPaths->getValue()[$jobId] ?? '');
    }

    /**
     * Hands each path of one run's list to `$onPath`, read from the database a path at a time.
     *
     * @param \Closure(string): void $onPath
     * @return Result<int> how many paths it handed over
     */
    public function eachTargetPath(int $jobId, \Closure $onPath): Result
    {
        return $this->repository->eachTargetPath($jobId, $onPath)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The stored plan of one run without its entries, as JSON text, or an empty text when it has none.
     * The first run asked reads them for every run of the read, as {@see targetPaths()} does.
     *
     * @return Result<string>
     */
    public function planChoices(int $jobId): Result
    {
        $this->planChoices ??= $this->repository->planChoices($this->jobIds)->log($this->resultHandler, __METHOD__);
        if ($this->planChoices->isFailure()) {
            return $this->planChoices;
        }

        return Result::successWithString($this->planChoices->getValue()[$jobId] ?? '');
    }

    /**
     * The stored plan of one run, as the JSON text of the column, or an empty text when it has none.
     *
     * @return Result<string>
     */
    public function plan(int $jobId): Result
    {
        return $this->repository->plan($jobId)->log($this->resultHandler, __METHOD__);
    }
}
