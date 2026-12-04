<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\ExportAsCsvSystemTask;
use App\Tasks\System\ViewExport\ViewCsvFile;

/**
 * The file a finished Export Table View as CSV run saved, which the Task Monitor offers and the
 * download serves. Any other run, an unfinished one or a deleted file names none, so a run id
 * reaches nothing else on the disk.
 */
final readonly class ExportedViewFiles
{
    public function __construct(
        private TaskJobRepository $taskJobRepository,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    /** The run's file, or null. */
    public function pathOf(int $jobId): ?string
    {
        if ($jobId < 1) {
            return null;
        }
        $job = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure()) {
            return null;
        }
        $run = $job->getValue();
        if ($run->taskKey !== $this->taskRegistry->keyFor(ExportAsCsvSystemTask::class)
            || !in_array($run->status, ['completed', 'completed_with_errors'], true)) {
            return null;
        }
        $path = ViewCsvFile::path($jobId);

        return is_file($path) ? $path : null;
    }

    /** The download's address for the run, or "" when it saved no file. */
    public function downloadUrl(int $jobId): string
    {
        return $this->pathOf($jobId) === null ? '' : '/ui/tasks/' . $jobId . '/export';
    }
}
