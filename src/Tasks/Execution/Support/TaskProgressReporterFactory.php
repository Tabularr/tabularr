<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Events\EventFlusher;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Batch\Progress\RunStopWrites;
use App\Tasks\Jobs\TaskJobLifecycleRepository;

class TaskProgressReporterFactory
{
    public function __construct(
        private readonly \App\Core\Utils\MonotonicClock $monotonicClock,
        private readonly TaskJobLifecycleRepository $taskJobLifecycleRepository,
        private readonly MercurePublisher           $mercurePublisher,
        private readonly ResultHandler              $resultHandler,
        private readonly EventFlusher               $eventFlusher,
        private readonly RunStopWrites              $runStopWrites,
    ) {}

    public function create(int $jobId, string $taskKey, ?int $mediaFileId = null): TaskProgressReporter
    {
        return new TaskProgressReporter(
            $this->monotonicClock,
            $this->taskJobLifecycleRepository,
            $this->mercurePublisher,
            $this->resultHandler,
            $jobId,
            $taskKey,
            $mediaFileId,
            $this->eventFlusher,
            $this->runStopWrites,
        );
    }
}
