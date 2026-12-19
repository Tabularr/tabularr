<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Connections\Registry\ConnectionDataClearRepository;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;

/** Launches Clear Connection Data when a connection is owed a clear and no run of it is unfinished. */
class ConnectionDataClearLauncher
{
    public function __construct(
        private readonly ConnectionDataClearRepository $repository,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param int $restSeconds How long after a run ended the next one waits, so a run that fails
     *        at once is not started over and over.
     * @return Result<bool> whether a run was launched
     */
    public function launchIfOwed(string $triggerSource, int $restSeconds = 0): Result
    {
        $owed = $this->repository->owed();
        if ($owed->isFailure()) {
            return $owed;
        }
        if ($owed->getValue() === []) {
            return self::answer(false);
        }
        $taskKey = $this->taskRegistry->keyFor(ConnectionDataClearSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey);
        if ($active->isFailure()) {
            return $active;
        }
        if ($active->getValue() > 0) {
            return self::answer(false);
        }
        if ($restSeconds > 0) {
            $recent = $this->jobs->countFinishedWithinSeconds($taskKey, $restSeconds);
            if ($recent->isFailure()) {
                return $recent;
            }
            if ($recent->getValue() > 0) {
                return self::answer(false);
            }
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $taskKey,
            'target_paths'   => [],
            'target_summary' => implode(', ', array_column($owed->getValue(), 'name')),
            'trigger_source' => $triggerSource,
        ])->log($this->resultHandler, __METHOD__);

        return $launched->isFailure()
            ? Result::runtimeFailure(ReaderMessage::of($launched))->withCause($launched)->withCategory(LogCategory::forClass(self::class))
            : self::answer(true);
    }

    /** @return Result<bool> */
    private static function answer(bool $launched): Result
    {
        return Result::successWithBool($launched, $launched ? NameMark::fromStars('*Clear Connection Data* launched.') : NameMark::fromStars('No run of *Clear Connection Data* is needed.'), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
