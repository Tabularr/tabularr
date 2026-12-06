<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * Every write that can move a script task out of On: the user's switch, a file that changed on
 * disk, a check's answer, a file that left the folder, and a built-in task that took its key or
 * name.
 *
 * A script that stops being On leaves the registry, and no worker claims a job whose task is
 * not there, so its queued jobs fail with the launch refusal rather than wait, whichever write
 * stopped it. A job that already runs keeps running, because its worker loaded the approved
 * code. The user's moves tell an open Settings → Script Tasks page through
 * {@see ScriptTaskChangeNotifier}, and the probe run tells it once for all of its own.
 */
class ScriptTaskSwitch
{
    public function __construct(
        private readonly ScriptTaskRepository $repository,
        private readonly ScriptTaskCatalog $catalog,
        private readonly TaskQueueRepository $queue,
        private readonly TaskJobLifecycleRepository $jobs,
        private readonly MercurePublisher $publisher,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly ScriptTaskChangeNotifier $notifier,
        private readonly TaskRegistry $taskRegistry,
    ) {}

    /**
     * Switches a script on with the fingerprint the user confirmed.
     *
     * @return Result<null>
     */
    public function switchOn(string $fileName, string $sha256): Result
    {
        return $this->notifyingIfMoved($this->repository->switchOn($fileName, $sha256));
    }

    /**
     * Switches a script off and fails its queued jobs.
     *
     * @return Result<null>
     */
    public function switchOff(string $fileName): Result
    {
        return $this->failingQueued($fileName, $this->repository->switchOff($fileName));
    }

    /**
     * Switches an On script off as Changed and fails its queued jobs.
     *
     * @return Result<null>
     */
    public function markChanged(string $fileName): Result
    {
        return $this->failingQueued($fileName, $this->repository->markChanged($fileName));
    }

    /**
     * Removes the record of a file that left the folder.
     *
     * @return Result<null>
     */
    public function remove(string $fileName): Result
    {
        return $this->notifyingIfMoved($this->repository->remove($fileName));
    }

    /**
     * Records a check's answer, and fails the queued jobs of a script the answer moved out of
     * On, as Changed or Failed.
     *
     * @return Result<ScriptTaskStateMove>
     */
    public function recordProbe(ScriptTaskProbeAnswer $answer): Result
    {
        $recorded = $this->repository->recordProbe($answer);
        if ($recorded->isSuccess() && $recorded->getValue()->leftOn()) {
            $this->failQueuedJobs($answer->fileName);
        }

        return $recorded;
    }

    /**
     * Marks every file that left the folder Missing, and fails the queued jobs of each one that
     * was On.
     *
     * @param list<string> $present The names the folder holds now.
     * @return Result<int> How many rows became Missing.
     */
    public function markMissing(array $present): Result
    {
        $marked = $this->repository->markMissing($present);
        if ($marked->isFailure()) {
            return $marked;
        }
        foreach ($marked->getValue() as $move) {
            if ($move->leftOn()) {
                $this->failQueuedJobs($move->fileName);
            }
        }

        return Result::successWithInt(count($marked->getValue()), $marked->getMessage(), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives a file that returned with the fingerprint of its latest check the state it had
     * before it left.
     *
     * @return Result<null>
     */
    public function markReturned(string $fileName, string $sha256): Result
    {
        return $this->repository->markReturned($fileName, $sha256);
    }

    /**
     * Moves each On script that a built-in task's key or name keeps out of the registry to
     * Failed, with the clash as its reason, and fails its queued jobs. An upgrade that brings
     * such a task reaches the script here without a check of the file.
     *
     * @return Result<int> How many scripts failed.
     */
    public function failClashes(): Result
    {
        $failed = 0;
        foreach ($this->catalog->clashes(array_values($this->taskRegistry->builtIn())) as $fileName => $reason) {
            $moved = $this->repository->markFailed($fileName, $reason)->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                return $moved;
            }
            if ($moved->isSuccess()) {
                $this->notifier->changed();
                $this->failQueuedJobs($fileName);
                $failed++;
            }
        }

        return Result::successWithInt($failed, $failed . ' script tasks clash with a built-in task.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Fails the queued jobs of every script with its launch refusal, which is how a run that was
     * waiting ends when script tasks go off. It reads the table and no file.
     */
    public function failEveryQueuedJob(): void
    {
        foreach ($this->catalog->rows() as $row) {
            $this->failQueuedJobs($row->fileName);
        }
    }

    /**
     * @param Result<null> $moved
     * @return Result<null>
     */
    private function notifyingIfMoved(Result $moved): Result
    {
        if ($moved->isSuccess()) {
            $this->notifier->changed();
        }

        return $moved;
    }

    /**
     * @param Result<null> $moved
     * @return Result<null>
     */
    private function failingQueued(string $fileName, Result $moved): Result
    {
        if (!$moved->isSuccess()) {
            return $moved;
        }
        $this->notifier->changed();
        $this->failQueuedJobs($fileName);

        return $moved;
    }

    /**
     * Fails every queued job of the script in $fileName with its launch refusal. A key a
     * built-in task holds launches that task, so its queued jobs are left to run it.
     */
    private function failQueuedJobs(string $fileName): void
    {
        $row = $this->repository->find($fileName)->log($this->resultHandler, __METHOD__);
        $taskKey = $row->isSuccess() ? $row->getValue()?->taskKey : null;
        if ($taskKey === null || isset($this->taskRegistry->builtIn()[$taskKey])) {
            return;
        }

        $refusal = $this->taskRegistry->scriptLaunchRefusal($taskKey)
            ?? sprintf(ScriptTaskLoader::SWITCHED_OFF, $this->catalog->labelOf($taskKey) ?? $fileName);
        $queued = $this->queue->queuedJobIds($taskKey)->log($this->resultHandler, __METHOD__);
        foreach ($queued->isSuccess() ? $queued->getValue() : [] as $jobId) {
            $failed = $this->jobs->markFinished($jobId, JobLifecycle::Failed->value, $refusal)->log($this->resultHandler, __METHOD__);
            if (!$failed->isSuccess()) {
                continue;
            }
            $this->publisher->publishJobQueued($jobId, $taskKey, JobLifecycle::Failed->value)->log($this->resultHandler, __METHOD__);
            $this->logger->info('Failed queued task #' . $jobId . ', because ' . LogText::name($fileName) . ' does not run.', LogCategory::forClass(self::class));
        }
    }
}
