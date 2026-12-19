<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\History\DryRunLeftOutRows;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Housekeeping\TaskResultRetention;
use App\Tasks\Jobs\TaskJob;

/**
 * The files a finished dry run found, which Run for Real on the files it found takes in place of
 * the dry run's whole scope: the files it would change, failed on, or put off, in the task's own
 * unit, less the rows a person left out by clearing their check boxes. The dry run's list is read
 * from its rows, so the offer holds only while the task history keeps them.
 */
class DryRunFoundFiles
{
    public function __construct(
        private readonly TaskFileHistoryRepository $history,
        private readonly DryRunLeftOutRows $leftOutRows,
        private readonly TaskResultRetention $retention,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Whether `$job` is a finished dry run that has not run for real, whose files a person can
     * still choose. `$ranForReal` says whether a real run of it exists.
     */
    public static function chooses(TaskJob $job, bool $ranForReal): bool
    {
        return $job->isDryRun() && !$ranForReal && in_array($job->status, ['completed', 'completed_with_errors'], true);
    }

    /**
     * What the dry run's footer offers beside Run for Real, or null when it offers
     * nothing more: a dry run that waits, works, or did not finish, one that ran for real, and one
     * that found nothing to change and nothing it could not judge.
     */
    public function offerFor(TaskJob $job, bool $ranForReal, int $now): ?FoundFilesOffer
    {
        if (!self::chooses($job, $ranForReal) || $job->resultWouldChange + $job->resultChanged + $job->resultFailed + $job->resultDeferred < 1) {
            return null;
        }
        $clearedDays = $this->clearedDays($job, $now);
        if ($clearedDays > 0) {
            return FoundFilesOffer::cleared($clearedDays);
        }
        $counts = $this->history->foundCountsOfDryRun($job->id)->log($this->resultHandler, __METHOD__);
        if ($counts->isFailure()) {
            return null;
        }
        $count = $job->reportUnit->groupsFiles() ? $counts->getValue()['units'] : $counts->getValue()['files'];
        if ($count > 0) {
            return FoundFilesOffer::ready($count);
        }
        $leftOut = $this->leftOutOf($job);

        return $leftOut['files'] !== [] || $leftOut['units'] !== [] ? FoundFilesOffer::noneChecked() : null;
    }

    /**
     * The files the real run takes, with the paths the dry run listed them at, or a refusal that
     * says why none can be taken.
     *
     * @return Result<list<array{path: string, listed_path: string, unit_id: int}>>
     */
    public function filesFor(TaskJob $job, int $now): Result
    {
        $clearedDays = $this->clearedDays($job, $now);
        if ($clearedDays > 0) {
            return Result::invalidArgumentFailure(FoundFilesOffer::cleared($clearedDays)->refusal(new TaskResultWording()), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $files = $this->history->foundFilesOfDryRun($job->id)->log($this->resultHandler, __METHOD__);
        if ($files->isFailure()) {
            return $files;
        }
        if ($files->getValue() === []) {
            return Result::noOp('Dry run #' . $job->id . ' found no file to run for real, or every file it found is unchecked.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $files;
    }

    /**
     * How many files, and seasons or titles, the real run takes, without reading their paths, or a
     * refusal that says why none can be taken, as {@see filesFor()} refuses.
     *
     * @return Result<array{files: int, units: int}>
     */
    public function countsFor(TaskJob $job, int $now): Result
    {
        $clearedDays = $this->clearedDays($job, $now);
        if ($clearedDays > 0) {
            return Result::invalidArgumentFailure(FoundFilesOffer::cleared($clearedDays)->refusal(new TaskResultWording()), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $counts = $this->history->foundCountsOfDryRun($job->id)->log($this->resultHandler, __METHOD__);
        if ($counts->isFailure()) {
            return $counts;
        }
        if ($counts->getValue()['files'] < 1) {
            return Result::noOp('Dry run #' . $job->id . ' found no file to run for real, or every file it found is unchecked.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $counts;
    }

    /**
     * The rows a person left out, as each file row's place in the run and each season or title row's id.
     *
     * @return array{files: list<int>, units: list<int>}
     */
    public function leftOutOf(TaskJob $job): array
    {
        $leftOut = $this->leftOutRows->of($job->id)->log($this->resultHandler, __METHOD__);

        return $leftOut->isSuccess() ? $leftOut->getValue() : ['files' => [], 'units' => []];
    }

    /**
     * Leaves a row of a finished dry run out of its real run, or puts it back. A dry run that waits,
     * works, did not finish, or already ran for real refuses, because the choice would change nothing.
     *
     * @return Result<int>
     */
    public function choose(TaskJob $job, bool $ranForReal, int $id, bool $unit, bool $leftOut): Result
    {
        if (!self::chooses($job, $ranForReal)) {
            return Result::invalidArgumentFailure('Only a finished dry run that has not run for real lets you choose its files.', LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->leftOutRows->choose($job->id, $id, $unit, $leftOut);
    }

    /**
     * The days after which the task history cleared a part of the dry run's list that the real run
     * would take, or 0 while it keeps it all: every row after the result age, and the files it put
     * off, which are listed as skipped, after the age of skipped and unchanged files.
     */
    private function clearedDays(TaskJob $job, int $now): int
    {
        if ($this->retention->resultsCleared($job, $now)) {
            return $this->retention->resultDays();
        }

        return $job->resultDeferred > 0 && $this->retention->noopsCleared($job, $now) ? $this->retention->noopDays() : 0;
    }
}
