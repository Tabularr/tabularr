<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\TrashLedgerCopies;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;

/**
 * Queues Record Trash Drives at the first start after an upgrade, when a trash copy has no
 * recorded volume. The ledger question reads the database alone, so the start opens no trash
 * folder.
 */
final class FindTrashFoldersLauncher
{
    public function __construct(
        private readonly TrashLedgerCopies $ledger,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<bool> True when the task was queued. */
    public function launchIfOwed(): Result
    {
        $owed = $this->ledger->withoutVolume(1)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return $owed;
        }
        if ($owed->getValue() === []) {
            return Result::successWithBool(false, 'Every trash copy has its volume recorded.', LogLevel::Debug);
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(FindTrashFoldersSystemTask::class),
            'trigger_source' => 'auto',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailureOrNoOp()) {
            return $launched;
        }

        return Result::successWithBool(true, NameMark::fromStars('*Record Trash Drives* queued after the upgrade.'), LogLevel::Info);
    }
}
