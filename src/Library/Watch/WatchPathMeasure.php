<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Core\Utils\CountFormatter;

/** One library path's row in {@see WatchScopeRecord}: its state, its folder count and the limit it was filled against. */
final readonly class WatchPathMeasure
{
    /**
     * @param int $directories The folders counted, its linked folders included, and a lower bound when `$complete` is false.
     * @param int $limit The kernel's `fs.inotify.max_user_watches` when the path was counted.
     * @param string $measuredAt When the path was counted, as {@see \App\Core\Utils\DbClock::now()} writes it.
     */
    public function __construct(
        public string $path,
        public WatchPathState $state,
        public int $directories,
        public bool $complete,
        public int $limit,
        public string $measuredAt,
    ) {}

    /** The count as a sentence shows it, such as `12,345` or `at least 8,193`. */
    public function directoriesLabel(): string
    {
        return ($this->complete ? '' : 'at least ') . CountFormatter::format($this->directories);
    }
}
