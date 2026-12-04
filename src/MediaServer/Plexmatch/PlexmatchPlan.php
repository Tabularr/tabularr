<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** The lines of one series, and why its other files get none. */
final readonly class PlexmatchPlan
{
    /**
     * @param list<PlexmatchLine> $lines By path.
     * @param list<string> $files The path of every video of the series.
     * @param int $right Files whose name has the episode's number in the order already.
     * @param int $doubles Files that hold several episodes, which a line cannot say.
     * @param int $unsure Files no match is sure of, or whose episode is not in the order.
     * @param int $taken Files whose number another file keeps.
     * @param array<string, string> $ownPlaces The number each file has without a line, by path, where its name states one.
     */
    public function __construct(
        public array $lines,
        public array $files,
        public int $right,
        public int $doubles,
        public int $unsure,
        public int $taken,
        public array $ownPlaces = [],
    ) {}
}
