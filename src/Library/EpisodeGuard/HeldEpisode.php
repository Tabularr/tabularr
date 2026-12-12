<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\MetadataProvider\EpisodeMap\EpisodeName;

/** One episode a file holds, as the sources beside the media servers know it. */
final readonly class HeldEpisode
{
    /**
     * @param string $name The name a person knows it by, '' when nothing names it.
     * @param list<string> $names Its known names, the media manager's first.
     * @param list<string> $dates Its known dates.
     * @param array<string, list<string>> $ids The provider ids the episode map is sure of, by scheme.
     * @param int|null $season The season Tabularr numbers it in, 0 for a special, null where not read.
     * @param bool $titleNamed Whether the file's own name names the episode where Sonarr's names another,
     *                         so Sonarr's name and date are not among its own and its name alone is proof.
     * @param array<string, true> $seriesKeys The keys of the names of every episode of its series,
     *                                        {@see EpisodeName::$key}, which tell a name of another episode
     *                                        from a name of this one in another language.
     * @param list<string> $disputed The episodes the file's own name gives where Sonarr has the file under
     *                               another and no person decided which it holds, so it is not known.
     */
    public function __construct(
        public string $name,
        public array $names,
        public array $dates,
        public array $ids,
        public ?int $season = null,
        public bool $titleNamed = false,
        public array $seriesKeys = [],
        public array $disputed = [],
    ) {}

    /**
     * Whether a name a server shows is the name of an episode of the series. A name that does not
     * agree with this episode's own and is that of an episode of the series names another episode.
     */
    public function isSeriesName(string $title): bool
    {
        $name = EpisodeName::read($title);

        return !$name->generic && $name->key !== '' && isset($this->seriesKeys[$name->key]);
    }
}
