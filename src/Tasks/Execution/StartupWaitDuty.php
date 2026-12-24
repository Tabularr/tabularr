<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Background\BackgroundDuty;
use App\Core\Background\RunnerStartupWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Keeps the startup wait for the runs that are in the queue already.
 *
 * A run Tabularr started by itself can still wait in the queue when Tabularr restarts, for the end of the
 * earlier start's wait or for a worker, and would then start inside the first minutes of the new start. So
 * the first runner of a launch moves the start of each such run to the end of the new wait, before the
 * scheduling duty starts anything.
 *
 * A held run keeps its start as a time of day, while the wait is measured on the monotonic clock, so a clock
 * that is set back meanwhile, as a small computer without a battery clock does when it learns the time, would
 * hold the run for as long as the clock went back. So once the wait has ended, the runner lets every run start
 * that the wait alone still holds. A run that waits for a start a person, a schedule, or another app chose is
 * left as it is, see {@see \App\Tasks\Jobs\TaskJob::STARTUP_WAIT_OPTION}.
 */
final class StartupWaitDuty implements BackgroundDuty
{
    /** How often the duty is asked once nothing is left for it to do in this process. */
    private const int DONE_SECONDS = 3600;

    private bool $hasHeld = false;

    private bool $hasEnded = false;

    public function __construct(
        private readonly RunnerStartupWait $startupWait,
        private readonly TaskHandler       $taskHandler,
        private readonly ResultHandler     $resultHandler,
        private readonly LoggerInterface   $logger,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'startup-wait';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return match (true) {
            $this->hasEnded => self::DONE_SECONDS,
            $this->hasHeld  => $this->startupWait->secondsLeft(),
            default         => 0,
        };
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        $left = $this->startupWait->secondsLeft();
        if (!$this->hasHeld) {
            $this->hasHeld = true;
            if ($left > 0 && $this->startupWait->beganTheWait()) {
                return $this->said($this->taskHandler->holdForStartupWait($left), 'The start of %s that Tabularr had queued by itself before it restarted moved to the end of the startup wait.');
            }
        }
        if ($left > 0 || $this->hasEnded) {
            return Result::noOp();
        }
        $this->hasEnded = true;

        return $this->said($this->taskHandler->endStartupWait(), 'The startup wait has ended and the clock was set back meanwhile, so %s that waited for its end can start now.');
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}

    /**
     * @param Result<int> $moved
     * @return Result<null>
     */
    private function said(Result $moved, string $line): Result
    {
        $moved->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure() || $moved->getValue() === 0) {
            return Result::noOp();
        }
        $this->logger->verbose(sprintf($line, CountFormatter::withNoun($moved->getValue(), 'run', 'runs')), LogCategory::forClass(self::class));

        return Result::success();
    }
}
