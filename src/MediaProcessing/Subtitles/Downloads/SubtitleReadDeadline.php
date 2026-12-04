<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Core\Utils\MonotonicClock;
use Closure;

/**
 * The time after which a pass that reads a subtitle manager's history asks it about no further
 * subtitle, so a subtitle manager that answers each request slowly, but within its time limit,
 * cannot hold the background runner for long. The subtitles the pass did not reach are asked
 * about in the next pass, as when the subtitle manager stops answering partway.
 */
final readonly class SubtitleReadDeadline
{
    /** @param Closure(): float $now */
    private function __construct(
        private Closure $now,
        private float $until,
    ) {}

    /** The time `$seconds` seconds from now on this clock. */
    public static function after(MonotonicClock $clock, int $seconds): self
    {
        return new self($clock->now(...), $clock->now() + $seconds);
    }

    /** Whether the time is up, so a pass starts no further request. */
    public function passed(): bool
    {
        return ($this->now)() >= $this->until;
    }
}
