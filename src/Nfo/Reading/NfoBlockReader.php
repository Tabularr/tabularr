<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

use App\Core\Utils\VisibleText;
use App\Library\Scanner\FolderIdParser;

/** Turns the kept tags of one root element into an {@see NfoBlock}. The first tag of a name wins. */
final class NfoBlockReader
{
    /** The top of each kept rating's own scale. A rating with no name is of no known site and is not kept. */
    public const array RATING_SCALES = [
        'imdb' => 10,
        'tmdb' => 10,
        'rt_critic' => 100,
        'rt_audience' => 100,
        'metacritic' => 100,
    ];

    private const array RATING_NAMES = [
        'imdb' => 'imdb',
        'moviedb' => 'tmdb',
        'tmdb' => 'tmdb',
        'tomatometerallcritics' => 'rt_critic',
        'tomatometerallaudience' => 'rt_audience',
        'metacritic' => 'metacritic',
    ];

    /** The tags that hold one value each. */
    private const array SINGLE = [
        'title', 'originaltitle', 'sorttitle', 'localtitle', 'english_title', 'plot', 'outline', 'tagline',
        'premiered', 'aired', 'releasedate', 'year', 'status', 'mpaa', 'certification', 'runtime', 'edition',
        'source', 'languages', 'user_note', 'original_filename', 'displayorder', 'season', 'seasonnumber',
        'episode', 'episodenumberend', 'displayseason', 'displayepisode', 'displayafterseason', 'lockdata',
        'lockedfields', 'tmm_locked',
    ];

    /** The tags that repeat, or that hold tags of their own. */
    private const array OTHER = [
        'studio', 'country', 'genre', 'tag', 'actor', 'director', 'credits', 'writer', 'producer', 'crew',
        'ratings', 'set', 'namedseason', 'seasonplot', 'episode_groups', ...NfoIdCollector::TAGS,
    ];

    /** The tags an album's or an artist's root shares with the other roots, in lower case, and what each is read as. */
    private const array MUSIC = [
        'title' => 'title', 'name' => 'title', 'sorttitle' => 'sorttitle', 'sortname' => 'sorttitle',
        'plot' => 'plot', 'review' => 'plot', 'biography' => 'plot', 'outline' => 'outline',
        'year' => 'year', 'premiered' => 'premiered', 'releasedate' => 'releasedate', 'originalreleasedate' => 'originalreleasedate',
        'genre' => 'genre', 'studio' => 'studio', 'tag' => 'tag', 'user_note' => 'user_note',
        'lockdata' => 'lockdata', 'lockedfields' => 'lockedfields',
    ];

    /** The value tinyMediaManager writes for an edition or a source it does not know. */
    private const array UNKNOWN_VALUES = ['NONE', 'UNKNOWN'];

    /** The date Kodi 20 exports for a title or an episode it knows no date of, and its year. */
    private const string NO_DATE = '1970-01-01';

    private const int NO_DATE_YEAR = 1970;

    private readonly NfoIdCollector $ids;

    private readonly NfoMusicReader $music;

    /** @var array<string, string> tag name => its text */
    private array $values = [];

    /** @var array<string, array<string, string>> tag name => its texts, keyed by their folded form */
    private array $lists = [];

    /** @var array<string, array<string, NfoPerson>> tag name => its people, keyed by their folded form */
    private array $people = [];

    /** @var array<string, float> */
    private array $ratings = [];

    private ?string $setName = null;

    private ?string $activeGroup = null;

    private ?string $activeGroupName = null;

    /** @var array<int, string> */
    private array $seasonNames = [];

    /** @var array<int, string> */
    private array $seasonPlots = [];

    public function __construct(private readonly NfoRoot $root)
    {
        $this->ids = new NfoIdCollector();
        $this->music = new NfoMusicReader();
    }

    /** Whether the app keeps anything of a tag of this name in the root. */
    public static function keeps(string $name, NfoRoot $root): bool
    {
        if ($root->isMusic()) {
            return isset(self::MUSIC[strtolower($name)]) || NfoMusicReader::keeps(strtolower($name));
        }

        return in_array($name, self::SINGLE, true) || in_array($name, self::OTHER, true);
    }

