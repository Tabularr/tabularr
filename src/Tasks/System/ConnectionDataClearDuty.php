<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Launches Clear Connection Data for a clear no run holds, because its run was stopped or failed,
 * or was never launched.
 */
final class ConnectionDataClearDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 60;

    /** How long after a run ended the next one waits. */
    private const int REST_SECONDS = 600;

    private ?float $lastTick = null;

    public function __construct(
        private readonly ConnectionDataClearLauncher $launcher,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'connection-data-clears';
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
        $launched = $this->launcher->launchIfOwed('auto', self::REST_SECONDS)->log($this->handler, __METHOD__);

        return $launched->isFailure() || !$launched->getValue() ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
