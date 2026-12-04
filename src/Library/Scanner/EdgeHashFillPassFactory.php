<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Utils\MonotonicClock;

/**
 * Builds the {@see EdgeHashFillPass} of one walk.
 */
class EdgeHashFillPassFactory
{
    public function __construct(
        private readonly EdgeHashFiller $edgeHashFiller,
        private readonly MonotonicClock $clock,
    ) {}

    public function create(): EdgeHashFillPass
    {
        return new EdgeHashFillPass($this->edgeHashFiller, $this->clock);
    }
}
