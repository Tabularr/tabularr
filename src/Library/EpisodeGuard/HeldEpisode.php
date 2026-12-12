<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

/** One episode a file holds, as the sources beside the media servers know it. */
final readonly class HeldEpisode
{
    /**
     * @param string $name The name a person knows it by, '' when nothing names it.
     * @param list<string> $names Its known names, the media manager's first.
     * @param list<string> $dates Its known dates.
     * @param array<string, list<string>> $ids The provider ids the episode map is sure of, by scheme.
     * @param int|null $season The season Tabularr numbers it in, 0 for a special, null where not read.
     */
    public function __construct(
        public string $name,
        public array $names,
        public array $dates,
        public array $ids,
        public ?int $season = null,
    ) {}
}
