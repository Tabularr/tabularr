<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use Closure;
use Override;
use Throwable;

/**
 * One duty of the background runner, made at its first tick rather than with the runner, so a duty
 * that cannot be made fails alone.
 *
 * A failure to make the duty, or a service it deferred, see {@see DeferredService}, is a failed
 * tick, which the runner logs, and the duty is made anew after {@see SettingsRegistry::BACKGROUND_DUTY_RETRY_SECONDS}, so a duty
 * that looks only once after the start looks again. A failure that repeats is logged once. In
 * every other respect the duty runs as it does without this class: it is asked at every pass and
 * names its own next tick.
 */
final class DeferredDuty implements BackgroundDuty, DutyWithBacklog, DutyThatRecyclesTheRunner
{
    private const string NOT_MADE = 'The background duty "%s" could not start, so Tabularr tries it again every minute while its other background work goes on: %s';

    private ?BackgroundDuty $duty = null;

    /** When a duty that could not be made is made again, by the monotonic clock. */
    private ?float $retryAt = null;

    /** The reason of the last failure to make the duty, which is not logged a second time. */
    private ?string $reported = null;

    /**
     * @param string $name The duty's own name, for the log lines before it is made.
     * @param Closure(): BackgroundDuty $make Makes a new duty each time it is called.
     */
    public function __construct(
        private readonly string $name,
        private readonly Closure $make,
        private readonly MonotonicClock $clock,
    ) {}

    /** The duty itself, or null until its first tick has made it. */
    public function made(): ?BackgroundDuty
    {
        return $this->duty;
    }

    #[Override]
    public function name(): string
    {
        return $this->name;
    }

    #[Override]
    public function tick(): Result
    {
        if ($this->retryAt !== null && $this->clock->now() < $this->retryAt) {
            return Result::noOp();
        }
        try {
            $this->duty ??= ($this->make)();
        } catch (Throwable $cause) {
            return $this->notMade(Result::runtimeFailure(sprintf(self::NOT_MADE, LogText::name($this->name), $cause->getMessage())));
        }
        try {
            $result = $this->duty->tick();
        } catch (DutyServiceNotMade $cause) {
            return $this->notMade(Result::runtimeFailure(sprintf(self::NOT_MADE, LogText::name($this->name), $cause->getMessage())));
        }
        $this->retryAt = null;
        $this->reported = null;

        return $result;
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        if ($this->retryAt !== null) {
            return max(0, (int) ceil($this->retryAt - $this->clock->now()));
        }

        return $this->duty?->secondsUntilNextTick() ?? 0;
    }

    #[Override]
    public function hasBacklog(): bool
    {
        return $this->duty instanceof DutyWithBacklog && $this->duty->hasBacklog();
    }

    #[Override]
    public function recycleReason(): ?string
    {
        return $this->duty instanceof DutyThatRecyclesTheRunner ? $this->duty->recycleReason() : null;
    }

    #[Override]
    public function shutdown(): void
    {
        $this->duty?->shutdown();
    }

    /**
     * Lets go of a duty that could not be made whole, with whatever it holds, names the next try, and
     * answers `$failure` unless it says what the last one did.
     *
     * @param Result<null> $failure
     * @return Result<null>
     */
    private function notMade(Result $failure): Result
    {
        $duty = $this->duty;
        $this->duty = null;
        $this->retryAt = $this->clock->now() + SettingsRegistry::BACKGROUND_DUTY_RETRY_SECONDS;
        $duty?->shutdown();
        if ($this->reported === $failure->getMessage()) {
            return Result::noOp();
        }
        $this->reported = $failure->getMessage();

        return $failure;
    }
}
