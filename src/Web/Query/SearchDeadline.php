<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\MonotonicClock;
use Closure;

/** When a search stops reading what it can do without, looked at between its short statements. */
final class SearchDeadline
{
    private bool $cut = false;

    /** @param Closure(): float $now */
    private function __construct(private readonly Closure $now, private readonly float $at) {}

    /** The deadline that passes $seconds from now. */
    public static function in(MonotonicClock $monotonicClock, float $seconds): self
    {
        return new self($monotonicClock->now(...), $monotonicClock->now() + $seconds);
    }

    public function passed(): bool
    {
        return ($this->now)() >= $this->at;
    }

    /** The time now, for how long a read took. */
    public function now(): float
    {
        return ($this->now)();
    }

    /** Notes that something was left unread although time remained, because its reads are slow. */
    public function cut(): void
    {
        $this->cut = true;
    }

    public function wasCut(): bool
    {
        return $this->cut;
    }
}
