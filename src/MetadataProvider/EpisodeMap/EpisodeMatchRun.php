<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Library\Scanner\AirDateName;
use App\Library\Scanner\MediaPartParser;
use App\MetadataProvider\Models\MetadataProviderEpisode;

/**
 * One matching of a series' media entries with one provider's episodes. See
 * docs/METADATA_PROVIDERS.md "The episode map".
 *
 * Each pass offers a candidate for entries that hold none, strongest evidence first, and never
 * gives one provider episode to two entries unless the provider joins them. The proofs of each
 * candidate are read afterwards, so a candidate one pass found keeps what every other says of it.
 */
final class EpisodeMatchRun
{
    /** The least similarity of two names that share their words, and its lead over the next. */
    private const float SIMILAR_LEAST = 0.6;
    private const float SIMILAR_LEAD = 0.15;

    /** The least similarity of two joined names, which may share one part of several. */
    private const float SIMILAR_JOINED = 0.8;

    /** Days two dates of one similarly named episode may lie apart. */
    private const int SIMILAR_DAYS = 45;

    /** Days two dates lie apart before names that differ too make another episode of it. */
    private const int CONFLICT_DAYS = 2;

    /** Days within which the episode of the file's own number is too near to pass by on a date alone. */
    private const int SHIFT_DAYS = 14;

    /** Days that two dates of one episode never lie apart without a name to say so. */
    private const int FAR_DAYS = 140;

    /** The least letters of a name looked for in a file name. */
    private const int PHRASE_LEAST = 4;

    /** The proofs a match keeps when its date is doubted. */
    private const int STRONG = EpisodeProof::ConvertedId->value | EpisodeProof::Name->value | EpisodeProof::Similar->value;

    /** The largest share of a provider's episodes a runtime may fit and still tell one from another. */
    private const float RUNTIME_SHARE = 0.2;

    /** Names this much alike are the same words, and names less alike than the second are not. */
    private const float ALIKE = 0.6;
    private const float UNLIKE = 0.34;

    /** The least written words of a name that is sure on its own. */
    private const int TELLING_WORDS = 3;

    /**
     * The least similarity of a file's own title to an episode's name for the title to name that
     * episode where the words are not the same, as two spellings of one name are. A title that holds
     * a short name and one more word, as "Pilot Program" holds "Pilot" and "Hollywood Week
     * Showstopper" holds "Hollywood Week", stays below it.
     */
    private const float TITLE_ALIKE = 0.85;

    /** The most files that may hold one episode between them, as the halves of a double episode do. */
    private const int SHARED_MOST = 4;

    /**
     * The most files with no episode that a title several episodes have looks past on each side for
     * a neighbor whose title took one, see {@see titledNeighbor()}.
     */
    private const int BESIDE_SKIPPED = 2;

    /** The least files a name matched that show both sides name the series' episodes alike. */
    private const int NAMED_LEAST = 3;

    /** The least names of one form, numbers aside, that make the form say nothing. */
    private const int NUMBERED_LEAST = 3;

    /** What a release name adds after the episode's own name. */
    private const string RELEASE_PATTERN = '/\b(?:(?:proper|repack|rerip|real|internal)[\s._-]+)*(?:\d{3,4}[pi]\b|web-?dl|web-?rip|web[\s._-]+(?=\d{3,4}[pi]|[xh]\.?26)|blu-?ray|hdtv|sdtv|dvdrip|remux|[xh]\.?26[45]|hevc|xvid)/i';

    /** @var list<MetadataProviderEpisode> Each episode once, where the numbered season lists it. */
    private readonly array $targets;

    /** @var list<EpisodeName> */
    private readonly array $fileNames;

    /** @var list<EpisodeName> */
    private readonly array $names;

    /** @var list<int|null> Days since the epoch. */
    private readonly array $fileDays;

    /** @var list<int|null> */
    private readonly array $days;

    /** @var array<int, list<int>> Day to the targets of that date, so a date finds its episodes without reading every one. */
    private readonly array $onDay;

    /** @var array<int, int> Target index to its place among the numbered seasons. */
    private readonly array $places;

    /** @var array<int, int> */
    private readonly array $atPlace;

    /** @var array<array-key, int> "season:number", or the absolute number, to a target. */
    private readonly array $byNumber;

    /** @var array<int, list<int>> Entry index to its targets. */
    private array $chosen = [];

    /** @var array<int, int> Entry index to the proofs its candidate was chosen by. */
    private array $bits = [];

    /** @var array<int, true> Entries whose name one episode on each side has, in enough words to be sure alone. */
    private array $named = [];

    /** @var array<int, true> Entries whose candidate a person has to judge. */
    private array $unsure = [];

    /** @var array<int, true> Entries whose own number is another episode by the entries around them. */
    private array $off = [];

    /** @var array<int, list<int>> Target index to its entries. */
    private array $holders = [];

    private bool $namesDiffer = false;

    /** @var array<int, array<int, int>>|null Season to number to entry. */
    private ?array $seasons = null;

    /** @var array<int, int>|null */
    private ?array $sole = null;

    /** @var array<string, list<int>>|null */
    private ?array $byKey = null;

    /** @var array<string, list<int>>|null The entries by the key of their file's own title. */
    private ?array $titleKeys = null;

    private ?EpisodePhrases $phrases = null;

    private ?EpisodeRuntimes $runtimes = null;

    /** How many entries a name or a similar name gave their candidate, counted once the passes are done. */
    private ?int $namedEntries = null;

    /** See {@see comparisons()}. */
    private int $comparisons = 0;

    /** @var array<int, int|null> Entry index to the target its file name names. */
    private array $inFile = [];

    /** @var list<FileEpisode> */
    private readonly array $files;

    /** @var array<int, true> Entries whose file's own name names another episode than Sonarr's, see {@see overrule()}. */
    private readonly array $overruled;

    /**
     * @var array<int, true> The entries of {@see $overruled} whose file's own name is unlike the name
     *                       Sonarr gives the episode, which wait for a person, see {@see overrule()}.
     */
    private readonly array $disputed;

    /** @var list<EpisodeName> Each file's own title, the words its file name gives after its number. */
    private readonly array $titles;

    /**
     * @var array<int, true> Entries whose file is named by an air date that two or more episodes of the
     *   order share, see {@see dateOfName()}, so its number is no proof and a person chooses its episode
     *   where no title in its name tells which.
     */
    private readonly array $sharedDay;

    /** @var array<int, int|null> Entry index to the one target its own title names, see {@see titleTarget()}. */
    private array $titled = [];

    /**
     * @var array<int, true> Overruled entries whose Sonarr episode another file's title names, so the
     *   two files pass their episodes along, as files named in another order do and a title that names
     *   an episode by chance does not.
     */
    private array $traded = [];

    /** @var array<int, true> Entries that gave their episode up to a file whose title names it, see {@see byTitleElsewhere()}. */
    private array $released = [];

    /** @var array{array<int, list<int>>, array<int, int>}|null See {@see fileOrder()}. */
    private ?array $fileOrder = null;

    /**
     * @var array<int, true> Entries that hold the episode Sonarr lists their file on, see {@see bySonarr()},
     *                       or the episode the provider links to that episode, see {@see byLink()}.
     */
    private array $placed = [];

    /**
     * @param list<FileEpisode> $files
     * @param list<MetadataProviderEpisode> $listed
     * @param list<string> $seriesNames
     * @param array<int, list<string>> $answers A person's answers, entry id to the provider's ids, none for not on it.
     *                                         An answer for a file Sonarr manages counts for nothing, see {@see answer()}.
     * @param bool $sonarrOrder Whether these episodes are TheTVDB's in its aired order, the one order Sonarr
     *                          numbers its episodes by, so a file Sonarr manages is the episode of its number.
     */
    public function __construct(
        array $files,
        array $listed,
        array $seriesNames,
        private readonly bool $absolute,
        private readonly array $answers = [],
        private readonly bool $sonarrOrder = false,
    ) {
        usort($listed, static fn(MetadataProviderEpisode $a, MetadataProviderEpisode $b): int => [$a->seasonNumber < 1, $a->seasonNumber, $a->episodeNumber] <=> [$b->seasonNumber < 1, $b->seasonNumber, $b->episodeNumber]);
        $targets = [];
        $listedAt = [];
        $again = [];
        foreach ($listed as $episode) {
            $held = $listedAt[$episode->providerId] ?? null;
            if ($episode->providerId !== '' && $held !== null) {
                $again[] = [$episode, $held];
                continue;
            }
            $listedAt[$episode->providerId] = count($targets);
            $targets[] = $episode;
        }
        $this->targets = $targets;
        $this->names = self::names(array_map(static fn(MetadataProviderEpisode $target): string => $target->name, $targets), $seriesNames);
        $this->days = array_map(static fn(MetadataProviderEpisode $target): ?int => self::day($target->airDate), $targets);
        $onDay = [];
        foreach ($this->days as $t => $day) {
            if ($day !== null) {
                $onDay[$day][] = $t;
            }
        }
        $this->onDay = $onDay;
        $atPlace = [];
        $byNumber = [];
        foreach ($targets as $t => $target) {
            if ($target->seasonNumber >= 1) {
                $atPlace[] = $t;
            }
            $number = self::numberOf($target, $absolute);
            if ($number !== null) {
                $byNumber[$number] ??= $t;
            }
        }
        // An episode an order lists twice is one episode, and each of its numbers names it.
        foreach ($again as [$episode, $t]) {
            $number = self::numberOf($episode, $absolute);
            if ($number !== null) {
                $byNumber[$number] ??= $t;
            }
        }
        $this->atPlace = $atPlace;
        $this->places = array_flip($atPlace);
        $this->byNumber = $byNumber;
        $files = array_values($files);
        // The title in the name of a file Sonarr manages says nothing of its episode, because Sonarr has it on its episode.
        $this->titles = self::names(array_map(static fn(FileEpisode $file): string => $file->managed ? '' : self::titleText($file->fileName), $files), $seriesNames);
        [$this->files, $this->overruled, $this->disputed] = $this->overrule($files, $seriesNames);
        $this->fileNames = self::names(array_map(static fn(FileEpisode $file): string => $file->name, $this->files), $seriesNames);
        $this->fileDays = array_map(static fn(FileEpisode $file): ?int => self::day($file->date ?? self::dateOfName($file)), $this->files);
        $sharedDay = [];
        foreach ($this->files as $e => $file) {
            if ($this->onSharedDay($file)) {
                $sharedDay[$e] = true;
            }
        }
        $this->sharedDay = $sharedDay;
    }

    /**
     * The air date a file's name gives where the name holds no season and episode number and no media
     * manager has the file, as `Show - 2024-03-06 - Title.mkv` of a daily series no Sonarr manages,
     * or null. Such a file stands on the episode its date gives in the order Tabularr numbers the
     * series by, {@see AirDateFilePlacer}, so its date is its proof.
     */
    public static function dateOfName(FileEpisode $file): ?string
    {
        if ($file->managed || $file->sonarrNumber !== null || $file->fileName === '' || preg_match('/s\d{1,4}e\d{1,4}/i', $file->fileName) === 1) {
            return null;
        }
        $date = AirDateName::of($file->fileName);

        return $date === '' ? null : $date;
    }

