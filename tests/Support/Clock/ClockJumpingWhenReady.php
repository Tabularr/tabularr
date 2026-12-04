<?php

declare(strict_types=1);

namespace Tests\Support\Clock;

use App\Core\Utils\MonotonicClock;
use Override;

/**
 * A {@see MonotonicClock} that stands still, and reads `$seconds` later once `$ready` answers true.
 *
 * A deadline or patience read from it passes only when the test says so. A child that is slow
 * to start on a loaded machine is then never ended, or counted as quiet, by accident. With
 * `$runsOn` it keeps real time after the jump, for a grace that must pass as well.
 */
final class ClockJumpingWhenReady implements MonotonicClock
{
    private ?float $heldAt = null;

    private ?float $jumpedAt = null;

    /** @param \Closure(): bool $ready */
    public function __construct(
        private readonly \Closure $ready,
        private readonly float $seconds,
        private readonly bool $runsOn = false,
    ) {}

    #[Override]
    public function now(): float
    {
        $now = hrtime(true) / 1e9;
        $heldAt = $this->heldAt ??= $now;
        if ($this->jumpedAt === null && ($this->ready)()) {
            $this->jumpedAt = $now;
        }
        if ($this->jumpedAt === null) {
            return $heldAt;
        }

        return $heldAt + $this->seconds + ($this->runsOn ? $now - $this->jumpedAt : 0.0);
    }
}
