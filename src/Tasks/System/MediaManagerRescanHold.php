<?php

declare(strict_types=1);

namespace App\Tasks\System;

/** One run's hold of a title. */
final readonly class MediaManagerRescanHold
{
    /**
     * @param bool $answered  Whether the title's rescan was sent at its limit after the run was queued.
     * @param ?int $pastLimit Seconds since the title was first held once they reach the limit, or null within it.
     */
    public function __construct(
        public bool $answered = false,
        public ?int $pastLimit = null,
    ) {}
}
