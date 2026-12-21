<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Looks once after Tabularr starts for a backup from before an update that is still not
 * compressed, and queues Compress Update Backups while one waits and Compress Backups is on.
 *
 * An update queues the task itself, through `bin/migrate.php`, but a copy can stay plain after
 * that: Compress Backups was turned on after the update, the queue refused the run, a person
 * stopped it, or the copy waited beside the database because the backup folder could not take it
 * then. Without this look such a copy waits for the next update or a person's Run Task, and takes
 * its whole size meanwhile. The run waits for the end of the startup wait, as every run Tabularr
 * starts by itself does, through {@see CompressUpdateBackupsLauncher}.
 *
 * The look is the first pass of the launch's first runner. A runner that a recycle starts after
 * the startup wait has ended looks no more, because the first runner of its launch looked, so a
 * run that fails is not queued again at every recycle. Nothing is queued beside a run of the task
 * that is unfinished, as the one an update has just queued.
 */
final class CompressUpdateBackupsDuty implements BackgroundDuty
{
    private bool $looked = false;

    public function __construct(
        private readonly CompressUpdateBackupsLauncher $launcher,
        private readonly AfterStartupLauncher $afterStartup,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskJobRepository $jobs,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'compress-update-backups';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->looked ? PHP_INT_MAX : 0;
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->looked) {
            return Result::noOp();
        }
        $this->looked = true;
        if (!$this->afterStartup->holds()) {
            return Result::noOp();
        }
        $unfinished = $this->jobs->countActiveByTaskKey($this->taskRegistry->keyFor(CompressUpdateBackupsSystemTask::class))->log($this->handler, __METHOD__);
        if ($unfinished->isFailure() || $unfinished->getValue() > 0) {
            return Result::noOp();
        }
        $queued = $this->launcher->queueAfterStart()->log($this->handler, __METHOD__);

        return $queued->isSuccess() && $queued->getValue() ? Result::success() : Result::noOp();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
