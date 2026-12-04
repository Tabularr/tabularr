<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Events\EventRepository;
use App\Core\Events\EventType;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;

/**
 * Records how a run ended on the Events page when the process that ran it could not, as that
 * process would have. A worker that was stopped, killed or crashed, or that died before it
 * reported back, stores no end row, while its start row may already be stored.
 *
 * It records only for a run whose row ended with the status the caller ended it with, and only
 * when no end row of that kind is stored for the run. The sentence takes the task's label.
 */
class StoppedRunEvent
{
    public function __construct(
        private readonly TaskJobRepository    $jobs,
        private readonly TaskRegistry         $taskRegistry,
        private readonly TaskRunEventRecorder $runEvents,
        private readonly EventRepository      $events,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /**
     * Records the end of run `$jobId`, which `$ended` ended, with `$sentence` around the task's
     * label. A failure sentence stays as written at `$failureLevel` Notice, and at Warning or
     * Error it becomes "'<label>' failed.", because the log already holds that technical line.
     * `$neverStarted` records nothing for a run a worker started after all.
     */
    public function record(
        int $jobId,
        JobLifecycle $ended,
        string $sentence,
        LogLevel $failureLevel = LogLevel::Notice,
        bool $neverStarted = false,
    ): void {
        $after = $this->jobs->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($after->isFailure()) {
            return;
        }
        $job = $after->getValue();
        $definition = $this->taskRegistry->get($job->taskKey);
        if ($definition === null || $job->status !== $ended->value) {
            return;
        }
        if ($neverStarted && $job->startedAt !== null) {
            return;
        }
        $stored = $this->events->hasJobEvent($jobId, self::endType($ended))->log($this->resultHandler, __METHOD__);
        if ($stored->isSuccess() && $stored->getValue()) {
            return;
        }

        $this->runEvents->finished(
            $jobId,
            $job->origin,
            $definition,
            $ended->value,
            sprintf($sentence, $definition->getLabel()),
            null,
            $failureLevel,
        );
    }

    /** The event a run ending with `$status` records, as {@see TaskRunEventRecorder::finished()} picks it. */
    private static function endType(JobLifecycle $status): EventType
    {
        return match ($status) {
            JobLifecycle::Failed, JobLifecycle::CompletedWithErrors => EventType::TaskFailed,
            JobLifecycle::Canceled => EventType::TaskCanceled,
            default => EventType::TaskFinished,
        };
    }
}
