<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\OwedTrashRecords;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use Override;

/**
 * Queues Record Trash Moves once a move into the trash that no ledger records has no owner
 * left. A run that was stopped, reached its time limit, or was killed ends with its process, so
 * no run records those moves itself, and this pass also finds the moves of a run the power cut
 * ended. It reads only the database, so a silent share never holds the background runner.
 */
final class OwedTrashRecordDuty implements BackgroundDuty
{
    private ?float $lastTick = null;

    public function __construct(
        private readonly OwedTrashRecords $records,
        private readonly OwedTrashRecordOwners $owners,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly StagedOutputRepository $stagedOutputs,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'owed-trash-records';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(SettingsRegistry::OWED_TRASH_RECORD_LOOK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $any = $this->records->any()->log($this->handler, __METHOD__);
        if ($any->isFailure() || $any->getValue() !== 1 || !$this->anyOver()) {
            return Result::noOp();
        }

        $taskKey = $this->taskRegistry->keyFor(RecordTrashMovesSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        $launched = $this->taskHandler->launch(['task_key' => $taskKey, 'trigger_source' => 'auto'])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Whether any owed record's owner ended, asked with fresh process answers each pass. */
    private function anyOver(): bool
    {
        $owners = clone $this->owners;
        $now = time();
        $after = 0;
        // A move a Staged Files row names waits for that row's Accept or Reject, so it queues nothing.
        $held = $this->stagedOutputs->heldTrashPathKeys()->log($this->handler, __METHOD__);
        if ($held->isFailure()) {
            return false;
        }
        do {
            $page = $this->records->after($after)->log($this->handler, __METHOD__);
            if ($page->isFailure()) {
                return false;
            }
            foreach ($page->getValue() as $record) {
                if ($owners->isOver($record, $now) && !isset($held->getValue()[PathNormalizer::onDiskKey($record->trashPath)])) {
                    return true;
                }
                $after = $record->id;
            }
        } while (count($page->getValue()) === SettingsRegistry::OWED_TRASH_RECORD_PAGE);

        return false;
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