    public function add(NfoElement $element): void
    {
        $name = $element->name;
        if ($this->root->isMusic()) {
            $name = strtolower($name);
            if (NfoMusicReader::keeps($name)) {
                $this->music->add($name, $element);

                return;
            }
            $name = self::MUSIC[$name] ?? $name;
        }
        if ($name === 'originalreleasedate' || in_array($name, self::SINGLE, true)) {
            // An empty tag holds no value, so a later one of the name may.
            if (trim($element->text) !== '') {
                $this->values[$name] ??= $element->text;
            }

            return;
        }
        if (in_array($name, NfoIdCollector::TAGS, true)) {
            $this->ids->addElement($element);

            return;
        }

        match ($name) {
            'studio', 'country', 'genre', 'tag' => $this->addToList($name, $element->text),
            'actor' => $this->addActor($element),
            'director' => $this->addNames('director', $element->text),
            'credits', 'writer' => $this->addNames('writer', $element->text),
            'producer', 'crew' => $this->addWorker($name, $element),
            'ratings' => $this->addRatings($element),
            'set' => $this->setName ??= self::name($element->childText('name')) ?? self::name($element->text),
            'namedseason' => $this->addSeason($element, $this->seasonNames, self::name($element->text)),
            'seasonplot' => $this->addSeason($element, $this->seasonPlots, self::long($element->text)),
            'episode_groups' => $this->addOrder($element),
            default => null,
        };
    }

    public function block(): NfoBlock
    {
        $isEpisode = $this->root === NfoRoot::Episode;
        $episode = $isEpisode ? $this->number('episode') : null;
        $last = $isEpisode ? $this->number('episodenumberend') : null;
        $standsForSeveral = $episode !== null && $last !== null && $last > $episode;
        $releaseDate = $this->releaseDate();

        return new NfoBlock(
            root: $this->root,
            ids: $this->ids->ids(),
            // Jellyfin joins the titles and the plots of a file's episodes into one block.
            title: $standsForSeveral ? null : self::name($this->values['title'] ?? ''),
            originalTitle: $standsForSeveral ? null : self::name($this->values['originaltitle'] ?? ''),
            // Emby gives each episode of a file the sort titles of all of them.
            sortTitle: $isEpisode ? null : self::name($this->values['sorttitle'] ?? ''),
            localTitle: self::name($this->values['localtitle'] ?? ''),
            englishTitle: self::name($this->values['english_title'] ?? ''),
            plot: $standsForSeveral ? null : $this->plot(),
            tagline: $this->text('tagline'),
            releaseDate: $releaseDate,
            year: $this->year($releaseDate),
            status: $this->text('status'),
            studios: $this->listOf('studio'),
            countries: $this->listOf('country'),
            genres: $this->listOf('genre'),
            tags: $this->listOf('tag'),
            languages: self::words($this->text('languages')),
            certifications: NfoCertification::listOf($this->text('mpaa') ?? $this->text('certification') ?? ''),
            runtimeMinutes: $this->runtime(),
            ratings: $this->ratings,
            setName: $this->setName,
            edition: self::known($this->text('edition')),
            source: self::known($this->text('source')),
            userNote: self::long($this->values['user_note'] ?? ''),
            originalFileName: $this->text('original_filename'),
            episodeOrder: $this->root === NfoRoot::Show ? $this->activeGroup ?? self::order($this->text('displayorder')) : null,
            episodeGroup: $this->root === NfoRoot::Show ? $this->activeGroup : null,
            episodeGroupName: $this->root === NfoRoot::Show ? $this->activeGroupName : null,
            seasonNames: $this->seasonNames,
            seasonPlots: $this->seasonPlots,
            seasonNumber: match ($this->root) {
                NfoRoot::Episode => $this->number('season'),
                NfoRoot::Season => $this->number('seasonnumber'),
                default => null,
            },
            episodeNumber: $episode,
            lastEpisodeNumber: $standsForSeveral ? $last : null,
            displaySeason: $isEpisode ? $this->number('displayseason') : null,
            displayEpisode: $isEpisode ? $this->number('displayepisode') : null,
            displayAfterSeason: $isEpisode ? $this->number('displayafterseason') : null,
            actors: $this->peopleOf('actor'),
            directors: $this->peopleOf('director'),
            writers: $this->peopleOf('writer'),
            producers: $this->peopleOf('producer'),
            crew: $this->peopleOf('crew'),
            locked: $this->isTrue('lockdata') || $this->isTrue('tmm_locked') || isset($this->values['lockedfields']),
            music: $this->root->isMusic() ? $this->music->music($this->root) : null,
        );
    }

