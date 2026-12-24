<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Core\Background\BackgroundDuty;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Tasks\Triggers\TriggerRepository;
use Override;

/**
 * Writes each trigger's current URL into the app Setup added its webhook to, while that app
 * still calls the URL from before trigger URLs named a uid. It runs when the background runner
 * starts and every half hour after, so an app that was down gets the URL once it answers.
 */
final class SetupTriggerUrlDuty implements BackgroundDuty
{
    private const int TICK_SECONDS = 1800;

    private ?float $lastTick = null;

    public function __construct(
        private readonly TriggerRepository $triggers,
        private readonly SetupTriggers $setupTriggers,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'setup-trigger-urls';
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
        $retired = $this->triggers->hasRetiredConnectionUrl()->log($this->handler, __METHOD__);
        if ($retired->isFailure() || !$retired->getValue()) {
            return Result::noOp();
        }
        $written = $this->setupTriggers->rewriteRetiredUrls()->log($this->handler, __METHOD__);

        return $written->isFailure() || $written->getValue() === [] ? Result::noOp() : Result::success();
    }

    /** Nothing is held between passes. */
    #[Override]
    public function shutdown(): void {}
}
