<?php

declare(strict_types=1);

namespace Tests\Support\Clock;

/** Supplies independent wall time for elapsed-time regression tests. */
final class WallClockSteps
{
    public static ?float $seconds = null;
}
