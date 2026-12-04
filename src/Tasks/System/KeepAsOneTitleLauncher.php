<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * Launches Keep as One Title for one pair, and says whether it runs now or waits for a scan.
 *
 * The target is the folder the kept title takes, so the launch passes the library check every
 * launch passes. The task conflicts with every scan-family task, so the engine queues it behind
 * a running scan and starts no scan while it runs.
 */
final class KeepAsOneTitleLauncher
{
    public function __construct(
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskQueueRepository $queue,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @return Result<string> The notice the page shows.
     */
    public function launch(int $pairId, string $folder, string $triggerSource): Result
    {
        $taskKey = $this->taskRegistry->keyFor(KeepAsOneTitleSystemTask::class);
        $launched = $this->taskHandler->launch([
            'task_key'       => $taskKey,
            'options'        => ['moved_title_pair_id' => $pairId],
            'target_paths'   => [$folder],
            'trigger_source' => $triggerSource,
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            return $launched;
        }
        $job = Cast::toStringKeyedArray($launched->getValue());
        if (!Cast::toBool($job['queued_only'] ?? false)) {
            return Result::successWithString(
                'Keep as One Title runs now and keeps the title at ' . $folder . '. Scan & Update reads it again next.',
                'Keep as One Title launched.',
                LogLevel::Info,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $scan = $this->runningConflict($taskKey);

        return Result::successWithString(
            $scan === null
                ? 'Keep as One Title is queued and runs once a worker is free. The task list shows it.'
                : 'Keep as One Title waits for ' . $scan . ' to finish, then runs. The task list shows it.',
            'Keep as One Title queued.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** The label of a running task the fold waits for, or null when none runs. */
    private function runningConflict(string $taskKey): ?string
    {
        $definition = $this->taskRegistry->get($taskKey);
        $running = $this->queue->summarizeRunningByTaskKey()->log($this->resultHandler, __METHOD__);
        if ($definition === null || $running->isFailure()) {
            return null;
        }
        foreach ($this->taskRegistry->conflictingTaskKeys($definition) as $conflict) {
            if (($running->getValue()[$conflict] ?? 0) > 0) {
                return $this->taskRegistry->get($conflict)?->getLabel() ?? null;
            }
        }

        return null;
    }
}
