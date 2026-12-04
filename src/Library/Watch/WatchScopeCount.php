<?php

declare(strict_types=1);

namespace App\Library\Watch;

/** How many directories a watch scope holds, and whether the count reached its end. */
final readonly class WatchScopeCount
{
    /**
     * @param int $directories The directories counted, a lower bound when `$complete` is false.
     * @param bool $complete False when the count stopped at its cap, its budget or a silence.
     */
    public function __construct(
        public int $directories,
        public bool $complete,
    ) {}

    /** The count as the scope line shows it, `~N` or `≥N`. */
    public function label(): string
    {
        return ($this->complete ? '~' : '≥') . $this->directories;
    }
}