    private function addToList(string $name, string $text): void
    {
        foreach (explode(' / ', $text, NfoLimits::LIST_ENTRIES + 1) as $part) {
            $value = self::short($part);
            if ($value !== null && count($this->lists[$name] ?? []) < NfoLimits::LIST_ENTRIES) {
                $this->lists[$name][mb_strtolower($value)] ??= $value;
            }
        }
    }

    /**
     * Jellyfin and Emby write every person as an actor with a type, so a producer, a director, and a
     * writer are read as such, and any other kind, as a composer, is crew with the kind as its job.
     */
    private function addActor(NfoElement $element): void
    {
        $type = trim($element->childText('type'));
        $name = $element->childText('name');
        match (strtolower($type)) {
            '', 'actor', 'gueststar' => $this->addPerson('actor', $name, $element->childText('role'), strtolower($type) === 'gueststar'),
            'producer' => $this->addPerson('producer', $name, $element->childText('role')),
            'director' => $this->addPerson('director', $name),
            'writer' => $this->addPerson('writer', $name),
            default => $this->addPerson('crew', $name, $type),
        };
    }

    /** A producer or a crew member, as a name alone or as tags that hold a name and a job. */
    private function addWorker(string $kind, NfoElement $element): void
    {
        $name = $element->childText('name');
        $this->addPerson($kind, $name === '' ? $element->text : $name, $element->childText('role'));
    }

    private function addNames(string $kind, string $text): void
    {
        foreach (explode(' / ', $text, NfoLimits::PEOPLE + 1) as $name) {
            $this->addPerson($kind, $name);
        }
    }

    private function addPerson(string $kind, string $name, string $role = '', bool $guest = false): void
    {
        $name = self::short($name);
        if ($name === null || count($this->people[$kind] ?? []) >= NfoLimits::PEOPLE) {
            return;
        }
        $role = self::short($role);
        $this->people[$kind][mb_strtolower($name . "\n" . $role)] ??= new NfoPerson($name, $role, $guest);
    }

    private function addRatings(NfoElement $element): void
    {
        foreach ($element->children as $rating) {
            $site = preg_replace('/^the/', '', strtolower($rating->attributes['name'] ?? ''));
            $key = self::RATING_NAMES[$site ?? ''] ?? null;
            $value = self::decimal($rating->childText('value'));
            if ($key === null || $value === null || $value <= 0) {
                continue;
            }
            $top = self::decimal($rating->attributes['max'] ?? '') ?? ($value > 10 ? 100.0 : 10.0);
            if ($top > 0 && $value <= $top) {
                $this->ratings[$key] ??= round($value * self::RATING_SCALES[$key] / $top, 3);
            }
        }
    }

    /** @param array<int, string> $seasons */
    private function addSeason(NfoElement $element, array &$seasons, ?string $text): void
    {
        $number = self::wholeNumber($element->attributes['number'] ?? '');
        if ($number !== null && $text !== null && count($seasons) < NfoLimits::LIST_ENTRIES) {
            $seasons[$number] ??= $text;
        }
    }

