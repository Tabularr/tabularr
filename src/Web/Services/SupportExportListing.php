<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Backup\SupportExport\SupportExportFiles;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\CreateSupportExportSystemTask;
use App\Tasks\System\SupportLogsExportSystemTask;

/**
 * The support export files the Support section of the Logs page offers to download, each kind
 * with its Download buttons.
 *
 * A kind whose newest run failed offers no file. The files left in the support folder then come
 * from an earlier export, and a Download button beside the failed run's line would read as the
 * file that run was to write.
 */
final readonly class SupportExportListing
{
    public function __construct(
        private SupportExportFiles $files,
        private TaskJobRepository $jobs,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    /** @return list<array{name: string, button: string, size_bytes: int}> */
    public function database(): array
    {
        return $this->lastRunFailed(CreateSupportExportSystemTask::class) ? [] : $this->files->database();
    }

    /** @return list<array{name: string, button: string, size_bytes: int}> */
    public function logs(): array
    {
        return $this->lastRunFailed(SupportLogsExportSystemTask::class) ? [] : $this->files->logs();
    }

    /** @param class-string $task */
    private function lastRunFailed(string $task): bool
    {
        $failed = $this->jobs->lastEndedRunFailed($this->taskRegistry->keyFor($task))->log($this->resultHandler, __METHOD__);

        return $failed->isSuccess() && $failed->getValue() === true;
    }
}
