<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedNameTrade;
use App\Library\Rename\OwedNameTradeRepository;
use App\Library\Rename\OwedRenameRun;
use App\Library\Rename\OwedRenameRunRepository;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\OwedSidecarMoves;
use App\Library\Rename\OwedTitleFolderMove;
use App\Library\Rename\OwedTitleFolderMoveRepository;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecordRepository;
use App\Tasks\Batch\Processors\StoppedWriters;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Queues Finish Stopped Renames once a run ended in the middle of a rename, so nobody has to start
 * anything for its files to have their names again.
 *
 * Such a run leaves a row that names its process. The first look is at the start of the background
 * runner, which finds what a power cut, an update, or a restart of Tabularr stopped, and the later ones
 * find a run that a person canceled and a worker that died. It reads only the database and whether each
 * process runs, so a silent share never holds the background runner. A row that could not be finished
 * says when its next attempt may begin.
 */
final class StoppedRenamesDuty implements BackgroundDuty
{
    private ?float $lastTick = null;

    /**
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads whether the process that wrote a row runs.
     */
    public function __construct(
        private readonly OwedNameTradeRepository   $trades,
        private readonly OwedSidecarMoveRepository $sidecarMoves,
        private readonly OwedFileRecordRepository  $fileRecords,
        private readonly OwedRenameRunRepository   $renameRuns,
        private readonly OwedTitleFolderMoveRepository $titleFolderMoves,
        private readonly TaskHandler               $taskHandler,
        private readonly TaskRegistry              $taskRegistry,
        private readonly TaskJobRepository         $jobs,
        private readonly MonotonicClock            $clock,
        private readonly ResultHandler             $handler,
        private readonly ?\Closure                 $presenceOf = null,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'stopped-renames';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(SettingsRegistry::STOPPED_RENAME_LOOK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        if (!$this->isAnyDue()) {
            return Result::noOp();
        }
        $taskKey = $this->taskRegistry->keyFor(FinishStoppedRenamesSystemTask::class);
        $active = $this->jobs->countActiveByTaskKey($taskKey)->log($this->handler, __METHOD__);
        if ($active->isFailure() || $active->getValue() > 0) {
            return Result::noOp();
        }
        $launched = $this->taskHandler->launch(['task_key' => $taskKey, 'trigger_source' => 'auto'])->log($this->handler, __METHOD__);

        return $launched->isFailure() ? Result::noOp() : Result::success();
    }

    /** Whether the process of any row has ended and the row's next attempt may begin. */
    private function isAnyDue(): bool
    {
        $now = time();
        $presenceOf = $this->presenceOf ?? StoppedWriters::presenceOf(...);
        $trades = $this->trades->all()->log($this->handler, __METHOD__);
        $sidecarMoves = $this->sidecarMoves->all()->log($this->handler, __METHOD__);
        $fileRecords = $this->fileRecords->all()->log($this->handler, __METHOD__);
        $renameRuns = $this->renameRuns->all()->log($this->handler, __METHOD__);
        $titleFolderMoves = $this->titleFolderMoves->all()->log($this->handler, __METHOD__);
        $rows = [
            ...$trades->isSuccess() ? $trades->getValue() : [],
            ...$sidecarMoves->isSuccess() ? $sidecarMoves->getValue() : [],
            ...$fileRecords->isSuccess() ? $fileRecords->getValue() : [],
            ...$renameRuns->isSuccess() ? $renameRuns->getValue() : [],
            ...$titleFolderMoves->isSuccess() ? $titleFolderMoves->getValue() : [],
        ];

        return array_any($rows, static fn(OwedNameTrade|OwedSidecarMoves|OwedFileRecord|OwedRenameRun|OwedTitleFolderMove $row): bool => $row->note->isDue($now) && $presenceOf($row->writer) === ProcessPresence::Gone);
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
