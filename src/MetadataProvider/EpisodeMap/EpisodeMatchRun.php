<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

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
     * @param list<FileEpisode> $files
     * @param list<MetadataProviderEpisode> $listed
     * @param list<string> $seriesNames
     * @param array<int, list<string>> $answers A person's answers, entry id to the provider's ids, none for not on it.
     */
    public function __construct(
        array $files,
        array $listed,
        array $seriesNames,
        private readonly bool $absolute,
        private readonly array $answers = [],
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
        [$this->files, $this->overruled] = $this->overrule(array_values($files), $seriesNames);
        $this->fileNames = self::names(array_map(static fn(FileEpisode $file): string => $file->name, $this->files), $seriesNames);
        $this->fileDays = array_map(static fn(FileEpisode $file): ?int => self::day($file->date), $this->files);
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

    /** A person's answers, which take their episodes before anything else does. */
    private function byAnswer(): void
    {
        $byId = [];
        foreach ($this->targets as $t => $target) {
            $byId[$target->providerId] ??= $t;
        }
        foreach ($this->files as $e => $file) {
            $ids = $this->answers[$file->entryId] ?? null;
            if ($ids !== null) {
                $this->choose($e, array_values(array_filter(array_map(static fn(string $id): ?int => $byId[$id] ?? null, $ids), is_int(...))), EpisodeProof::ConvertedId->value, true, true);
            }
        }
    }

    private function answer(int $e): ?EpisodeMatch
    {
        $ids = $this->answers[$this->files[$e]->entryId] ?? null;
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
            }
        }
    }

    /** The one target whose name the words of the file name hold, the longest when one holds another. */
    private function nameInFile(int $e): ?int
    {
        $file = $this->files[$e];
        if ($file->name !== '' || $file->fileName === '') {
            return null;
        }
        if (array_key_exists($e, $this->inFile)) {
            return $this->inFile[$e];
        }

        return $this->inFile[$e] = $this->phraseIn($file->fileName);
    }

    /** The one target whose name the words of a file name after its number hold, the longest when one holds another. */
    private function phraseIn(string $fileName): ?int
    {
        $tail = self::withoutRelease(preg_split('/s\d{1,4}e\d{1,4}(?:[-e]+\d{1,4})*/i', $fileName, 2)[1] ?? '');

        return $this->phrases()->longestIn(EpisodeName::words($tail));
    }

    /**
     * The files with Sonarr's name and date set aside where the file's own name names another episode
     * than Sonarr's, and the entries that happened to.
     *
     * Sonarr puts a file on the episode of its number in its own order, so a show kept in another order,
     * as a DVD order, has Sonarr's name and date of another episode on most files. The file's name is
     * the person's, and a media server that matched the file in the order the person set agrees with it.
     * So where the file's name names one of the provider's episodes, no server names another, and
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
     * @param list<FileEpisode> $files
     * @param list<string> $seriesNames
     * @return array{0: list<FileEpisode>, 1: array<int, true>}
     */
    private function overrule(array $files, array $seriesNames): array
    {
        if ($this->targets === []) {
            return [$files, []];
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
        /** @var array<int, true> $agreed The targets a file's own name and Sonarr both name. */
        $agreed = [];
        foreach ($files as $e => $file) {
            if ($file->name === '' || $file->fileName === '') {
                continue;
            }
            $named = $this->phraseIn($file->fileName);
            if ($named === null) {
                continue;
            }
            $manager = $managerNames[$e]->generic ? [] : $byName[$managerNames[$e]->key] ?? [];
            if ($manager === []) {
                $day = self::day($file->date);
                $manager = $day === null ? [] : $this->onDay[$day] ?? [];
                $this->comparisons += count($manager);
            }
            if ($manager === [$named]) {
                $agreed[$named] = true;
                continue;
            }
            $served = array_values(array_unique(array_filter(array_map(static fn(string $id): ?int => $byId[$id] ?? null, $file->serverIds), is_int(...))));
            if (count($manager) !== 1 || ($served !== [] && $served !== [$named])) {
                continue;
            }
            if (self::ownName($file->fileName)->similarity($this->names[$manager[0]]) < self::SIMILAR_LEAST) {
                $differing[$e] = $named;
            }
        }
        $overruled = [];
        foreach ($differing as $e => $named) {
            if (!isset($agreed[$named])) {
                $overruled[$e] = true;
                $files[$e] = $files[$e]->withoutManager();
            }
        }

        return [array_values($files), $overruled];
    }

    /** The name a file's own name gives its episode: the words after its number, without the release and the extension. */
    private static function ownName(string $fileName): EpisodeName
    {
        $tail = self::withoutRelease(preg_split('/s\d{1,4}e\d{1,4}(?:[-e]+\d{1,4})*/i', $fileName, 2)[1] ?? '');

        return EpisodeName::read(preg_replace('/\.\w{2,4}$/', '', rtrim($tail)) ?? $tail);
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
            $this->choose($e, [$t], EpisodeProof::Date->value);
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
            if ($t !== null && !isset($this->holders[$t])) {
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
            if ($t === null || isset($this->holders[$t])) {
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
        $sure = ($named || (EpisodeProof::agreeing($mask) >= 2 && $identified)) && !isset($this->unsure[$e]) && !EpisodeProof::Conflict->in($mask);
        $numbered = $numbersFit && !$this->comparableWith($e, $first) && EpisodeProof::Number->in($mask) && !EpisodeProof::Conflict->in($mask) && $this->noServerElsewhere($e, $ts);

        return new EpisodeMatch($sure || $numbered ? EpisodeMatchState::Sure : EpisodeMatchState::Review, $ids, $mask | (isset($this->overruled[$e]) ? EpisodeProof::SonarrDiffers->value : 0));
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
        $file = $this->files[$e];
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