    private function addOrder(NfoElement $element): void
    {
        foreach ($element->children as $group) {
            $order = ($group->attributes['active'] ?? '') === 'true' ? self::order($group->attributes['id'] ?? null) : null;
            if ($order !== null && $this->activeGroup === null) {
                $this->activeGroup = $order;
                $this->activeGroupName = self::short($group->attributes['name'] ?? '');
            }
        }
    }

    private function text(string $name): ?string
    {
        return self::short($this->values[$name] ?? '');
    }

    private function plot(): ?string
    {
        return self::long($this->values['plot'] ?? '') ?? self::long($this->values['outline'] ?? '');
    }

    private function number(string $name): ?int
    {
        return self::wholeNumber($this->values[$name] ?? '');
    }

    private function isTrue(string $name): bool
    {
        return strtolower(trim($this->values[$name] ?? '')) === 'true';
    }

    private function releaseDate(): ?string
    {
        $names = match ($this->root) {
            NfoRoot::Episode => ['aired', 'premiered', 'releasedate'],
            // An edition's own date comes after the album's.
            NfoRoot::Album => ['originalreleasedate', 'premiered', 'releasedate'],
            default => ['premiered', 'releasedate', 'aired'],
        };
        foreach ($names as $name) {
            $written = preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ].*)?$/sD', trim($this->values[$name] ?? ''), $match) === 1;
            if ($written && !self::isNoDate($this->values[$name] ?? '') && self::isYear((int) $match[1]) && checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
                $date = $this->albumsOwn($match[1] . '-' . $match[2] . '-' . $match[3]);
                if ($date !== null) {
                    return $date;
                }
            }
        }

        return $this->root === NfoRoot::Album ? $this->albumsOwn(self::hostDate($this->values['releasedate'] ?? '')) : null;
    }

    /** The date, or null for one of another year than the album's, which is an edition's. */
    private function albumsOwn(?string $date): ?string
    {
        return $date === null || $this->root !== NfoRoot::Album || (int) substr($date, 0, 4) === $this->albumYear() ? $date : null;
    }

    /**
     * A date Lidarr writes as its host does, such as `10/25/1967` or `25.10.1967`, or null where the day
     * and the month may be either.
     */
    private static function hostDate(string $text): ?string
    {
        if (preg_match('~^(\d{4})([./])(\d{1,2})\2(\d{1,2})$~D', trim($text), $match) === 1) {
            [$year, $month, $day] = [(int) $match[1], (int) $match[3], (int) $match[4]];
        } elseif (preg_match('~^(\d{1,2})([./-])(\d{1,2})\2(\d{4})$~D', trim($text), $match) === 1) {
            [$first, $second, $year] = [(int) $match[1], (int) $match[3], (int) $match[4]];
            if ($first <= 12 && $second <= 12 && $first !== $second) {
                return null;
            }
            [$month, $day] = $first > 12 ? [$second, $first] : [$first, $second];
        } else {
            return null;
        }

        return self::isYear($year) && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    private function year(?string $releaseDate): ?int
    {
        if ($this->root === NfoRoot::Album) {
            return $this->albumYear();
        }
        $year = $this->number('year');
        if ($year !== null && self::isYear($year) && !($year === self::NO_DATE_YEAR && $this->saysNoDate())) {
            return $year;
        }

        return $releaseDate === null ? null : (int) substr($releaseDate, 0, 4);
    }

    /** The year of the album before an edition's. A tool may know a date by its year alone. */
    private function albumYear(): ?int
    {
        foreach (['originalreleasedate', 'premiered', 'year', 'releasedate'] as $name) {
            $written = preg_match('~^(?:\d{1,2}([./-])\d{1,2}\1)?(\d{4})(?:$|[-T ./])~D', trim($this->values[$name] ?? ''), $match) === 1;
            if ($written && self::isYear((int) $match[2]) && !self::isNoDate($this->values[$name] ?? '') && !($name === 'year' && (int) $match[2] === self::NO_DATE_YEAR && $this->saysNoDate())) {
                return (int) $match[2];
            }
        }

        return null;
    }

    /** Whether a date is the one Kodi writes where it knows none. */
    private static function isNoDate(string $text): bool
    {
        return str_starts_with(trim($text), self::NO_DATE);
    }

    /** Whether a date tag of the block is Kodi's for none, which makes a year of 1970 none too. */
    private function saysNoDate(): bool
    {
        return array_any(['premiered', 'aired', 'releasedate', 'originalreleasedate'], fn(string $name): bool => self::isNoDate($this->values[$name] ?? ''));
    }

    /** Whether a year may be one of a release. A tool writes 9999 for a date it does not know. */
    private static function isYear(int $year): bool
    {
        return $year >= 1800 && $year <= 2200;
    }

    private function runtime(): ?int
    {
        $written = preg_match('/^(\d{1,4})(?:\s*min\w*\.?)?$/iD', trim($this->values['runtime'] ?? ''), $match) === 1;

        return $written && (int) $match[1] > 0 ? (int) $match[1] : null;
    }

    /** @return list<string> */
    private function listOf(string $name): array
    {
        return array_values($this->lists[$name] ?? []);
    }

    /** @return list<NfoPerson> */
    private function peopleOf(string $kind): array
    {
        return array_values($this->people[$kind] ?? []);
    }

    /** @return list<string> */
    private static function words(?string $text): array
    {
        $words = [];
        foreach (explode(',', $text ?? '') as $part) {
            $word = self::short($part);
            if ($word !== null) {
                $words[$word] = $word;
            }
        }

        return array_slice(array_values($words), 0, NfoLimits::LIST_ENTRIES);
    }

    private static function known(?string $value): ?string
    {
        return $value === null || in_array(strtoupper($value), self::UNKNOWN_VALUES, true) ? null : $value;
    }

    private static function order(?string $name): ?string
    {
        $name = strtolower(trim($name ?? ''));

        return preg_match('/^[a-z][a-z_]{0,31}$/D', $name) === 1 ? $name : null;
    }

    private static function wholeNumber(string $text): ?int
    {
        return preg_match('/^\d{1,5}$/D', trim($text)) === 1 ? (int) trim($text) : null;
    }

    private static function decimal(string $text): ?float
    {
        return preg_match('/^\d{1,6}(?:\.\d{1,20})?$/D', trim($text)) === 1 ? (float) trim($text) : null;
    }

    /**
     * The text without what is not seen: the control characters XML allows, and those that turn
     * the direction of the text around them. The bytes are UTF-8, so a pattern of bytes finds them.
     */
    private static function visible(string $text): string
    {
        return preg_replace('/\x7F|\xC2[\x80-\x9F]|\xE2\x80[\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/', '', $text) ?? '';
    }

    /** The text on one line, or null when nothing is left of it or it is too long. */
    public static function short(string $text): ?string
    {
        $text = mb_trim(preg_replace('/(?:\s|\xE2\x80[\xA8\xA9])++/', ' ', self::visible($text)) ?? '');
        if (mb_strlen($text) > NfoLimits::SHORT_TEXT) {
            return null;
        }
        // Only text past ASCII holds a character that draws nothing.
        $text = preg_match('/[\x80-\xFF]/', $text) === 1 ? VisibleText::clean($text) : $text;

        return $text === '' ? null : $text;
    }

    /**
     * A name without the id tokens a title folder carries, or null when nothing else is left of it. A
     * rename writes a name into a path, where a token would say which work the file is.
     */
    public static function name(string $text): ?string
    {
        $name = self::short($text);

        return $name === null || preg_match('/[{[]/', $name) !== 1 ? $name : self::short(FolderIdParser::stripTokens($name));
    }

    /** The text with its lines kept, or null when nothing is left of it or it is too long. */
    private static function long(string $text): ?string
    {
        $text = mb_trim(preg_replace('/\r\n?|\xE2\x80[\xA8\xA9]/', "\n", self::visible($text)) ?? '');

        return $text === '' || mb_strlen($text) > NfoLimits::LONG_TEXT ? null : $text;
    }
}
