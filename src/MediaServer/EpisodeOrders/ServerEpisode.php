<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Core\Utils\EpisodeCode;
use App\Core\Utils\PathNormalizer;
use App\Library\EpisodeGuard\HeldEpisode;
use App\Library\EpisodeGuard\ShownEpisode;
use App\Library\Scanner\AirDateName;
use App\MetadataProvider\EpisodeMap\EpisodeName;

/** One episode as a media server shows it, or as its metadata service lists it in an order. */
final readonly class ServerEpisode
{
    /** Days a server's date may lie from the date the order lists, as the wrong episode guard allows. */
    private const int NEAR_DAYS = 2;

    /**
     * @param string $remoteId The server's id of the item, '' for one the metadata service lists.
     * @param string|null $date When it first aired, as YYYY-MM-DD.
     * @param array<string, list<string>> $ids Its provider ids by scheme, such as `tvdb`.
     * @param list<string> $paths The item's files as the server spells them.
     * @param bool $byFile Whether the server numbers it by its file, as Jellyfin and Emby do, so an
     *                     ID such as IMDb's, or its title at its number, tells which episode it shows
     *                     where it holds no GUID of a provider.
     * @param bool $seriesHasNoIds Whether the server gives no episode of the series in its library an ID
     *                     of a provider, so that this one has none says nothing of it, {@see tellsNothing()}.
     */
    public function __construct(
        public string $remoteId,
        public int $season,
        public int $number,
        public string $guid,
        public string $title,
        public ?string $date = null,
        public array $ids = [],
        public array $paths = [],
        public bool $byFile = false,
        public bool $seriesHasNoIds = false,
    ) {}

    /**
     * The episodes of one library of a server, each knowing whether the server gives any of them an ID.
     *
     * @param list<self> $episodes
     * @return list<self>
     */
    public static function ofOneLibrary(array $episodes): array
    {
        $noIds = !array_any($episodes, static fn(self $episode): bool => array_any($episode->ids, static fn(array $ids): bool => $ids !== []));

        return $noIds ? array_map(static fn(self $episode): self => $episode->ofASeriesWithoutIds(), $episodes) : $episodes;
    }

    /** The same episode of a series the server gives no episode of an ID, {@see $seriesHasNoIds}. */
    public function ofASeriesWithoutIds(): self
    {
        return clone($this, ['seriesHasNoIds' => true]);
    }

    /** The episode as the item of this one of its files. */
    public function ofFile(string $path): self
    {
        return clone($this, ['paths' => [$path]]);
    }

    /**
     * Whether the server knows which episode it is: Plex by a GUID of its own, and Jellyfin and Emby
     * by a provider's ID, which their GUID here names as `tmdb://` or `tvdb://` followed by the ID.
     */
    public function matched(): bool
    {
        return str_starts_with($this->guid, 'plex://') || str_starts_with($this->guid, 'tmdb://') || str_starts_with($this->guid, 'tvdb://');
    }

    /**
     * Whether the server tells which episode it shows: by a GUID of its own or of a provider, or, on
     * a server that numbers each episode by its file ({@see $byFile}), by a provider's ID such as
     * IMDb's, which Jellyfin may hold alone, by an air date, which the server has only from the
     * provider it matched the episode at, as of an episode titled "Episode 1" there, or by a title that
     * says something at a number, such as the file name Emby shows for a series it matched to nothing.
     * The wrong episode guard calls no episode with a date unmatched either. Plex shows an episode it matched
     * to nothing as no episode, whatever its title, and a server's "Episode 4" tells nothing.
     */
    public function identified(): bool
    {
        return $this->matched()
            || ($this->byFile && (
                array_any($this->ids, static fn(array $ids): bool => $ids !== [])
                || ($this->date ?? '') !== ''
                || (($this->season !== 0 || $this->number !== 0) && !EpisodeName::read($this->title)->generic)
            ));
    }

    /**
     * Whether the server neither tells which episode it shows nor says that it shows none, so nobody
     * can tell, as of an episode Jellyfin shows as "Episode 4" with no ID and no air date where it gives no
     * episode of the series an ID. Plex says itself that it matched an episode to nothing, by a GUID
     * of its own for one, and a server that gives the other episodes of the series their IDs says so
     * by giving this one none. A server's cell and the dialog it opens both go by this.
     */
    public function tellsNothing(): bool
    {
        return !$this->identified() && $this->seriesHasNoIds && ($this->byFile || !str_starts_with($this->guid, 'local://'));
    }

    /**
     * Whether two name one episode. The server may hold it under an older GUID than its metadata
     * service lists, and the provider ids are the same then. Jellyfin and Emby hold an episode whose
     * metadata came with no ID of TMDB or TheTVDB under no GUID of a provider, and such an episode is
     * the one the other names where {@see standsFor()} says so. So are two whose GUIDs name different providers, as Jellyfin shows an episode it reads from TMDB
     * under its TVDB ID, which TMDB's list of the order does not name.
     */
    public function isSameAs(?self $other): bool
    {
        if ($other !== null && $this->matched() !== $other->matched()) {
            return $this->matched() ? $other->standsFor($this) : $this->standsFor($other);
        }
        if ($other === null || !$this->matched() || !$other->matched()) {
            return !$this->matched() && ($other === null || !$other->matched());
        }

        return $this->guid === $other->guid
            || array_any($this->ids, static fn(array $ids, string $scheme): bool => array_intersect($ids, $other->ids[$scheme] ?? []) !== [])
            || (strstr($this->guid, '://', true) !== strstr($other->guid, '://', true) && $this->standsFor($other));
    }

    /**
     * The same episode with the IDs of other providers that the episode a file holds has, where an ID
     * says that the two are one episode, so it is compared with what a server shows under any of them.
     */
    public function withIdsOf(?HeldEpisode $held): self
    {
        $isHeld = array_any($held->ids ?? [], fn(array $ids, string $scheme): bool => array_intersect($ids, $this->ids[$scheme] ?? []) !== []);

        return $isHeld && $held !== null ? clone($this, ['ids' => $this->ids + $held->ids]) : $this;
    }

    /**
     * Whether its title names one of the names given: says the same name, as the wrong episode
     * guard compares names, or holds its words in a row, as a file name such as "Berlin - S01E09 -
     * An Endangered Elephant" holds "An Endangered Elephant". A name that says nothing, or is
     * shorter than four letters and digits, is never found inside another.
     *
     * @param list<string> $names
     */
    public function holdsName(array $names): bool
    {
        if (trim($this->title) === '') {
            return false;
        }
        if (new ShownEpisode(0, false, false, $this->title, null, $names, [], null)->nameAgrees()) {
            return true;
        }
        $words = EpisodeName::words($this->title);
        foreach ($names as $name) {
            $known = EpisodeName::read($name);
            $run = EpisodeName::words($name);
            if (!$known->generic && strlen($known->baseKey) >= 4 && $run !== [] && self::holdsRun($words, $run)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this episode, which the server holds under no GUID of a provider, is the matched one
     * given: where an ID of a scheme both hold agrees, or else at the same number where its title
     * names that episode, or where a date within two days agrees and no ID or title names another.
     */
    private function standsFor(self $listed): bool
    {
        if (!$this->identified()) {
            return false;
        }
        $contradicts = false;
        foreach ($this->ids as $scheme => $ids) {
            $theirs = $listed->ids[$scheme] ?? [];
            if ($ids === [] || $theirs === []) {
                continue;
            }
            if (array_intersect($ids, $theirs) !== []) {
                return true;
            }
            $contradicts = true;
        }
        if ($this->code() !== $listed->code() || ($this->season === 0 && $this->number === 0)) {
            return false;
        }
        if ($this->holdsName([$listed->title])) {
            return true;
        }
        $namesAnother = !EpisodeName::read($this->title)->generic && !EpisodeName::read($listed->title)->generic;

        return !$contradicts && !$namesAnother && self::near($this->date, $listed->date);
    }

    /**
     * Whether a list of words holds another as a run of words in a row.
     *
     * @param list<string> $words
     * @param non-empty-list<string> $run
     */
    private static function holdsRun(array $words, array $run): bool
    {
        $length = count($run);
        for ($start = 0, $last = count($words) - $length; $start <= $last; $start++) {
            if (array_slice($words, $start, $length) === $run) {
                return true;
            }
        }

        return false;
    }

    /** Whether two dates, as YYYY-MM-DD, lie within {@see NEAR_DAYS} of each other. */
    private static function near(?string $date, ?string $other): bool
    {
        $day = static function (?string $value): ?int {
            if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $found) !== 1) {
                return null;
            }

            return intdiv((int) gmmktime(0, 0, 0, (int) $found[2], (int) $found[3], (int) $found[1]), 86400);
        };
        $a = $day($date);
        $b = $day($other);

        return $a !== null && $b !== null && abs($a - $b) <= self::NEAR_DAYS;
    }

    /**
     * What a person reads for it: its name, its number where the server or the stored order gives it
     * no name, and "Not matched" where the server does not tell which episode it is, see
     * {@see identified()}. Where the server says nothing at all of its episodes, {@see tellsNothing()}, it
     * is the title the server shows, because "Not matched" would say more than the server does.
     */
    public function shownName(): string
    {
        if (!$this->identified() && ($this->title === '' || !$this->tellsNothing())) {
            return 'Not matched';
        }

        return $this->title !== '' ? $this->title : $this->code();
    }

    /** Its number, such as "S02E01". */
    public function code(): string
    {
        return EpisodeCode::episode($this->season, $this->number);
    }

    /**
     * The number of the file a person reads beside it: the server's, or, where the server gives the
     * file no episode number, as every server does for a daily series' file, the one in its file name,
     * {@see codeInFileName()}. '' where neither has one, because no file is S01E00 for want of a number.
     */
    public function fileCode(): string
    {
        if ($this->number !== 0) {
            return $this->code();
        }
        foreach ($this->paths as $path) {
            $code = self::codeInFileName($path);
            if ($code !== '') {
                return $code;
            }
        }

        return '';
    }

    /**
     * The season and episode a file name gives, such as "S01E09", or the air date a daily series' file is
     * named by, such as "2020-08-21", or '' where it gives neither.
     */
    public static function codeInFileName(string $path): string
    {
        $name = PathNormalizer::serviceBaseName($path);
        if (preg_match('/(?<![a-z\d])s(\d{1,4})e(\d{1,4})(?!\d)/i', $name, $match) === 1) {
            return EpisodeCode::episode((int) $match[1], (int) $match[2]);
        }

        return AirDateName::of($name);
    }

    /** Whether a file name holds an air date and no season and episode number, so a server finds its episode by the date. */
    public static function isNamedByAirDate(string $path): bool
    {
        $code = self::codeInFileName($path);

        return $code !== '' && $code === AirDateName::of(PathNormalizer::serviceBaseName($path));
    }
}
