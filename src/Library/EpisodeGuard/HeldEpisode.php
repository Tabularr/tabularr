<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\MetadataProvider\EpisodeMap\EpisodeName;

/** One episode a file holds, as the sources beside the media servers know it. */
final readonly class HeldEpisode
{
    /** No match of the file is sure or a person's answer, so it waits for a person or has none. */
    public const string TO_CHECK = 'check';

    /** The file's sure match rests on its own episode number alone, or on that and a server's ID. */
    public const string BY_NUMBER = 'number';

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
     * @param string $unproved Why no match proves the episode for a media server's cell, {@see TO_CHECK}
     *                         or {@see BY_NUMBER}, or '' where a match proves it, by the rule of
     *                         {@see ShownEpisodeRepository::PROVED}. Set Episode Order numbers by
     *                         such a file as it is, and only the cell and its dialog count it as not known.
     * @param array<string, list<string>> $provedIds The provider ids of the matches that prove the
     *                                               episode, by scheme, which {@see whyNotKnown()} compares.
     * @param array<string, string> $whyNot Why the match of each other scheme proves nothing, {@see TO_CHECK}
     *                                      or {@see BY_NUMBER}, by scheme.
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
        public string $unproved = '',
        public array $provedIds = [],
        public array $whyNot = [],
    ) {}

    /**
     * Why Tabularr cannot tell whether a media server that shows these provider ids for the file
     * shows it as the right episode, or null where it can, by the rule of a server's cell,
     * {@see ShownEpisodeRepository::shownKnown()}: the server shows the id a proved match of that
     * provider names. Where it shows only ids of providers whose matches prove nothing, the reason
     * is theirs, {@see TO_CHECK} before {@see BY_NUMBER}. Where it shows another episode of a proved
     * provider, or no provider's id, the reason is the file's own, which is '' where a match proves
     * the episode, so the server tells too little.
     *
     * @param array<string, list<string>> $shownIds The ids the server shows, by scheme.
     */
    public function whyNotKnown(array $shownIds): ?string
    {
        foreach ($this->provedIds as $scheme => $ids) {
            if (array_intersect($shownIds[$scheme] ?? [], $ids) !== []) {
                return null;
            }
        }
        $whys = [];
        foreach ($shownIds as $scheme => $ids) {
            if ($ids !== [] && isset($this->whyNot[$scheme])) {
                $whys[] = $this->whyNot[$scheme];
            }
        }

        return match (true) {
            in_array(self::TO_CHECK, $whys, true)  => self::TO_CHECK,
            in_array(self::BY_NUMBER, $whys, true) => self::BY_NUMBER,
            default                                => $this->unproved,
        };
    }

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
