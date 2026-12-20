<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationOutbox;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputNotifier;

/**
 * Raises `task.finished` and `task.failed` at a job's first terminal write, and tells the open
 * Staged Files pages of an output the run left partly in place.
 *
 * {@see \App\Tasks\Jobs\TaskJobLifecycleRepository} calls {@see ended()} from each write that can
 * end a started run, and only when that write wins, so a run is told once whichever path ended it.
 * A cancel raises no event. The event is raised with the fallback sentence, and {@see TaskRunEventRecorder}
 * hands it the Events page sentence through {@see describe()} before the process flushes.
 */
class TaskEndNotifier
{
    public function __construct(
        private readonly NotificationOutbox $outbox,
        private readonly TaskJobRepository $jobs,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
        private readonly StagedOutputNotifier $stagedOutputs,
    ) {}

    /** Tells what follows from a job that just took its terminal status, which is already written. */
    public function ended(int $jobId, string $status): void
    {
        $this->stagedOutputs->runsEnded([$jobId]);
        $type = match ($status) {
            JobLifecycle::Completed->value => NotificationEventType::TaskFinished,
            JobLifecycle::Failed->value, JobLifecycle::CompletedWithErrors->value => NotificationEventType::TaskFailed,
            default => null,
        };
        if ($type === null || !$this->outbox->wants($type)) {
            return;
        }

        $job = $this->jobs->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure()) {
            return;
        }
        $record = $job->getValue();
        $definition = $this->taskRegistry->get($record->taskKey);
        $taskName = $definition?->getLabel() ?? $record->taskKey;
        $startedByPerson = TaskRunEventRecorder::isStartedByPerson($record->origin);
        // A system task keeps no counts, so its outcome says whether it changed something.
        $changed = $definition?->isSystemTask() === true ? null : $record->resultChanged > 0;

        $this->outbox->raise($type === NotificationEventType::TaskFinished
            ? NotificationEvent::taskFinished($jobId, $taskName, '', $record->taskKey, $startedByPerson, $changed)
            : NotificationEvent::taskFailed($jobId, $taskName, '', $record->taskKey, $startedByPerson, $changed));
    }

    /**
     * Gives the job's held end events the sentence the Events page records for the run, and
     * a system task's own answer to whether it changed something.
     */
    public function describe(int $jobId, string $sentence, ?bool $changed = null): void
    {
        $this->outbox->reword($jobId, $sentence, $changed);
    }
}
