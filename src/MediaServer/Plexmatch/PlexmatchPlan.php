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
     * @param bool $shownWrong Whether it plans only the files Plex shows wrong, see {@see PlexmatchPlanner::shownWrong()}.
     * @param int $notListed Files Plex shows wrong whose episode its own list of the order has at no number or at several.
     */
    public function __construct(
        public array $lines,
        public array $files,
        public int $right,
        public int $doubles,
        public int $unsure,
        public int $taken,
        public array $ownPlaces = [],
        public bool $shownWrong = false,
        public int $notListed = 0,
    ) {}

    /**
     * Why no file gets a line, or null when one does. The cause is the one that left the most files
     * without a line, and a number another file keeps comes first among equals, then a match that is
     * not sure, because those are what a person can change.
     */
    public function noLine(): ?PlexmatchNoLine
    {
        if ($this->lines !== []) {
            return null;
        }
        $most = max($this->taken, $this->unsure, $this->doubles);

        return match (true) {
            $most === 0                => $this->shownWrong ? PlexmatchNoLine::NotListed : PlexmatchNoLine::AllRight,
            $this->taken === $most     => $this->shownWrong ? PlexmatchNoLine::TakenShownRight : PlexmatchNoLine::Taken,
            $this->unsure === $most    => PlexmatchNoLine::Unsure,
            default                    => PlexmatchNoLine::Doubles,
        };
    }
}