    /** Whether the file is named by an air date two or more episodes of the order share. */
    private function onSharedDay(FileEpisode $file): bool
    {
        $day = self::day(self::dateOfName($file));

        return $day !== null && count($this->onDay[$day] ?? []) > 1;
    }

    /** @return array<int, EpisodeMatch> Keyed by entry id. */
    public function run(): array
    {
        if ($this->targets === []) {
            $matches = [];
            foreach ($this->files as $e => $file) {
                $matches[$file->entryId] = $this->answer($e) ?? new EpisodeMatch(EpisodeMatchState::None);
            }

            return $matches;
        }
        $this->bySonarr();
        $this->byLink();
        $this->byAnswer();
        $comparable = $this->comparable();
        if ($comparable) {
            $this->byName();
            $this->byFileName();
            $this->byParts();
            $this->bySegments();
            $this->namesDiffer = $this->namesDiffer();
            $this->bySimilarName();
        }
        $this->byIds();
        if ($comparable) {
            $this->byDate();
            $this->byPlace();
        }
        $this->doubtShiftedDates();
        $this->byTitleElsewhere();
        $this->byTitleBeside();
        $this->byOwnNumber();
        $this->byServerId(false);

        $numbered = $this->seasonsTheNumberDecides();
        $matches = [];
        foreach ($this->files as $e => $file) {
            $matches[$file->entryId] = $this->answer($e) ?? $this->verdict($e, isset($numbered[$file->seasonNumber ?? 0]));
        }

        return $matches;
    }

    /**
     * How many times the run read an episode or an entry while it looked for the one that a name,
     * a date, a runtime, or a neighbor of another names. A test holds this count to grow with the
     * size of a series and not with its square, because a daily series lists tens of thousands of
     * episodes and a scan matches it again each time it changes.
     */
    public function comparisons(): int
    {
        return $this->comparisons + ($this->phrases?->lookups() ?? 0) + ($this->runtimes?->reads() ?? 0);
    }

    /**
     * The files Sonarr manages, on TheTVDB's aired order, by the episode Sonarr has the file on,
     * before anything else, a person's answer included: the episode whose Sonarr row names the
     * file's record, or the episode of the file's number where no row names it. Sonarr numbers its
     * episodes by that order alone, and its import is where a person checks which episode a file
     * holds, so a file name that names another episode is out of date and changes nothing. On any
     * other order a file Sonarr manages finds its episode by Sonarr's name and date, as a sure match
     * of TheTVDB's episode would.
     */
    private function bySonarr(): void
    {
        if (!$this->sonarrOrder) {
            return;
        }
        $aired = [];
        foreach ($this->targets as $t => $target) {
            $aired[$target->seasonNumber . ':' . $target->episodeNumber] ??= $t;
        }
        foreach ($this->files as $e => $file) {
            $t = $file->managed && $file->sonarrSeason() !== null ? $aired[$file->sonarrSeason() . ':' . $file->sonarrNumber()] ?? null : null;
            if ($t !== null) {
                $this->choose($e, [$t], EpisodeProof::Sonarr->value, true, true);
                $this->placed[$e] = true;
            }
        }
    }

    /**
     * On another provider's order, a file Sonarr manages takes, sure, the episode that provider itself
     * links to the TheTVDB episode Sonarr has the file on, which is the file's converted ID, see
     * {@see FileEpisode::$convertedId}. The provider's link is its own answer for Sonarr's episode, so
     * it stands where the provider's title or date of the episode differ from Sonarr's, as TMDB's
     * "Untitled Draft Ten" does. A file with no link, which includes a TheTVDB episode the provider
     * links to more than one episode, finds its episode by Sonarr's name and date as before.
     */
    private function byLink(): void
    {
        if ($this->sonarrOrder) {
            return;
        }
        $byId = [];
        foreach ($this->targets as $t => $target) {
            if ($target->providerId !== '') {
                $byId[$target->providerId] ??= $t;
            }
        }
        foreach ($this->files as $e => $file) {
            $t = $file->managed && $file->convertedId !== '' ? $byId[$file->convertedId] ?? null : null;
            if ($t !== null) {
                $this->choose($e, [$t], EpisodeProof::ConvertedId->value | EpisodeProof::Sonarr->value, true, true);
                $this->placed[$e] = true;
            }
        }
    }

    /** A person's answers, which take their episodes before anything else does. */
    private function byAnswer(): void
    {
        $byId = [];
        foreach ($this->targets as $t => $target) {
            $byId[$target->providerId] ??= $t;
        }
        foreach ($this->files as $e => $file) {
            $ids = $file->managed ? null : $this->answers[$file->entryId] ?? null;
            if ($ids !== null) {
                $this->choose($e, array_values(array_filter(array_map(static fn(string $id): ?int => $byId[$id] ?? null, $ids), is_int(...))), EpisodeProof::ConvertedId->value, true, true);
            }
        }
    }

    /**
     * The match a person's answer gives the entry, or null. An answer for a file Sonarr manages gives
     * none, because the file is on the episode Sonarr has it on, so it stays stored and counts again
     * only once Sonarr no longer lists the file.
     */
    private function answer(int $e): ?EpisodeMatch
    {
        $ids = $this->files[$e]->managed ? null : $this->answers[$this->files[$e]->entryId] ?? null;
        if ($ids === null) {
            return null;
        }
        $numbered = in_array($this->ownNumber($e), $this->chosen[$e] ?? [], true);

        return new EpisodeMatch(EpisodeMatchState::Person, $ids, $numbered ? EpisodeProof::Number->value : 0);
    }

    /** Whether any file can be compared with any episode by a name or a date. */
    private function comparable(): bool
    {
        $named = array_any($this->names, static fn(EpisodeName $name): bool => !$name->generic);
        $dated = array_any($this->days, static fn(?int $day): bool => $day !== null);

        return ($named && (array_any($this->fileNames, static fn(EpisodeName $name): bool => !$name->generic) || $this->anyNameInFile()))
            || ($dated && array_any($this->fileDays, static fn(?int $day): bool => $day !== null));
    }

    private function anyNameInFile(): bool
    {
        foreach (array_keys($this->files) as $e) {
            if ($this->nameInFile($e) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The seasons whose every number the provider holds, in a title where no evidence puts an
     * episode off its own number. The number decides an entry there that holds nothing to compare.
     * A title with no evidence at all needs every season's numbers.
     *
     * @return array<int, true>
     */
    private function seasonsTheNumberDecides(): array
    {
        $evidence = self::STRONG | EpisodeProof::Date->value;
        $fits = $this->numbersFit();
        $found = false;
        $decides = [];
        $lacking = [];
        foreach ($this->files as $e => $file) {
            $season = $file->seasonNumber ?? 0;
            if ($season < 1) {
                continue;
            }
            $own = $this->ownNumber($e);
            if ((($this->bits[$e] ?? 0) & $evidence) !== 0 && isset($this->places[$this->chosen[$e][0] ?? -1])) {
                if (!in_array($own, $this->chosen[$e], true)) {
                    return [];
                }
                $found = true;
            }
            if ($own === null) {
                $lacking[$season] = true;
            }
            $decides[$season] = true;
        }

        return $found || $fits ? array_diff_key($decides, $lacking) : [];
    }

    /** Whether the order holds every entry with a file outside the specials by its number. */
    private function numbersFit(): bool
    {
        $onDisk = array_any($this->files, static fn(FileEpisode $file): bool => $file->fileName !== '');
        foreach ($this->files as $e => $file) {
            if ((!$onDisk || $file->fileName !== '') && $file->seasonNumber !== null && $file->seasonNumber >= 1 && $this->ownNumber($e) === null) {
                return false;
            }
        }

        return true;
    }

    /** Whether a name or a date of the entry can be held against the episode's. */
    private function comparableWith(int $e, int $t): bool
    {
        return ($this->names[$t]->tells() && ($this->fileNames[$e]->tells() || $this->nameInFile($e) !== null))
            || ($this->days[$t] !== null && $this->fileDays[$e] !== null);
    }

    /** One name on each side is that episode. A name several hold needs the date too. */
    private function byName(): void
    {
        $files = $this->groupByKey($this->fileNames);
        $targets = $this->groupByKey($this->names);
        foreach ($files as $key => $es) {
            $ts = $targets[$key] ?? [];
            if (count($ts) === 1 && count($es) === 1 && !$this->fileNames[$es[0]]->numbered) {
                $this->choose($es[0], [$ts[0]], EpisodeProof::Name->value);
                // Letters alone would take "Meet the Alphabets" for "Meet Alphabet S".
                if (($this->chosen[$es[0]] ?? []) === [$ts[0]] && $this->fileNames[$es[0]]->tells() && $this->names[$ts[0]]->tells() && $this->fileNames[$es[0]]->words === $this->names[$ts[0]]->words && $this->writtenWords($es[0]) >= self::TELLING_WORDS) {
                    $this->named[$es[0]] = true;
                }
                continue;
            }
            // A name a long series gives many episodes would compare each of them with all the others,
            // so each side of the name is sorted by day, and a day without a date is near every day.
            $targetsOnDay = self::onDays($ts, $this->days);
            $filesOnDay = self::onDays($es, $this->fileDays);
            foreach ($es as $e) {
                $day = $this->fileDays[$e];
                if ($day === null) {
                    continue;
                }
                $near = $targetsOnDay[''] ?? [];
                $mates = count($filesOnDay[''] ?? []);
                for ($other = $day - self::CONFLICT_DAYS; $other <= $day + self::CONFLICT_DAYS; $other++) {
                    $this->comparisons++;
                    array_push($near, ...$targetsOnDay[$other] ?? []);
                    $mates += count($filesOnDay[$other] ?? []);
                    if (count($near) > 1 || $mates > 1) {
                        break;
                    }
                }
                if (count($near) === 1 && $mates === 1 && $this->days[$near[0]] === $day) {
                    $this->choose($e, $near, EpisodeProof::Name->value);
                }
            }
        }
    }

    /**
     * The indexes by their day, those without a date under ''.
     *
     * @param list<int> $indexes
     * @param list<int|null> $days
     * @return array<array-key, list<int>>
     */
    private static function onDays(array $indexes, array $days): array
    {
        $onDays = [];
        foreach ($indexes as $index) {
            $onDays[$days[$index] ?? ''][] = $index;
        }

        return $onDays;
    }

    /** The words of the entry's name as written, where a run with no space is one word. */
    private function writtenWords(int $e): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}][^\s]*/u', $this->files[$e]->name);
    }

    /** A file whose manager names no episode, by the longest provider name its file name holds. */
    private function byFileName(): void
    {
        $found = [];
        foreach ($this->files as $e => $file) {
            if ($file->name === '' && !isset($this->chosen[$e])) {
                $t = $this->nameInFile($e);
                if ($t !== null) {
                    $found[$t][] = $e;
                }
            }
        }
        foreach ($found as $t => $es) {
            if (count($es) === 1 && !isset($this->holders[$t])) {
                $this->choose($es[0], [$t], EpisodeProof::Name->value);
                $this->nameByTitle($es[0], $t);
            }
        }
    }

