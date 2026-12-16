<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\MetadataProvider\EpisodeMap\EpisodeName;
use App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement;

/** One episode a file holds, as the sources beside the media servers know it. */
final readonly class HeldEpisode
{
    /** No match of the file is sure or a person's answer, so it waits for a person or has none. */
    public const string TO_CHECK = 'check';

    /** The file's sure match rests on its own episode number alone, or on that and a server's ID. */
    public const string BY_NUMBER = 'number';

    /**
     * A match proves the file's episode, but the server shows it under an ID no proving match names,
     * another episode of that provider or only a provider Tabularr holds no match of, so nothing
     * compares what the server shows with what Tabularr knows.
     */
    public const string UNCOMPARED = 'uncompared';

    /**
     * The file holds several episodes and the server shows it as fewer, as Jellyfin and Emby show a file
     * of two episodes as one item, so nothing says whether it shows each of them right.
     */
    public const string SEVERAL = 'several';

    /**
     * @param string $name The episode title a person knows it by: for a file Sonarr manages, the one
     *                     Sonarr gives the episode it has the file on, and for any other file the
     *                     episode its own file name gives, '' when nothing names it.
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
     * @param array<string, string> $whyNot Why the match of each scheme that proves nothing does not,
     *                                      {@see TO_CHECK} or {@see BY_NUMBER}, by scheme, a scheme the
     *                                      file has no match of left out.
     * @param string|null $sonarrName The episode title of the episode Sonarr has the file under, kept even
     *                                where it names another episode than the file's own name, which the
     *                                dialog of the files a media server shows wrong shows beside the file
     *                                name's title, '' where Sonarr gives the episode no title, and null
     *                                where Sonarr does not manage the file.
     * @param int $entryId The media entry of the episode, which Choose Episodes opens on.
     * @param bool $managed Whether Sonarr manages the file, so it is on the episode Sonarr has it on.
     * @param bool $numberedOther Whether the file's name numbers another episode than the one Sonarr has it on,
     *                            so Rename in Sonarr gives it the right number.
     * @param array<string, array{entry: int, ids: array<string, list<string>>}> $provedAt The provider ids of the
     *                            proving matches of every episode of the series, by its place, such as `1:2`,
     *                            which {@see isShownAsNumbered()} compares.
     * @param int $matchesOf The media entry whose matches are the file's.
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
        public ?string $sonarrName = null,
        public int $entryId = 0,
        public bool $managed = false,
        public bool $numberedOther = false,
        private array $provedAt = [],
        private int $matchesOf = 0,
    ) {}

    /**
     * Why Tabularr cannot tell whether a media server that shows these provider ids for the file
     * shows it as the right episode, or null where it can, by the rule of a server's cell,
     * {@see ShownEpisodeRepository::shownKnown()}: the server shows the id a proved match of that
     * provider names. Each provider the server shows an id of gives a reason: {@see UNCOMPARED} where
     * a match of it proves another episode, its own match's reason where that match proves nothing,
     * and where the file has no match of it, {@see UNCOMPARED} for a file a match proves and the
     * file's own reason otherwise. {@see TO_CHECK} comes first, then {@see BY_NUMBER}, then
     * {@see UNCOMPARED}. Where the server shows no provider's id, the reason is the file's own, which
     * is '' where a match proves the episode, so the server tells too little.
     *
     * A file Sonarr manages is on the episode Sonarr has it on, so Tabularr knows its episode and a
     * server that shows it under no ID a proved match names shows it under IDs Tabularr cannot link,
     * {@see UNCOMPARED}, whatever its matches rest on, or under no ID at all, '', which tells too little.
     * The server shows it right where its episode
     * title agrees with Sonarr's, {@see sonarrTitleAgrees()}, and a server's cell counts it so too.
     *
     * @param array<string, list<string>> $shownIds The ids the server shows, by scheme.
     * @param string $shownTitle The episode title the server shows, '' where it shows none.
     */
    public function whyNotKnown(array $shownIds, string $shownTitle = ''): ?string
    {
        $why = $this->idsNotKnown($shownIds);
        if ($why === null || !$this->managed) {
            return $why;
        }

        return match (true) {
            $this->sonarrTitleAgrees($shownTitle)                              => null,
            array_any($shownIds, static fn(array $ids): bool => $ids !== []) => self::UNCOMPARED,
            default                                                            => '',
        };
    }

    /**
     * Whether the episode title a server shows for the file agrees with the one Sonarr gives the
     * episode it has the file on, by {@see EpisodeTitleAgreement::shownAgrees()}, for a file Sonarr manages.
     */
    public function sonarrTitleAgrees(string $shownTitle): bool
    {
        return $this->managed && $this->sonarrName !== null && EpisodeTitleAgreement::shownAgrees($shownTitle, [$this->sonarrName]);
    }

    /**
     * {@see whyNotKnown()} by the IDs alone.
     *
     * @param array<string, list<string>> $shownIds
     */
    private function idsNotKnown(array $shownIds): ?string
    {
        foreach ($this->provedIds as $scheme => $ids) {
            if (array_intersect($shownIds[$scheme] ?? [], $ids) !== []) {
                return null;
            }
        }
        $whys = [];
        foreach ($shownIds as $scheme => $ids) {
            if ($ids === []) {
                continue;
            }
            $whys[] = isset($this->provedIds[$scheme])
                ? self::UNCOMPARED
                : ($this->whyNot[$scheme] ?? ($this->provedIds === [] ? $this->unproved : self::UNCOMPARED));
        }

        return match (true) {
            in_array(self::TO_CHECK, $whys, true)   => self::TO_CHECK,
            in_array(self::BY_NUMBER, $whys, true)  => self::BY_NUMBER,
            in_array(self::UNCOMPARED, $whys, true) => self::UNCOMPARED,
            default                                 => $this->unproved,
        };
    }

    /**
     * Whether a server shows the file as the episode the server numbers it as, where Tabularr has it on
     * another one, as a file whose name numbers another episode than the one Sonarr has it on: the server
     * shows an ID that a proving match gives the episode at that number, and none a match of the file names.
     * Then it shows another episode, also where the two came out on one day. The cell judges it by the
     * same rule, see `ShownEpisodeRepository::shownRows()`.
     *
     * @param array<string, list<string>> $shownIds The ids the server shows, by scheme.
     */
    public function isShownAsNumbered(int $season, int $number, array $shownIds): bool
    {
        $there = $this->provedAt[$season . ':' . $number] ?? null;
        if ($there === null || $there['entry'] === $this->matchesOf) {
            return false;
        }

        return self::shareAnId($shownIds, $there['ids']) && !self::shareAnId($shownIds, $this->provedIds);
    }

    /**
     * @param array<string, list<string>> $some
     * @param array<string, list<string>> $others
     */
    private static function shareAnId(array $some, array $others): bool
    {
        return array_any($some, static fn(array $ids, string $scheme): bool => array_intersect($ids, $others[$scheme] ?? []) !== []);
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
