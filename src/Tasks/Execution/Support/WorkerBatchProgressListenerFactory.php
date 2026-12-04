<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;

/**
 * Stateless factory for {@see WorkerBatchProgressListener}.
 *
 * The listener carries per-run state, meaning the bound reporter, the job id and its own
 * dedup set, so it must be built fresh for each job. This factory injects the shared
 * collaborators and takes the run-specific values as create() arguments.
 */
class WorkerBatchProgressListenerFactory
{
    public function __construct(
        private readonly DiscoveredFilesRecorder $discoveredFilesRecorder,
        private readonly MercurePublisher        $mercurePublisher,
        private readonly ResultHandler           $resultHandler,
    ) {}

    public function create(
        TaskProgressReporter $reporter,
        int                  $jobId,
        string               $taskKey,
        ?string              $primaryPath,
        ?BatchRunStages      $stages = null,
    ): WorkerBatchProgressListener {
        return new WorkerBatchProgressListener(
            $this->discoveredFilesRecorder,
            $this->mercurePublisher,
            $reporter,
            $this->resultHandler,
            $jobId,
            $taskKey,
            $primaryPath,
            $stages,
        );
    }
}