    /**
     * The one target whose name the words of the file name hold, the longest when one holds another,
     * or else the one whose name is the file's own title, which a name too short to look for in a
     * file name, as "The End", is.
     */
    private function nameInFile(int $e): ?int
    {
        $file = $this->files[$e];
        if ($file->name !== '' || $file->fileName === '' || $file->managed) {
            return null;
        }
        if (array_key_exists($e, $this->inFile)) {
            return $this->inFile[$e];
        }

        return $this->inFile[$e] = $this->phraseIn($file->fileName) ?? $this->titleTarget($e, $file);
    }

    /**
     * The one target that a file's own title names exactly, or alike as two spellings of one name
     * are, or null. A title that says nothing, as "Episode 5" does, names none. A name several
     * episodes have names the one of the file's own season where only one there has it, and else
     * none. A number that ends the title is the part it names where the provider names the part so,
     * as "Bad Bird Uncaged 1" names "Bad Bird Uncaged (1)".
     */
    private function titleTarget(int $e, FileEpisode $file): ?int
    {
        if (array_key_exists($e, $this->titled)) {
            return $this->titled[$e];
        }
        $title = $this->titles[$e];
        if ($title->generic || $file->fileName === '') {
            return $this->titled[$e] = null;
        }
        $this->byKey ??= $this->groupByKey($this->names);
        // A name of a form several share, as "Engineering Disasters 2", names an episode only letter for letter.
        $exact = $this->byKey[$title->key] ?? [];
        if ($exact === [] && $title->part === null && preg_match('/^(.+\D)(\d)$/', $title->key, $part) === 1) {
            $exact = $this->byKey[$part[1] . '#' . $part[2]] ?? [];
        }
        if (count($exact) > 1) {
            $exact = array_values(array_filter($exact, fn(int $t): bool => $this->targets[$t]->seasonNumber === $file->seasonNumber));
            $t = count($exact) === 1 ? $exact[0] : null;
        } elseif ($exact !== []) {
            $t = $exact[0];
        } elseif ($title->tells()) {
            $t = $this->phraseIn($file->fileName);
            $t = $t !== null && $this->names[$t]->tells() && $title->similarity($this->names[$t]) >= self::TITLE_ALIKE && !$this->sequelOf($title, $this->names[$t]) ? $t : null;
        } else {
            $t = null;
        }

        return $this->titled[$e] = $t !== null && $this->reachable($file, $t) ? $t : null;
    }

    /**
     * Whether a title may name the target from where the file stands. Any special may be named, and
     * any episode of the file's own season. An episode of another numbered season may be named only
     * where the order lists no episode at the file's own number, as for the files of a season the
     * provider has none of, because the name of an episode a provider gives each season, as
     * "Reunion", names another season's by chance where the file's own number holds one already.
     */
    private function reachable(FileEpisode $file, int $t): bool
    {
        $season = $this->targets[$t]->seasonNumber;

        return $this->absolute || $season < 1 || ($file->seasonNumber ?? 0) < 1 || $season === $file->seasonNumber || $this->atNumberOf($file) === null;
    }

    /**
     * The one target that a file's own title names a part of, as "Invited to an Assassination Part 1"
     * names one half of the special "Invited to an Assassination", where no episode of the provider
     * is named as that part.
     */
    private function halfTarget(int $e): ?int
    {
        $title = $this->titles[$e];
        if ($title->part === null || !$title->tells() || $title->baseKey === '') {
            return null;
        }
        $this->byKey ??= $this->groupByKey($this->names);
        $whole = $this->byKey[$title->baseKey] ?? [];

        return count($whole) === 1 && !isset($this->byKey[$title->key]) && $this->reachable($this->files[$e], $whole[0]) ? $whole[0] : null;
    }

    /**
     * Marks the entry as sure of the target its own title names, where the title is the target's name
     * letter for letter and either has enough words to be sure alone or passes its Sonarr episode to
     * another file whose title names that one.
     */
    private function nameByTitle(int $e, int $t): void
    {
        if (($this->chosen[$e] ?? []) === [$t] && $this->titles[$e]->key === $this->names[$t]->key
            && ($this->titleWords($e) >= self::TELLING_WORDS || isset($this->traded[$e]))) {
            $this->named[$e] = true;
        }
    }

    /**
     * Whether a title is the target's name with a Roman numeral after it while another file's title
     * names the target whole, as Atomic Puppet's "AP vs. Disastro II" is beside the file "AP vs.
     * Disastro", so the title names the second of that name. Without such a file the numeral may
     * number a half, as "Peter Pan Returns I" and "II" are the halves of one special.
     */
    private function sequelOf(EpisodeName $title, EpisodeName $name): bool
    {
        $this->titleKeys ??= $this->groupByKey($this->titles);
        $words = $title->words;

        return isset($this->titleKeys[$name->key]) && count($words) === count($name->words) + 1
            && array_slice($words, 0, -1) === $name->words && preg_match('/^(?:ii|iii|iv|vi|vii|viii|ix)$/', $words[count($words) - 1]) === 1;
    }

