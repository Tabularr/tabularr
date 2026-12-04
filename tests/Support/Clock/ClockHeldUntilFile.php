<?php

declare(strict_types=1);

namespace Tests\Support\Clock;

use App\Core\Utils\MonotonicClock;
use Override;

/**
 * A {@see MonotonicClock} that stands still until a file exists, then runs in real time.
 *
 * A deadline read from it counts from the moment a child process says it is ready, so a
 * child that is slow to start under load cannot be killed before it does what the test
 * needs it to have done.
 */
final class ClockHeldUntilFile implements MonotonicClock
{
    private ?float $heldAt = null;

    private ?float $releasedAt = null;

    public function __construct(private readonly string $path) {}

    #[Override]
    public function now(): float
    {
        $now = hrtime(true) / 1e9;
        $this->heldAt ??= $now;
        if ($this->releasedAt === null) {
            if (!is_file($this->path)) {
                return $this->heldAt;
            }
            $this->releasedAt = $now;
        }

        return $this->heldAt + ($now - $this->releasedAt);
    }
}
