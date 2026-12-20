<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\JobHeldFolderRepository;
use Override;

/**
 * Has the folders of a run that is over read by a library scan, where the run could not ask for it
 * itself, as when it was killed with its worker or the computer restarted. Tabularr closes such a run
 * first, and until then its folders stay as they are, so no folder waits for ever.
 */
final class HeldFolderDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 30;

    private ?float $lastTick = null;

    public function __construct(
        private readonly JobHeldFolderRepository $folders,
        private readonly HeldFolderScans $scans,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'held-folders';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();
        $runs = $this->folders->runsToSettle()->log($this->resultHandler, __METHOD__);
        if ($runs->isFailure() || $runs->getValue() === []) {
            return $runs->isFailure() ? Result::databaseFailure($runs->getMessage()) : Result::noOp();
        }
        foreach ($runs->getValue() as $jobId) {
            $this->scans->settle($jobId);
        }

        return Result::success();
    }

    #[Override]
    public function shutdown(): void
    {
        // Nothing is held between passes. The rows stay for the next runner.
    }
}