    /** The words of the file's own title as written. */
    private function titleWords(int $e): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}][^\s]*/u', self::titleText($this->files[$e]->fileName));
    }

    /**
     * A file that no pass gave an episode, by the episode its own title names wherever it stands: in
     * another season, among the specials, or in a season the provider numbers by year. Another entry
     * may hold that episode already, as Sonarr's entry of it with no file does, or the file of the
     * same episode in another season, and the two files of a double episode hold it together, so the
     * file shares it. Up to {@see SHARED_MOST} files in a row may name one episode, or its parts.
     *
     * A file whose own title names another episode, and holds this one by Sonarr's name, a server,
     * or a date, all of which follow its number, gives the episode up to the file that names it, and
     * an episode a person gave an entry is never shared. A file that gives its episode up may hold a
     * title that names another, so the pass runs again while it frees files, as Modern Marvels'
     * "Empire State Building" frees its Sonarr episode "Grand Coulee Dam" to the file titled so and
     * then takes the episode its own title names. Each pass frees only files it did not free before,
     * so the passes end.
     */
    private function byTitleElsewhere(): void
    {
        do {
            $freed = count($this->released);
            $this->titleElsewherePass();
        } while (count($this->released) > $freed);
    }

    /** One pass of {@see byTitleElsewhere()}. */
    private function titleElsewherePass(): void
    {
        $found = [];
        foreach ($this->files as $e => $file) {
            if (isset($this->chosen[$e]) || $file->fileName === '') {
                continue;
            }
            $t = $this->titleTarget($e, $file) ?? $this->halfTarget($e);
            if ($t !== null) {
                $found[$t][] = $e;
            }
        }
        $this->takeByTitle($found);
    }

    /**
     * A file that no pass gave an episode and whose own title names several episodes of the
     * provider, by the one of them that stands beside the episodes its neighbors' titles took, as
     * Jersey Shore: Family Vacation's S09E05 "Back to School" is S08E23 after S09E04's title took
     * S08E22, while S08E01 has that name too. The pass runs again while it gives files an episode,
     * because a file it gives one is the neighbor of the next. A title whose neighbors point to none
     * of its episodes says nothing about which it is, so its file waits for a person.
     */
    private function byTitleBeside(): void
    {
        do {
            $found = [];
            foreach ($this->files as $e => $file) {
                if (!isset($this->chosen[$e]) && $file->fileName !== '' && $this->titleTarget($e, $file) === null) {
                    $t = $this->besideTarget($e, $file);
                    if ($t !== null) {
                        $found[$t][] = $e;
                    }
                }
            }
            $before = count($this->chosen);
            $this->takeByTitle($found, false);
        } while (count($this->chosen) > $before);
    }

    /**
     * The one of the episodes the file's own title names that stands as far from the episode its
     * nearest titled neighbor on either side holds as the two files stand apart, where only one does.
     * A titled neighbor is a file of the same season whose own title is that episode's name letter
     * for letter, in enough words to be sure alone, see {@see nameByTitle()}.
     */
    private function besideTarget(int $e, FileEpisode $file): ?int
    {
        $candidates = $this->titleCandidates($e, $file);
        if (count($candidates) < 2) {
            return null;
        }
        $pointed = [];
        foreach ([-1, 1] as $side) {
            $neighbor = $this->titledNeighbor($e, $file, $side);
            if ($neighbor === null) {
                continue;
            }
            [$step, $place] = $neighbor;
            foreach ($candidates as $t) {
                if (($this->places[$t] ?? null) === $place - $step) {
                    $pointed[$t] = true;
                }
            }
        }

        return count($pointed) === 1 ? array_key_first($pointed) : null;
    }

    /**
     * The nearest file on one side of the entry in its own season, by its number, that holds an
     * episode, as how many numbers it stands from the entry, negative before it, and that episode's
     * place among the numbered seasons, where the file's own title is surely that one episode. Up to
     * {@see BESIDE_SKIPPED} files with no episode between them are passed over, as Jersey Shore's
     * S09E02 "TBD" is.
     *
     * @param -1|1 $side
     * @return array{int, int}|null
     */
    private function titledNeighbor(int $e, FileEpisode $file, int $side): ?array
    {
        $this->fileOrder ??= $this->fileOrder();
        [$season, $at] = $this->fileOrder;
        $row = $season[$file->seasonNumber ?? 0] ?? [];
        $index = $at[$e] ?? null;
        for ($step = 1; $index !== null && $step <= self::BESIDE_SKIPPED + 1; $step++) {
            $this->comparisons++;
            $n = $row[$index + $step * $side] ?? null;
            if ($n === null) {
                return null;
            }
            $held = $this->chosen[$n] ?? [];
            if ($held === []) {
                continue;
            }

            return count($held) === 1 && isset($this->named[$n]) && !isset($this->unsure[$n]) && $this->titleTarget($n, $this->files[$n]) === $held[0] && isset($this->places[$held[0]])
                ? [$this->files[$n]->number - $file->number, $this->places[$held[0]]]
                : null;
        }

        return null;
    }

    /**
     * The entries with a file of each season in the order of their numbers, and each entry's
     * position there.
     *
     * @return array{array<int, list<int>>, array<int, int>}
     */
    private function fileOrder(): array
    {
        $season = [];
        foreach ($this->files as $e => $file) {
            if ($file->fileName !== '' && $file->seasonNumber !== null) {
                $season[$file->seasonNumber][] = $e;
            }
        }
        $at = [];
        foreach ($season as $number => $es) {
            usort($es, fn(int $a, int $b): int => $this->files[$a]->number <=> $this->files[$b]->number);
            $season[$number] = $es;
            foreach ($es as $position => $e) {
                $at[$e] = $position;
            }
        }

        return [$season, $at];
    }

    /**
     * The episodes the file's own title is the name of, letter for letter, which the file may name
     * from where it stands: those of its own season where any there has the name, and else all.
     *
     * @return list<int>
     */
    private function titleCandidates(int $e, FileEpisode $file): array
    {
        $title = $this->titles[$e];
        if ($title->generic) {
            return [];
        }
        $this->byKey ??= $this->groupByKey($this->names);
        $exact = $this->byKey[$title->key] ?? [];
        $own = array_values(array_filter($exact, fn(int $t): bool => $this->targets[$t]->seasonNumber === $file->seasonNumber));

        return array_values(array_filter($own !== [] ? $own : $exact, fn(int $t): bool => $this->reachable($file, $t)));
    }

    /**
     * Gives each file the episode its own title names, by target, sharing it with the files that hold
     * it, after taking it back from a holder whose own title names another. Where the title alone does
     * not decide the episode, as in {@see byTitleBeside()}, no holder gives it up, and an episode such
     * a holder keeps is not given.
     *
     * @param array<int, list<int>> $found
     */
    private function takeByTitle(array $found, bool $takesFromOthers = true): void
    {
        foreach ($found as $t => $es) {
            $halves = array_any($es, fn(int $e): bool => $this->titles[$e]->part !== null);
            // Copies of one episode may stand anywhere, and the parts of one stand in a row.
            if ((count($es) > 1 && (count($es) > self::SHARED_MOST || ($halves && !$this->consecutiveFiles($es))))
                || array_any($this->holders[$t] ?? [], fn(int $held): bool => isset($this->answers[$this->files[$held]->entryId]))) {
                continue;
            }
            if (!$takesFromOthers && array_any($this->holders[$t] ?? [], fn(int $held): bool => $this->namesAnother($held, $t))) {
                continue;
            }
            foreach ($this->holders[$t] ?? [] as $held) {
                if (!isset($this->released[$held]) && $this->namesAnother($held, $t)) {
                    $this->release($held);
                    $this->released[$held] = true;
                }
            }
            foreach ($es as $e) {
                $this->choose($e, [$t], EpisodeProof::Name->value, !$halves || $this->oneItem($es) || $this->runsAsLongAs($t, $es), true);
                $this->nameByTitle($e, $t);
            }
        }
    }

    /**
     * Whether the entry's file has a title of its own that names neither the target nor a part of it,
     * nor anything like its name, and whose file name does not hold the target's name either.
     */
    private function namesAnother(int $e, int $t): bool
    {
        $file = $this->files[$e];
        $title = $this->titles[$e];

        return $file->fileName !== '' && $title->tells() && $this->names[$t]->tells() && $this->titleTarget($e, $file) !== $t && $this->halfTarget($e) !== $t
            && $this->phraseIn($file->fileName) !== $t && $title->similarity($this->names[$t]) < self::TITLE_ALIKE;
    }

    /**
     * Whether the entry's own title speaks against the target: the title names another episode, or
     * the entry gave its episode up to a file whose title names it and its own title names none.
     * A title that names nothing on the provider says nothing against an episode, because a file
     * may be titled in another translation than the provider's names, as "Dark's Revival" is of
     * "Dark Reborn".
     */
    private function titleRefutes(int $e, int $t): bool
    {
        $named = $this->titleTarget($e, $this->files[$e]) ?? $this->halfTarget($e);

        return $named !== null ? $named !== $t : isset($this->released[$e]);
    }

    /** Takes the entry's candidate back, so its episodes are free for another entry. */
    private function release(int $e): void
    {
        foreach ($this->chosen[$e] ?? [] as $t) {
            $this->holders[$t] = array_values(array_diff($this->holders[$t] ?? [], [$e]));
            if ($this->holders[$t] === []) {
                unset($this->holders[$t]);
            }
        }
        unset($this->chosen[$e], $this->bits[$e], $this->named[$e], $this->unsure[$e]);
    }

    /** The one target whose name the words of a file name after its number or its air date hold, the longest when one holds another. */
    private function phraseIn(string $fileName): ?int
    {
        $tail = self::withoutRelease(self::afterNumber($fileName));

        return $this->phrases()->longestIn(EpisodeName::words($tail));
    }

    /**
     * The files with Sonarr's name and date set aside where the file's own name names another episode
     * than Sonarr's, and the entries that happened to. Only a file Sonarr does not manage is read so:
     * Sonarr has an episode at the file's number but lists another file there, or none, so the file's
     * own name is its evidence. A file Sonarr manages is on the episode Sonarr lists it on, and its
     * name, where it names another, is out of date, see {@see bySonarr()}.
     *
     * Sonarr has the episode of the file's number in its own order, so a show kept in another order,
     * as a DVD order, has Sonarr's name and date of another episode on most such files. The file's name
     * is the person's, and a media server that matched the file in the order the person set agrees with
     * it. So where the file's name names one of the provider's episodes, no server names another, and
     * Sonarr's name or date names a third, the file's name decides, and the passes below read it as
     * they read a file Sonarr names nothing of. A file whose name names nothing, and a server alone,
     * leave Sonarr's episode, because Plex numbers a file in the order of its library, which may be
     * another than the one the file follows. Sonarr's episode is the one its name names, else the one
     * of its date, so a name in another language with the provider's date names the same episode.
     *
     * A file's name can hold the title of another episode by chance, as `S01E03 - Pilot Program` does
     * beside an episode named "Pilot", and Sonarr's episode stays in the two cases that tell such a
     * name from a show kept in another order. In the first, another file holds the named episode by
     * its own name and by Sonarr alike, because one episode is not two files' and a show in another
     * order has Sonarr's name of a third episode on that file too. In the second, the words of the
     * file's name are as much like the name of Sonarr's episode as two spellings of one name are,
     * because the name then names Sonarr's episode in other words.
     *
     * A media server that shows Sonarr's episode read the file's number as Sonarr did, so it says
     * nothing of the file's content that Sonarr has not said. Where the file's own title names another
     * episode whole, exactly or as alike as two spellings of one name, as "The Quicksand Girlfriend"
     * on a file Sonarr and Plex both take for "Like Father, Like Gun" does, the title decides, and the
     * server's ids of Sonarr's episode are set aside with Sonarr's name and date, because they came
     * from the number too. A title that only holds another episode's name, as "Pilot Program" holds
     * "Pilot", is not enough against them.
     *
     * Where the file's own name is also unlike the name Sonarr gives the episode at its number, the
     * match waits for a person, who chooses the file's episode in Choose Episodes, because nothing but
     * the file's name speaks for either episode. A file titled as Sonarr names it, whose Sonarr date is
     * the one that is off, as on Mojo Swoptops, does not disagree with Sonarr's name.
     *
     * @param list<FileEpisode> $files
     * @param list<string> $seriesNames
     * @return array{0: list<FileEpisode>, 1: array<int, true>, 2: array<int, true>}
     */
    private function overrule(array $files, array $seriesNames): array
    {
        if ($this->targets === []) {
            return [$files, [], []];
        }
        $byName = $this->groupByKey($this->names);
        $byId = [];
        foreach ($this->targets as $t => $target) {
            if ($target->providerId !== '') {
                $byId[$target->providerId] ??= $t;
            }
        }
        $managerNames = self::names(array_map(static fn(FileEpisode $file): string => $file->name, $files), $seriesNames);
        /** @var array<int, int> $differing Entry index to the target its file's name names, where Sonarr names another. */
        $differing = [];
        /** @var array<int, int> $sonarrs Entry index to Sonarr's target, where the file's name names another. */
        $sonarrs = [];
        /** @var array<int, true> $unlikeSonarr The entries of $differing whose file's name is unlike Sonarr's name for its episode. */
        $unlikeSonarr = [];
        /** @var array<int, true> $numbered The entries whose server shows Sonarr's target too. */
        $numbered = [];
        /** @var array<int, true> $agreed The targets a file's own name and Sonarr both name. */
        $agreed = [];
        /** @var array<int, array{0: int|null, 1: int|null}> $own Entry index to the targets its file's name holds and its title names. */
        $own = [];
        /** @var array<int, list<int>> $claimed Target to the entries whose file's name holds it or whose title names it. */
        $claimed = [];
        foreach ($files as $e => $file) {
            if ($file->name !== '' && $file->fileName !== '' && !$file->managed) {
                $own[$e] = [$this->phraseIn($file->fileName), $this->titleTarget($e, $file)];
                foreach (array_unique(array_filter($own[$e], is_int(...))) as $t) {
                    $claimed[$t][] = $e;
                }
            }
        }
        foreach ($own as $e => [$named, $titled]) {
            $file = $files[$e];
            if ($named === null && $titled === null) {
                continue;
            }
            $manager = $managerNames[$e]->generic ? [] : $byName[$managerNames[$e]->key] ?? [];
            // A name several episodes have is Sonarr's one of its date, or of the file's season.
            if (count($manager) > 1) {
                $day = self::day($file->date);
                $dated = array_values(array_filter($manager, fn(int $t): bool => $day !== null && $this->days[$t] === $day));
                $manager = count($dated) === 1 ? $dated : array_values(array_filter($manager, fn(int $t): bool => $this->targets[$t]->seasonNumber === $file->seasonNumber));
            }
            if ($manager === []) {
                $day = self::day($file->date);
                $manager = $day === null ? [] : $this->onDay[$day] ?? [];
                $this->comparisons += count($manager);
            }
            $served = array_values(array_unique(array_filter(array_map(static fn(string $id): ?int => $byId[$id] ?? null, $file->serverIds), is_int(...))));
            // A file titled as Sonarr names its episode, where Sonarr's episode is the provider's at
            // the file's own number and no other file's name names it, holds that episode, and a title
            // only alike to an episode elsewhere is the provider naming another episode in like words,
            // as TMDB's special "Totsuki Elite Ten" is beside Food Wars' "The New Totsuki Elite Ten",
            // which TMDB names '"The Totsuki Ten" Reborn'. Where Sonarr dates the file as the provider
            // dates another episode, its date is the one that is off, as it is a day off on Mojo
            // Swoptops, and where another file's name names the episode at this file's number, the
            // provider holds the two in the other order, as TMDB holds two of Scare Tactics.
            $asSonarr = $manager !== [] && $manager === [$this->atNumberOf($file)] && ($claimed[$manager[0]] ?? [$e]) === [$e]
                && !$managerNames[$e]->generic && self::ownName($file->fileName)->similarity($managerNames[$e]) >= self::TITLE_ALIKE;
            if ($manager !== [] && ($asSonarr || $manager === [$named] || $manager === [$titled])) {
                $agreed[$manager[0]] = true;
                continue;
            }
            // The servers that show Sonarr's episode are set aside, and the rest must show none or the named one.
            $beyond = count($manager) === 1 ? array_values(array_diff($served, $manager)) : $served;
            $follows = $beyond !== $served;
            if ($follows && ($named === null || $beyond !== [$named])) {
                $named = $titled;
            }
            if ($named === null) {
                continue;
            }
            if (count($manager) !== 1 || ($beyond !== [] && $beyond !== [$named])) {
                continue;
            }
            if (self::ownName($file->fileName)->similarity($this->names[$manager[0]]) < self::SIMILAR_LEAST) {
                $differing[$e] = $named;
                if (self::unlike($file->fileName, $managerNames[$e])) {
                    $unlikeSonarr[$e] = true;
                }
                $sonarrs[$e] = $manager[0];
                if ($follows) {
                    $numbered[$e] = true;
                }
            }
        }
        $overruled = [];
        $disputed = [];
        foreach ($differing as $e => $named) {
            if (!isset($agreed[$named])) {
                $overruled[$e] = true;
                if (isset($unlikeSonarr[$e])) {
                    $disputed[$e] = true;
                }
                $files[$e] = $files[$e]->withoutManager();
                if (isset($numbered[$e])) {
                    $files[$e] = self::withoutIdsOf($files[$e], $this->targets[$sonarrs[$e]]->providerId);
                }
            }
        }
        if ($overruled !== []) {
            $titledBy = [];
            foreach ($files as $e => $file) {
                $t = $file->fileName === '' ? null : $this->titleTarget($e, $file);
                if ($t !== null) {
                    $titledBy[$t][] = $e;
                }
            }
            foreach (array_keys($overruled) as $e) {
                if (array_diff($titledBy[$sonarrs[$e]] ?? [], [$e]) !== []) {
                    $this->traded[$e] = true;
                }
            }
        }

        return [array_values($files), $overruled, $disputed];
    }

    /** The file without the ids a server and another provider gave it of one episode. */
    private static function withoutIdsOf(FileEpisode $file, string $providerId): FileEpisode
    {
        return $file->withIds(
            array_values(array_filter($file->serverIds, static fn(string $id): bool => $id !== $providerId)),
            $file->convertedId === $providerId ? '' : $file->convertedId,
        );
    }

    /**
     * Whether a file's own name names another episode than the one Sonarr names `$sonarrName`, where
     * Sonarr's name is not a generic one such as "Episode 5". Such a file is one that only watching it
     * settles, see {@see overrule()}, and Rename in Sonarr offers it a new name.
     */
    public static function namedUnlike(string $fileName, string $sonarrName): bool
    {
        return self::unlike($fileName, EpisodeName::read($sonarrName));
    }

    /** Whether the file's own name is unlike Sonarr's name of its episode, which is not generic. */
    private static function unlike(string $fileName, EpisodeName $sonarrs): bool
    {
        return !$sonarrs->generic && self::ownName($fileName)->similarity($sonarrs) < self::SIMILAR_LEAST;
    }

    /**
     * Whether two episode names are alike enough to name one episode, as the run asks of a file's
     * name and Sonarr's, so a person's choice can be told to be Sonarr's episode or another.
     */
    public static function sameEpisodeName(string $one, string $other): bool
    {
        return EpisodeName::read($one)->similarity(EpisodeName::read($other)) >= self::SIMILAR_LEAST;
    }

    /** The name a file's own name gives its episode: the words after its number, without the release and the extension. */
    private static function ownName(string $fileName): EpisodeName
    {
        return EpisodeName::read(self::titleText($fileName));
    }

    /**
     * The words a file name gives after its number, or after the air date a daily series' file is named
     * by, without the release's tags, its group, and the extension, as "Bo Fight" of
     * `Happy Endings - S01E02 - [Bluray-1080p] - Bo Fight -GROUP.mkv`. The
     * group follows a dash with no space after it, and its name may hold an underscore, a dash, or a
     * second word, as `-Koten_Gars`, `-F-R`, and `-cYpHer HONE` do. An absolute number or a year that
     * stands before the title on its own, as `S18E44 - 987 - A Dream Encounter!` and
     * `S01E004 - 1982 - The Chopper` have, is no part of it. A part ending after the group, as Tabularr
     * writes one after Sonarr's name in `Diabolic -ECI - part2`, stays after the title, as `Diabolic -
     * part2`, so the title is read without the group and the part is still told.
     */
    public static function titleText(string $fileName): string
    {
        $tail = self::withoutRelease(self::afterNumber($fileName));
        $tail = rtrim(preg_replace('/\.\w{2,4}$/', '', rtrim($tail)) ?? $tail);
        $ending = MediaPartParser::partEnding($tail);
        $tail = substr($tail, 0, strlen($tail) - strlen($ending));
        $tail = (preg_replace('/\s-[\p{L}\p{N}][^\s]*(?:\s[\p{L}\p{N}][^\s]*)?$/u', '', rtrim($tail)) ?? $tail) . $ending;

        return trim(preg_replace('/^[\s._-]*(?:\d{1,4}\s+-\s+(?:[\s._-]*-\s+)?)?/', '', $tail) ?? $tail);
    }

    /** What a file name holds after its season and episode number, or after the air date a daily series' file has in its place. */
    private static function afterNumber(string $fileName): string
    {
        return preg_split('/s\d{1,4}e\d{1,4}(?:[-e]+\d{1,4})*/i', $fileName, 2)[1] ?? AirDateName::after($fileName);
    }

    /** The text of a file name after its number, without the tags and the group of a release. */
    private static function withoutRelease(string $tail): string
    {
        $bare = preg_replace('/(?:\[[^\]]*\]|\{[^}]*\})(?:-\w+(?=\.\w{2,4}$))?/', ' ', $tail) ?? $tail;

        return preg_split(self::RELEASE_PATTERN, $bare, 2)[0] ?? $bare;
    }

    /** Each target's name in words, where a name that short tells anything. */
    private function phrases(): EpisodePhrases
    {
        if ($this->phrases !== null) {
            return $this->phrases;
        }
        $phrases = [];
        foreach ($this->targets as $t => $target) {
            $phrase = $this->names[$t]->generic ? '' : implode(' ', EpisodeName::words($target->name));
            if (strlen($phrase) >= self::PHRASE_LEAST) {
                $phrases[$t] = $phrase;
            }
        }

        return $this->phrases = new EpisodePhrases($phrases);
    }

    /** "Pilot (1)" and "Pilot (2)" against one "Pilot", and the reverse. */
    private function byParts(): void
    {
        $files = $this->groupByBase($this->fileNames, $this->chosen);
        $targets = $this->groupByBase($this->names, $this->holders);
        foreach ($files as $base => $es) {
            $ts = $targets[$base] ?? [];
            if ($ts === []) {
                continue;
            }
            $fileParts = array_filter($es, fn(int $e): bool => $this->fileNames[$e]->part !== null);
            $targetParts = array_filter($ts, fn(int $t): bool => $this->names[$t]->part !== null);
            if (count($ts) === 1 && $targetParts === [] && count($fileParts) === count($es) && count($es) > 1 && count($es) <= 4 && $this->consecutiveFiles($es)) {
                $certain = $this->oneItem($es) || $this->runsAsLongAs($ts[0], $es);
                foreach ($es as $e) {
                    $this->choose($e, $ts, EpisodeProof::Name->value, $certain, true);
                }
            } elseif (count($es) === 1 && $fileParts === [] && count($targetParts) === count($ts) && count($ts) > 1 && count($ts) <= 4 && $this->consecutiveTargets($ts)) {
                usort($ts, fn(int $a, int $b): int => [$this->names[$a]->part, $this->places[$a] ?? $a] <=> [$this->names[$b]->part, $this->places[$b] ?? $b]);
                $this->choose($es[0], $ts, EpisodeProof::Name->value, $this->fileHoldsAll($es[0], $ts));
            }
        }
        $this->byOneSidedPart();
    }

    /** "Riddle Me This" against "Riddle Me This (1)", where no other episode of either side has the name. */
    private function byOneSidedPart(): void
    {
        $files = $this->groupByBase($this->fileNames, []);
        $targets = $this->groupByBase($this->names, []);
        foreach ($files as $base => $es) {
            $ts = $targets[$base] ?? [];
            if (count($es) === 1 && count($ts) === 1 && ($this->fileNames[$es[0]]->part === null) !== ($this->names[$ts[0]]->part === null)) {
                $this->choose($es[0], $ts, EpisodeProof::Similar->value);
            }
        }
    }

    /** A name joined from several, such as "Boating School / Pizza Delivery", against its parts. */
    private function bySegments(): void
    {
        $targets = $this->groupByKey($this->names);
        foreach ($this->files as $e => $file) {
            $segments = isset($this->chosen[$e]) ? [] : EpisodeName::segments($file->name);
            $ts = [];
            foreach ($segments as $segment) {
                $held = $targets[$segment->key] ?? [];
                if (count($held) === 1 && !isset($this->holders[$held[0]])) {
                    $ts[$held[0]] = $held[0];
                }
            }
            if ($ts !== [] && count($ts) === count($segments) && $this->consecutiveTargets(array_values($ts))) {
                $this->choose($e, array_values($ts), EpisodeProof::Name->value);
            }
        }
        $files = $this->groupByKey($this->fileNames);
        foreach ($this->targets as $t => $target) {
            $segments = isset($this->holders[$t]) ? [] : EpisodeName::segments($target->name);
            $es = [];
            foreach ($segments as $segment) {
                $held = $files[$segment->key] ?? [];
                if (count($held) === 1 && !isset($this->chosen[$held[0]])) {
                    $es[$held[0]] = $held[0];
                }
            }
            if ($es !== [] && count($es) === count($segments) && $this->consecutiveFiles(array_values($es))) {
                foreach ($es as $e) {
                    $this->choose($e, [$t], EpisodeProof::Name->value, true, true);
                }
            }
        }
    }

    /**
     * Whether the two sides' names are of two languages: of the episodes one date alone tells, most
     * names are unlike. A name that differs then contradicts nothing.
     */
    private function namesDiffer(): bool
    {
        $alike = 0;
        $unlike = 0;
        foreach ($this->soleOnDay() as $e => $t) {
            if (!$this->fileNames[$e]->tells() || !$this->names[$t]->tells()) {
                continue;
            }
            if ($this->alike($e, $t)) {
                $alike++;
            } else {
                $unlike++;
            }
        }

        return $unlike > 2 * $alike;
    }

    /** The name with the most shared words, where it leads every other on both sides. */
    private function bySimilarName(): void
    {
        $es = array_values(array_filter(array_keys($this->files), fn(int $e): bool => !isset($this->chosen[$e]) && $this->fileNames[$e]->tells()));
        $ts = array_values(array_filter(array_keys($this->targets), fn(int $t): bool => !isset($this->holders[$t]) && $this->names[$t]->tells()));
        if ($es === [] || $ts === [] || $this->namesDiffer || count($es) * count($ts) > 250_000) {
            return;
        }
        $this->comparisons += count($es) * count($ts);
        $bestOfFile = [];
        $bestOfTarget = [];
        // A joined name shares half its words with each of its parts, so it is compared with joined names alone.
        $joinedFile = array_map(static fn(FileEpisode $file): bool => EpisodeName::segments($file->name) !== [], $this->files);
        $joined = array_map(static fn(MetadataProviderEpisode $target): bool => EpisodeName::segments($target->name) !== [], $this->targets);
        foreach ($es as $e) {
            foreach ($ts as $t) {
                if ($joinedFile[$e] !== $joined[$t]) {
                    continue;
                }
                $score = $this->fileNames[$e]->similarity($this->names[$t]);
                if ($score < 0.3) {
                    continue;
                }
                self::offer($bestOfFile, $e, $t, $score);
                self::offer($bestOfTarget, $t, $e, $score);
            }
        }
        foreach ($bestOfFile as $e => [$t, $score, $second]) {
            [$back, , $backSecond] = $bestOfTarget[$t];
            if ($back !== $e || $score < ($joined[$t] ? self::SIMILAR_JOINED : self::SIMILAR_LEAST) || $score - $second < self::SIMILAR_LEAD || $score - $backSecond < self::SIMILAR_LEAD) {
                continue;
            }
            $gap = self::gap($this->fileDays[$e], $this->days[$t]);
            if ($gap !== null && $gap > self::SIMILAR_DAYS) {
                continue;
            }
            $this->choose($e, [$t], EpisodeProof::Similar->value);
        }
    }

    /**
     * @param array<int, array{0: int, 1: float, 2: float}> $best The best candidate, its score, and the next score.
     */
    private static function offer(array &$best, int $of, int $candidate, float $score): void
    {
        [$held, $first, $second] = $best[$of] ?? [-1, 0.0, 0.0];
        if ($score > $first) {
            $best[$of] = [$candidate, $score, $first];
        } elseif ($score > $second) {
            $best[$of] = [$held, $first, $score];
        }
    }

    /** The episode a media server or another provider's id names, where nothing else did. */
    private function byIds(): void
    {
        $byId = [];
        foreach ($this->targets as $t => $target) {
            if ($target->providerId !== '') {
                $byId[$target->providerId] ??= $t;
            }
        }
        foreach ($this->files as $e => $file) {
            foreach ($this->chosen[$e] ?? [] as $t) {
                $id = $this->targets[$t]->providerId;
                if ($id !== '' && in_array($id, $file->serverIds, true)) {
                    $this->bits[$e] |= EpisodeProof::ServerId->value;
                }
                if ($id !== '' && $id === $file->convertedId) {
                    $this->bits[$e] |= EpisodeProof::ConvertedId->value;
                }
            }
            if (isset($this->chosen[$e])) {
                continue;
            }
            $converted = $byId[$file->convertedId] ?? null;
            if ($converted !== null && !isset($this->holders[$converted])) {
                $this->choose($e, [$converted], EpisodeProof::ConvertedId->value | (in_array($file->convertedId, $file->serverIds, true) ? EpisodeProof::ServerId->value : 0));
            }
        }
        $this->byServerId(true);
    }

    /**
     * The episode a media server names alone. Where nothing else of the file agrees, the server may
     * be wrong, so the episode waits until every file has had the one of its own number.
     */
    private function byServerId(bool $supported): void
    {
        $byId = [];
        foreach ($this->targets as $t => $target) {
            $byId[$target->providerId] ??= $t;
        }
        foreach ($this->files as $e => $file) {
            $named = [];
            foreach (isset($this->chosen[$e]) ? [] : $file->serverIds as $id) {
                if (isset($byId[$id])) {
                    $named[$byId[$id]] = true;
                }
            }
            $t = count($named) === 1 ? array_key_first($named) : null;
            if ($t === null || isset($this->holders[$t])) {
                continue;
            }
            $day = $this->fileDays[$e];
            if (!$supported && $this->titleRefutes($e, $t)) {
                continue;
            }
            if (!$supported || $this->ownNumber($e) === $t || ($day !== null && $this->days[$t] === $day) || (!$this->namesDiffer && $this->alike($e, $t)) || $this->stands($e, $t)) {
                $this->choose($e, [$t], EpisodeProof::ServerId->value);
            }
        }
    }

    /** The only episode of its date on each side, then the only one left of its date. */
    private function byDate(): void
    {
        foreach ($this->soleOnDay() as $e => $t) {
            if (!isset($this->chosen[$e]) && !isset($this->holders[$t])) {
                $this->choose($e, [$t], EpisodeProof::Date->value);
            }
        }
        $left = [];
        foreach ($this->fileDays as $e => $day) {
            if ($day !== null && !isset($this->chosen[$e])) {
                $left[$day]['files'][] = $e;
            }
        }
        foreach ($this->days as $t => $day) {
            if ($day !== null && isset($left[$day]) && !isset($this->holders[$t])) {
                $left[$day]['targets'][] = $t;
            }
        }
        foreach ($left as $of) {
            $es = $of['files'];
            $ts = $of['targets'] ?? [];
            if (count($es) === 1 && count($ts) === 1) {
                $this->choose($es[0], $ts, EpisodeProof::Date->value);
                continue;
            }
            $this->byOrderOnDay($es, $ts);
        }
        $this->byDayForAPerson();
    }

    /**
     * Several episodes of one day that no name tells apart: the file's own number breaks the tie,
     * and as many on each side pair in order.
     *
     * @param list<int> $es
     * @param list<int> $ts
     */
    private function byOrderOnDay(array $es, array $ts): void
    {
        if ($es === [] || $ts === [] || !$this->oneSeason($es, $ts)) {
            return;
        }
        $pairs = [];
        foreach ($es as $e) {
            $own = $this->ownNumber($e);
            if ($own === null || !in_array($own, $ts, true)) {
                $pairs = [];
                break;
            }
            $pairs[$e] = $own;
        }
        if ($pairs === []) {
            if (count($es) !== count($ts)) {
                return;
            }
            usort($es, fn(int $a, int $b): int => $this->files[$a]->number <=> $this->files[$b]->number);
            usort($ts, fn(int $a, int $b): int => $this->targets[$a]->episodeNumber <=> $this->targets[$b]->episodeNumber);
            $pairs = array_combine($es, $ts);
        }
        foreach ($pairs as $e => $t) {
            if (!$this->namesDiffer && $this->fileNames[$e]->tells() && $this->names[$t]->tells()) {
                return;
            }
        }
        foreach ($pairs as $e => $t) {
            $this->choose($e, [$t], EpisodeProof::Date->value, !isset($this->sharedDay[$e]));
        }
    }

    /**
     * Each file named by an air date several episodes share that no name and no pairing gave an
     * episode is offered the one of that day it stands on, else the first of that day no other file
     * holds, for a person to choose.
     */
    private function byDayForAPerson(): void
    {
        foreach (array_keys($this->sharedDay) as $e) {
            if (isset($this->chosen[$e])) {
                continue;
            }
            $file = $this->files[$e];
            $own = $this->byNumber[$file->seasonNumber . ':' . $file->number] ?? null;
            $free = array_values(array_filter($this->onDay[$this->fileDays[$e] ?? -1] ?? [], fn(int $t): bool => !isset($this->holders[$t])));
            $t = $own !== null && in_array($own, $free, true) ? $own : $free[0] ?? null;
            if ($t !== null) {
                $this->choose($e, [$t], EpisodeProof::Date->value, false);
            }
        }
    }

    /**
     * Whether the entries are of one numbered season, and the targets of one.
     *
     * @param list<int> $es
     * @param list<int> $ts
     */
    private function oneSeason(array $es, array $ts): bool
    {
        $files = array_unique(array_map(fn(int $e): int => $this->files[$e]->seasonNumber ?? 0, $es));
        $targets = array_unique(array_map(fn(int $t): int => $this->targets[$t]->seasonNumber, $ts));

        return count($files) === 1 && count($targets) === 1 && reset($files) >= 1 && reset($targets) >= 1;
    }

    /**
     * Each entry and the target that are alone on their day on both sides, a day's difference
     * allowed for a time zone where no other episode is as near.
     *
     * @return array<int, int>
     */
    private function soleOnDay(): array
    {
        if ($this->sole !== null) {
            return $this->sole;
        }
        $files = [];
        foreach ($this->fileDays as $e => $day) {
            if ($day !== null) {
                $files[$day][] = $e;
            }
        }
        $targets = [];
        foreach ($this->days as $t => $day) {
            if ($day !== null) {
                $targets[$day][] = $t;
            }
        }
        $pairs = [];
        foreach ($files as $day => $es) {
            if (count($es) !== 1) {
                continue;
            }
            $same = $targets[$day] ?? [];
            if (count($same) === 1) {
                $pairs[$es[0]] = $same[0];
                continue;
            }
            if ($same !== [] || isset($files[$day - 1]) || isset($files[$day + 1])) {
                continue;
            }
            $near = [...$targets[$day - 1] ?? [], ...$targets[$day + 1] ?? []];
            if (count($near) === 1) {
                $nearDay = (int) $this->days[$near[0]];
                if (!isset($files[$nearDay]) && !isset($files[2 * $nearDay - $day])) {
                    $pairs[$es[0]] = $near[0];
                }
            }
        }

        return $this->sole = $pairs;
    }

    /** The episode that stands where the matched neighbors leave room for this one. */
    private function byPlace(): void
    {
        foreach ($this->files as $e => $file) {
            if (isset($this->chosen[$e]) || $file->seasonNumber === null || $file->seasonNumber < 1) {
                continue;
            }
            [$before, $after] = $this->neighbors($e);
            if ($before === null || $after === null) {
                continue;
            }
            $place = $this->places[$before['target']] + $file->number - $this->files[$before['entry']]->number;
            if ($place !== $this->places[$after['target']] - ($this->files[$after['entry']]->number - $file->number)) {
                continue;
            }
            $t = $this->atPlace[$place] ?? null;
            if ($t !== null && !isset($this->holders[$t]) && !$this->titleRefutes($e, $t)) {
                $this->choose($e, [$t], EpisodeProof::Place->value);
            }
        }
    }

    /**
     * Doubts a match that a date alone chose where the dates may run a day or a week apart on the
     * two sides. Such a run steps off the order at its ends, so the match has to stand as far off
     * as the nearest entry a name or an id matched, and a season without one has to keep a single
     * step from its first episode on. A doubted entry goes back to the episode of its own number
     * where that one is of about the same date, for a person to judge.
     */
    private function doubtShiftedDates(): void
    {
        $seasons = [];
        $starts = [];
        foreach ($this->files as $e => $file) {
            if ($file->seasonNumber === null || $file->seasonNumber < 1) {
                continue;
            }
            $starts[$file->seasonNumber] = min($starts[$file->seasonNumber] ?? PHP_INT_MAX, $file->number);
            $targets = $this->chosen[$e] ?? [];
            if ($targets !== [] && isset($this->places[$targets[0]])) {
                $seasons[$file->seasonNumber][$file->number] = $e;
            }
        }
        $doubted = [];
        foreach ($seasons as $seasonNumber => $season) {
            ksort($season);
            $anchors = [];
            $dated = [];
            foreach ($season as $number => $e) {
                $step = $this->places[$this->chosen[$e][0]] - $number;
                if ((($this->bits[$e] ?? 0) & self::STRONG) !== 0) {
                    $anchors[$number] = $step;
                } elseif ((($this->bits[$e] ?? 0) & (EpisodeProof::Date->value | EpisodeProof::Place->value)) !== 0) {
                    $dated[$number] = $step;
                }
            }
            $anchorNumbers = array_keys($anchors);
            $steps = array_unique($dated);
            $clean = count($steps) === 1 && array_key_first($season) === $starts[$seasonNumber] && $this->startsClean($season, (int) reset($steps));
            foreach ($dated as $number => $step) {
                $e = $season[$number];
                // The number breaks the tie between the two runs.
                if ($this->ownNumber($e) === $this->chosen[$e][0]) {
                    continue;
                }
                $near = $this->nearestSteps($anchors, $anchorNumbers, $number);
                if (($near === [] ? !$clean : !in_array($step, $near, true)) || $this->ownNumberIsNear($e)) {
                    $doubted[] = $e;
                }
            }
        }
        $released = [];
        foreach ($doubted as $e) {
            $this->unsure[$e] = true;
            if ($this->ownNumberIsNear($e)) {
                $released[$e] = [$this->chosen[$e], $this->bits[$e]];
                foreach ($this->chosen[$e] as $t) {
                    $this->holders[$t] = array_values(array_diff($this->holders[$t], [$e]));
                    if ($this->holders[$t] === []) {
                        unset($this->holders[$t]);
                    }
                }
                unset($this->chosen[$e], $this->bits[$e]);
            }
        }
        foreach (array_keys($released) as $e) {
            $own = $this->ownNumber($e);
            if ($own !== null && !isset($this->holders[$own])) {
                $this->choose($e, [$own], 0, false);
            }
        }
        foreach ($released as $e => [$ts, $bits]) {
            $this->choose($e, $ts, $bits, false);
        }
    }

    /** Whether the episode of the file's own number is of about the file's date and no name holds it. */
    private function ownNumberIsNear(int $e): bool
    {
        $own = $this->ownNumber($e);
        if ($own === null || in_array($own, $this->chosen[$e] ?? [], true)) {
            return false;
        }
        $gap = self::gap($this->fileDays[$e], $this->days[$own]);

        return $gap !== null && $gap <= self::SHIFT_DAYS && !$this->heldByName($own);
    }

    /**
     * Whether no free episode of about the same date stands before the season's first.
     *
     * @param non-empty-array<int, int> $season Number to entry, sorted.
     */
    private function startsClean(array $season, int $step): bool
    {
        $number = array_key_first($season);
        $first = $this->atPlace[$number + $step] ?? null;
        $before = $this->atPlace[$number + $step - 1] ?? null;
        if ($first === null || $before === null || isset($this->holders[$before])) {
            return true;
        }
        $gap = self::gap($this->days[$first], $this->days[$before]);

        return $gap !== null && $gap > self::SHIFT_DAYS;
    }

    /**
     * The steps of the nearest anchors below and above a number, the one below at the number itself
     * when an anchor stands there. A season can hold thousands of anchors, so they are searched and
     * not read in turn.
     *
     * @param array<int, int> $anchors Number to step.
     * @param list<int> $numbers The anchors' numbers, sorted.
     * @return list<int>
     */
    private function nearestSteps(array $anchors, array $numbers, int $number): array
    {
        $low = 0;
        $high = count($numbers);
        while ($low < $high) {
            $this->comparisons++;
            $middle = intdiv($low + $high, 2);
            if ($numbers[$middle] <= $number) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $below = $low > 0 ? $anchors[$numbers[$low - 1]] : null;
        if ($low === count($numbers)) {
            return $below === null ? [] : [$below];
        }
        $above = $anchors[$numbers[$low]];

        return $below === null ? [$above] : [$below, $above];
    }

    /**
     * The episode of the file's own number, where it is free. It is a candidate and no proof, and
     * it is off where the nearest entries a name or an id matched stand elsewhere. In an order that
     * lacks a number the files have, it is off too where no such entry is near, because the order
     * may number other episodes alike.
     */
    private function byOwnNumber(): void
    {
        $fits = $this->numbersFit();
        $anchors = [];
        foreach ($this->files as $e => $file) {
            $t = $this->chosen[$e][0] ?? null;
            if ($t !== null && isset($this->places[$t]) && (($this->bits[$e] ?? 0) & self::STRONG) !== 0) {
                $anchors[$file->seasonNumber ?? 0][$file->number] = $this->places[$t] - $file->number;
            }
        }
        $anchorNumbers = [];
        foreach ($anchors as $season => $steps) {
            ksort($steps);
            $anchorNumbers[$season] = array_keys($steps);
        }
        foreach ($this->files as $e => $file) {
            $t = isset($this->chosen[$e]) ? null : $this->ownNumber($e);
            if ($t === null || isset($this->holders[$t]) || $this->titleRefutes($e, $t)) {
                continue;
            }
            $this->choose($e, [$t], 0);
            $season = $file->seasonNumber ?? 0;
            $near = isset($this->places[$t]) ? $this->nearestSteps($anchors[$season] ?? [], $anchorNumbers[$season] ?? [], $file->number) : [];
            if ($near === [] ? !$fits : !in_array($this->places[$t] - $file->number, $near, true)) {
                $this->off[$e] = true;
            }
        }
    }

    private function verdict(int $e, bool $numbersFit): EpisodeMatch
    {
        $ts = $this->chosen[$e] ?? [];
        if ($ts === []) {
            return new EpisodeMatch(EpisodeMatchState::None);
        }
        $first = $ts[0];
        $mask = $this->bits[$e] ?? 0;
        if (isset($this->placed[$e])) {
            return $this->placedVerdict($e, $first, $mask);
        }
        $name = EpisodeProof::Name->value | EpisodeProof::Similar->value;
        $day = $this->fileDays[$e];
        $gap = self::gap($day, $this->days[$first]);
        if ($day !== null && array_any($ts, fn(int $t): bool => $this->days[$t] === $day)) {
            // A date several episodes share agrees with a name or an id, and tells nothing on its own.
            if (($mask & (self::STRONG | EpisodeProof::Date->value)) !== 0 || ($this->soleOnDay()[$e] ?? null) === $first) {
                $mask |= EpisodeProof::Date->value;
            }
        } elseif (($mask & EpisodeProof::Name->value) !== 0 && $gap === 1) {
            $mask |= EpisodeProof::Date->value;
        }
        if (count($ts) === 1 && ($mask & $name) === 0 && !$this->namesDiffer && $this->alike($e, $first)) {
            $mask |= EpisodeProof::Similar->value;
        }
        if ($this->stands($e, $first)) {
            $mask |= EpisodeProof::Place->value;
        }
        if (count($ts) === 1 && count($this->holders[$first] ?? []) === 1 && $this->runsAlike($e, $first)) {
            $mask |= EpisodeProof::Runtime->value;
        }
        $own = $this->ownNumber($e);
        if ($own !== null && in_array($own, $ts, true)) {
            $mask |= EpisodeProof::Number->value;
        }
        if (isset($this->off[$e]) || $this->contradicted($e, $first, $mask, $gap)) {
            $mask |= EpisodeProof::Conflict->value;
        }
        if (($mask & $name) !== 0 ? ($mask & EpisodeProof::Date->value) === 0 && $this->dateNamesAnother($e, $ts) : $this->nameNamesAnother($e)) {
            $this->unsure[$e] = true;
        }
        if (($mask & ($name | EpisodeProof::ConvertedId->value)) === 0 && ($this->namesUnlike($e, $first) || $this->otherNumber($e, $first))) {
            $this->unsure[$e] = true;
        }
        // A server's id counts only where a name or a date agrees.
        if (($mask & ($name | EpisodeProof::Date->value)) === 0 && ($mask & EpisodeProof::ServerId->value) !== 0) {
            $this->unsure[$e] = true;
        }
        $ids = [];
        foreach ($ts as $t) {
            if ($this->targets[$t]->providerId !== '') {
                $ids[] = $this->targets[$t]->providerId;
            }
        }
        if ($ids === []) {
            return new EpisodeMatch(EpisodeMatchState::None);
        }
        // Dates that differ speak against a name, and so does a server that shows another episode.
        $named = isset($this->named[$e]) && ($gap === null || $gap <= self::CONFLICT_DAYS) && $this->noServerElsewhere($e, $ts);
        $identified = ($mask & ($name | EpisodeProof::Date->value | EpisodeProof::ConvertedId->value)) !== 0;
        // A file named by an air date alone holds the one episode of that date, as a file named S01E02 holds the episode of its number.
        $dated = count($ts) === 1 && $day !== null && $this->days[$first] === $day && !isset($this->sharedDay[$e]) && self::dateOfName($this->files[$e]) !== null;
        $sure = ($named || $dated || (EpisodeProof::agreeing($mask) >= 2 && $identified)) && !isset($this->unsure[$e]) && !EpisodeProof::Conflict->in($mask);
        $numbered = $numbersFit && !$this->comparableWith($e, $first) && EpisodeProof::Number->in($mask) && !EpisodeProof::Conflict->in($mask) && $this->noServerElsewhere($e, $ts);

        // A file whose own name and Sonarr's name name different episodes waits for a person, see {@see overrule()}.
        return new EpisodeMatch(($sure || $numbered) && !isset($this->disputed[$e]) ? EpisodeMatchState::Sure : EpisodeMatchState::Review, $ids, $mask | (isset($this->overruled[$e]) ? EpisodeProof::SonarrDiffers->value : 0));
    }

    /**
     * The match of a file Sonarr lists on the episode, or on the episode the provider links to it,
     * which is sure whatever else says, with the
     * proofs that agree beside Sonarr's: its name and date as Sonarr gives them, the place, the
     * runtime, a server's ID, and the number. Nothing refutes it, because the import in Sonarr is
     * the check of which episode a file holds.
     */
    private function placedVerdict(int $e, int $t, int $mask): EpisodeMatch
    {
        $day = $this->fileDays[$e];
        if ($day !== null && $this->days[$t] === $day) {
            $mask |= EpisodeProof::Date->value;
        }
        if ($this->fileNames[$e]->tells() && $this->names[$t]->tells()) {
            if ($this->fileNames[$e]->key === $this->names[$t]->key) {
                $mask |= EpisodeProof::Name->value;
            } elseif ($this->alike($e, $t)) {
                $mask |= EpisodeProof::Similar->value;
            }
        }
        if ($this->stands($e, $t)) {
            $mask |= EpisodeProof::Place->value;
        }
        if (count($this->holders[$t] ?? []) === 1 && $this->runsAlike($e, $t)) {
            $mask |= EpisodeProof::Runtime->value;
        }
        if (in_array($this->targets[$t]->providerId, $this->files[$e]->serverIds, true)) {
            $mask |= EpisodeProof::ServerId->value;
        }
        if ($this->ownNumber($e) === $t) {
            $mask |= EpisodeProof::Number->value;
        }
        $id = $this->targets[$t]->providerId;

        return $id === '' ? new EpisodeMatch(EpisodeMatchState::None) : new EpisodeMatch(EpisodeMatchState::Sure, [$id], $mask);
    }

    /**
     * Whether the evidence says the candidate is another episode: names of one language that are
     * unlike on dates that differ, dates far apart with no name in common, names of one form with
     * other numbers where no date agrees, or the unlike name of a special where no date can be compared.
     */
    private function contradicted(int $e, int $t, int $mask, ?int $gap): bool
    {
        if (($mask & self::STRONG) !== 0) {
            return false;
        }
        if ($this->otherNumber($e, $t)) {
            return $gap === null || $gap > self::CONFLICT_DAYS;
        }

        if ($gap === null) {
            return $this->specialNamedOtherwise($e, $t);
        }

        return ($gap > self::CONFLICT_DAYS && $this->namesUnlike($e, $t)) || $gap > self::FAR_DAYS;
    }

    /**
     * Whether a special that only its number put on the episode is named unlike it, in a series
     * whose names the two sides write alike. Two sources number the specials of a series each in
     * their own way, so a special's number says less than its name, while a name alone may be
     * another language's where no file of the series found its episode by a name.
     */
    private function specialNamedOtherwise(int $e, int $t): bool
    {
        if (($this->files[$e]->seasonNumber ?? 0) !== 0 || !$this->namesUnlike($e, $t)) {
            return false;
        }
        if ($this->namedEntries === null) {
            $this->namedEntries = 0;
            foreach ($this->bits as $bits) {
                $this->comparisons++;
                $this->namedEntries += ($bits & (EpisodeProof::Name->value | EpisodeProof::Similar->value)) !== 0 ? 1 : 0;
            }
        }

        return $this->namedEntries >= self::NAMED_LEAST;
    }

    /** Whether the two names are one form with other numbers, so each names another episode. */
    private function otherNumber(int $e, int $t): bool
    {
        return !$this->namesDiffer && $this->fileNames[$e]->otherNumberThan($this->names[$t]);
    }

    /** Whether the two names are of one language, each tells its episode, and they share too little. */
    private function namesUnlike(int $e, int $t): bool
    {
        return !$this->namesDiffer && $this->fileNames[$e]->tells() && $this->names[$t]->tells()
            && $this->fileNames[$e]->similarity($this->names[$t]) < self::UNLIKE;
    }

    /** Whether a name or another provider's id gave the episode to an entry. */
    private function heldByName(int $t): bool
    {
        return array_any($this->holders[$t] ?? [], fn(int $e): bool => (($this->bits[$e] ?? 0) & self::STRONG) !== 0);
    }

    /**
     * Whether a free episode has the file's date while the one its name found has another.
     *
     * @param list<int> $ts
     */
    private function dateNamesAnother(int $e, array $ts): bool
    {
        $day = $this->fileDays[$e];
        if ($day === null) {
            return false;
        }
        foreach ($ts as $t) {
            $gap = self::gap($day, $this->days[$t]);
            if ($gap === null || $gap <= 1) {
                return false;
            }
        }
        foreach ([$day - 1, $day, $day + 1] as $near) {
            foreach ($this->onDay[$near] ?? [] as $t) {
                $this->comparisons++;
                if (!isset($this->holders[$t])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether another of the provider's episodes has the file's name, though its candidate has not. */
    private function nameNamesAnother(int $e): bool
    {
        $this->byKey ??= $this->groupByKey($this->names);

        return $this->fileNames[$e]->tells() && isset($this->byKey[$this->fileNames[$e]->key]);
    }

    /**
     * Whether no media server matched the file to another of the provider's episodes.
     *
     * @param list<int> $ts
     */
    private function noServerElsewhere(int $e, array $ts): bool
    {
        $ids = array_map(fn(int $t): string => $this->targets[$t]->providerId, $ts);

        return array_all($this->files[$e]->serverIds, static fn(string $id): bool => in_array($id, $ids, true));
    }

    /**
     * Whether the candidate stands as far from the nearest matched neighbor on each side as the
     * file does. An end of a season with no neighbor asks the other side alone.
     */
    private function stands(int $e, int $t): bool
    {
        $file = $this->files[$e];
        if ($file->seasonNumber === null || $file->seasonNumber < 1 || !isset($this->places[$t])) {
            return false;
        }
        [$before, $after] = $this->neighbors($e);
        if ($before === null && $after === null) {
            return false;
        }
        foreach ([$before, $after] as $neighbor) {
            if ($neighbor !== null
                && $this->places[$t] - $this->places[$neighbor['target']] !== $file->number - $this->files[$neighbor['entry']]->number) {
                return false;
            }
        }
        if ($before === null) {
            return $after !== null && $after['distance'] === 1;
        }

        return $after !== null || $before['distance'] === 1;
    }

    /**
     * The nearest entries of the same season, before and after, whose candidate rests on evidence
     * of its own and stands in a numbered season.
     *
     * @return array{0: array{entry: int, target: int, distance: int}|null, 1: array{entry: int, target: int, distance: int}|null}
     */
    private function neighbors(int $e): array
    {
        $this->seasons ??= $this->seasons();
        $season = $this->seasons[(int) $this->files[$e]->seasonNumber] ?? [];
        $number = $this->files[$e]->number;
        $found = [null, null];
        foreach ([-1, 1] as $side => $step) {
            for ($distance = 1; $distance <= 12; $distance++) {
                $other = $season[$number + $step * $distance] ?? null;
                if ($other === null || $other === $e) {
                    continue;
                }
                $targets = $this->chosen[$other] ?? [];
                $anchor = self::STRONG | EpisodeProof::Date->value;
                if (count($targets) === 1 && isset($this->places[$targets[0]]) && (($this->bits[$other] ?? 0) & $anchor) !== 0 && count($this->holders[$targets[0]] ?? []) === 1) {
                    $found[$side] = ['entry' => $other, 'target' => $targets[0], 'distance' => $distance];
                    break;
                }
            }
        }

        return $found;
    }

    /** @return array<int, array<int, int>> */
    private function seasons(): array
    {
        $seasons = [];
        foreach ($this->files as $e => $file) {
            if ($file->seasonNumber !== null) {
                $seasons[$file->seasonNumber][$file->number] ??= $e;
            }
        }

        return $seasons;
    }

    private function runsAlike(int $e, int $t): bool
    {
        $seconds = $this->files[$e]->seconds;
        $own = $this->targets[$t]->durationSeconds;
        if ($seconds === null || $own === null || $seconds <= 0 || !EpisodeRuntimes::same($seconds, $own)) {
            return false;
        }
        $this->runtimes ??= new EpisodeRuntimes(array_map(static fn(MetadataProviderEpisode $target): ?float => $target->durationSeconds, $this->targets));
        $timed = $this->runtimes->timed();

        return $timed >= 5 && $this->runtimes->alike($seconds) <= self::RUNTIME_SHARE * $timed;
    }

    /** @param list<int> $es Whether the target runs about as long as all the files together. */
    private function runsAsLongAs(int $t, array $es): bool
    {
        $target = $this->targets[$t]->durationSeconds;
        $total = 0.0;
        foreach ($es as $e) {
            $total += (float) $this->files[$e]->seconds;
        }

        return $target !== null && $total > 0 && abs($target - $total) <= 0.25 * $total;
    }

    /** @param list<int> $ts Whether the file runs about as long as all the targets together. */
    private function fileHoldsAll(int $e, array $ts): bool
    {
        $seconds = $this->files[$e]->seconds;
        $total = 0.0;
        foreach ($ts as $t) {
            $total += (float) $this->targets[$t]->durationSeconds;
        }

        return $seconds !== null && $total > 0 && abs($seconds - $total) <= 0.25 * $total;
    }

    /** @param list<int> $es */
    private function oneItem(array $es): bool
    {
        $shared = null;
        foreach ($es as $e) {
            $items = $this->files[$e]->itemIds;
            $shared = $shared === null ? $items : array_values(array_intersect($shared, $items));
        }

        return $shared !== null && $shared !== [];
    }

    /** @param non-empty-list<int> $es */
    private function consecutiveFiles(array $es): bool
    {
        $numbers = array_map(fn(int $e): int => $this->files[$e]->number, $es);
        $seasons = array_unique(array_map(fn(int $e): int => $this->files[$e]->seasonNumber ?? -1, $es));

        return count($seasons) === 1 && max($numbers) - min($numbers) === count($es) - 1;
    }

    /** @param non-empty-list<int> $ts */
    private function consecutiveTargets(array $ts): bool
    {
        $numbers = array_map(fn(int $t): int => $this->targets[$t]->episodeNumber, $ts);
        $seasons = array_unique(array_map(fn(int $t): int => $this->targets[$t]->seasonNumber, $ts));

        return count($seasons) === 1 && max($numbers) - min($numbers) === count($ts) - 1;
    }

    private function alike(int $e, int $t): bool
    {
        $file = $this->fileNames[$e];
        $target = $this->names[$t];

        return $file->tells() && $target->tells() && ($file->key === $target->key || $file->similarity($target) >= self::ALIKE);
    }

    private static function numberOf(MetadataProviderEpisode $episode, bool $absolute): int|string|null
    {
        return $absolute ? $episode->absoluteNumber : $episode->seasonNumber . ':' . $episode->episodeNumber;
    }

    private function ownNumber(int $e): ?int
    {
        return $this->atNumberOf($this->files[$e]);
    }

    /**
     * The target the file's own number names in this order, or null where the order lists none there. A
     * file Sonarr has on another episode than its name numbers has no number of its own, because the
     * number in its name is not its episode's in any order, and neither has a file named by an air date
     * that several episodes share, because its number is that of the one of them it was put on.
     */
    private function atNumberOf(FileEpisode $file): ?int
    {
        if ($file->sonarrNumber !== null || $this->onSharedDay($file)) {
            return null;
        }
        $number = $this->absolute ? $file->absoluteNumber : ($file->seasonNumber === null ? null : $file->seasonNumber . ':' . $file->number);

        return $number === null ? null : $this->byNumber[$number] ?? null;
    }

    /** @param list<int> $ts */
    private function choose(int $e, array $ts, int $bits, bool $certain = true, bool $joined = false): void
    {
        if (isset($this->chosen[$e])) {
            return;
        }
        if (!$joined && array_any($ts, fn(int $t): bool => isset($this->holders[$t]))) {
            return;
        }
        $this->chosen[$e] = $ts;
        $this->bits[$e] = $bits;
        if (!$certain) {
            $this->unsure[$e] = true;
        }
        foreach ($ts as $t) {
            $this->holders[$t][] = $e;
        }
    }

    /**
     * @param list<EpisodeName> $names
     * @return array<string, list<int>>
     */
    private function groupByKey(array $names): array
    {
        $groups = [];
        foreach ($names as $index => $name) {
            if (!$name->generic && $name->key !== '') {
                $groups[$name->key][] = $index;
            }
        }

        return $groups;
    }

    /**
     * @param list<EpisodeName> $names
     * @param array<int, mixed> $taken
     * @return array<string, list<int>>
     */
    private function groupByBase(array $names, array $taken): array
    {
        $groups = [];
        foreach ($names as $index => $name) {
            if ($name->tells() && $name->baseKey !== '' && !isset($taken[$index])) {
                $groups[$name->baseKey][] = $index;
            }
        }

        return $groups;
    }

    /**
     * Reads the names. A form that several share but for a number counts with a date alone, and
     * the series' own name with a number says nothing.
     *
     * @param list<string> $texts
     * @param list<string> $seriesNames
     * @return list<EpisodeName>
     */
    private static function names(array $texts, array $seriesNames): array
    {
        $names = array_map(EpisodeName::read(...), $texts);
        $forms = [];
        foreach ($names as $name) {
            if ($name->skeleton !== '' && $name->part === null) {
                $forms[$name->skeleton] = ($forms[$name->skeleton] ?? 0) + 1;
            }
        }
        $series = [];
        foreach ($seriesNames as $text) {
            $series[EpisodeName::read($text)->baseKey] = true;
        }

        return array_map(static function (EpisodeName $name) use ($forms, $series): EpisodeName {
            $numbered = $name->skeleton !== '' && $name->part === null && ($forms[$name->skeleton] ?? 0) >= self::NUMBERED_LEAST;

            if ($name->skeleton !== '' && isset($series[preg_replace('/\d+/', '', $name->baseKey) ?? ''])) {
                return $name->asGeneric();
            }

            return $numbered ? $name->asNumbered() : $name;
        }, $names);
    }

    private static function gap(?int $a, ?int $b): ?int
    {
        return $a === null || $b === null ? null : abs($a - $b);
    }

    private static function day(?string $date): ?int
    {
        if ($date === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $found) !== 1 || (int) $found[1] < 1900) {
            return null;
        }

        return (int) floor(gmmktime(0, 0, 0, (int) $found[2], (int) $found[3], (int) $found[1]) / 86400);
    }
}
