<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Tasks\Batch\Models\ReportUnit;

/**
 * Display words for a task's result sentence and its results view. The engine counters stay
 * `evaluated`, `changed` and `matched`, and this is how {@see \App\Web\Presenters\TaskResultPresenter}
 * translates them for the reader, as "3 files copied" rather than "3 files modified".
 *
 * An empty declaration resolves to the profile default: Mutation to `modified`, Metadata to
 * `updated`, Finder to `found`, and `processed` for the examined-but-not-accomplished half
 * on every profile except Finder, which reads `checked`.
 *
 * A Finder task names its rows with three result words instead of a change verb. `match` is
 * a file the task found, `related` a file the task recorded as context, and `notMatch` a file
 * it checked and passed. Each is a cell label in sentence case, and the match word also reads
 * inside "12 untracked of 3,600 checked", so its change verb is the match word in lowercase.
 * A Finder task never declares `changeVerb`, and `TaskResultWordsContractTest` holds that.
 *
 * `none` is how a run that found nothing reads mid-sentence, "none untracked" unless the finder
 * declares its own words, as "No skips" for a match word that is a noun. Such a finder also
 * declares the singular and plural it counts in, `noun` and `nouns`, so its count reads "1 skip"
 * and "3 skips", because the match word is a label and "1 Skips" or "3 long track" is not English.
 */
final readonly class TaskResultWording
{
    public const string DEFAULT_PROCESSED = 'processed';
    public const string DEFAULT_FINDER_PROCESSED = 'checked';
    public const string DEFAULT_MUTATION_CHANGE = 'modified';
    public const string DEFAULT_METADATA_CHANGE = 'updated';
    public const string DEFAULT_MATCH = 'Found';
    public const string DEFAULT_RELATED = 'Related';
    public const string DEFAULT_NOT_MATCH = 'Not a match';

    /** The keys of the `resultWords` declaration on `#[Task]`. */
    public const string WORD_MATCH = 'match';
    public const string WORD_RELATED = 'related';
    public const string WORD_NOT_MATCH = 'not_match';

    /**
     * How a run that found nothing reads, which a finder declares when its match word is a noun,
     * because "None skips" is not English where "None untracked" is.
     */
    public const string WORD_NONE = 'none';

    /**
     * The singular a task counts in. A task that reports by season or title names its unit in it,
     * such as "title folder" or ".plexmatch file", so a run reads "2 title folders renamed" rather
     * than counting every file it read, and a finder whose match word is a noun counts what it
     * found in it, such as "skip". Any profile may declare it.
     */
    public const string WORD_NOUN = 'noun';

    /**
     * The plural of `noun`, such as "title folders", which a task that declares a noun declares
     * too, because no rule makes "series" or "matches" from its singular.
     */
    public const string WORD_NOUNS = 'nouns';

    /**
     * The noun of a task that counts title folders. Its run's sentence gives how many title folders
     * the run looked at beside the ones it changed, as {@see partOfWhole()} says.
     */
    public const string TITLE_FOLDER = 'title folder';

    /**
     * What one row of a run that reports by file stands for when it is no file, such as "folder"
     * for a task that removes folders, so the task monitor counts "3 of 3 folders" and offers Run
     * for Real on 2 Folders. A task whose rows are files declares none. It is apart from `noun`,
     * because a task that reports by season or title names its unit in `noun` while the same
     * words count the files of its units as files.
     */
    public const string WORD_ROW = 'row';

    /** The plural of `row`, such as "folders", which a task that declares a row declares too. */
    public const string WORD_ROWS = 'rows';

    /**
     * What happened to a row the run counts as blocked, in words a person understands, such as
     * "not locked" or "not rescanned", which the closing line and the Task Dashboard use in
     * place of "blocked". Any profile may declare it.
     */
    public const string WORD_BLOCKED = 'blocked';

    /** Every key a task may declare in `resultWords`, which a stored run and a definition array carry back. */
    public const array DECLARED_KEYS = [self::WORD_MATCH, self::WORD_RELATED, self::WORD_NOT_MATCH, self::WORD_NONE, self::WORD_NOUN, self::WORD_NOUNS, self::WORD_ROW, self::WORD_ROWS, self::WORD_BLOCKED];

    public function __construct(
        public string $processed = self::DEFAULT_PROCESSED,
        public string $changed = self::DEFAULT_MUTATION_CHANGE,
        public string $match = self::DEFAULT_MATCH,
        public string $related = self::DEFAULT_RELATED,
        public string $notMatch = self::DEFAULT_NOT_MATCH,
        public string $none = '',
        public string $noun = '',
        public string $nouns = '',
        public string $blocked = '',
        /** What one row of a run that reports by file stands for when it is no file, as "folder", or '' for a file. */
        public string $row = '',
        /** The plural of `row`. */
        public string $rows = '',
        /** The unit a run of the task reports by, which its counts read in. */
        public ReportUnit $unit = ReportUnit::File,
        /** The profile the words resolved for, which says whether the noun names a finding or a unit. */
        public TaskResultProfile $profile = TaskResultProfile::Mutation,
    ) {}

    /** The wording of a run that reports by `$unit`, whose counts read in that unit. */
    public function forUnit(ReportUnit $unit): self
    {
        return clone($this, ['unit' => $unit]);
    }

    /**
     * A count of what one row of the run stands for, as "3 files", or "3 folders" for a task whose
     * rows are folders, or in a season or title run as "3 title folders" in the task's own noun, or
     * "3 seasons" for a task that names none. A finder's noun names what it found rather than its
     * unit, so a finder counts in the unit's own word.
     */
    public function items(int $count): string
    {
        return CountFormatter::format($count) . ' ' . $this->itemNoun($count);
    }

    /** The noun alone that {@see items()} counts in, as "title folders" for any count but one. */
    public function itemNoun(int $count): string
    {
        [$one, $many] = match (true) {
            !$this->unit->groupsFiles() && $this->row !== '' => [$this->row, $this->rows !== '' ? $this->rows : $this->row . 's'],
            !$this->unit->groupsFiles() => ['file', 'files'],
            $this->noun !== '' && $this->profile !== TaskResultProfile::Finder => [$this->noun, $this->nouns !== '' ? $this->nouns : $this->noun . 's'],
            default => [$this->unit->noun(), $this->unit->nouns()],
        };

        return CountFormatter::noun($count, $one, $many);
    }

    /**
     * A count of what the run's rows stand for beside a verb, as "1 file modified", "9 files
     * modified", or "32 posters saved".
     */
    public function itemsDone(int $count, string $verb): string
    {
        return $this->items($count) . ' ' . $verb;
    }

    /**
     * A part of a whole beside a verb, as "3 of 10 files modified" or "1 of 12 titles changed",
     * collapsing to "10 files modified" when the part is the whole, which is the most common
     * case. A run that counts title folders always gives both numbers, as "2 of 2 title folders
     * renamed", so a person sees how many it looked at. A task whose own noun is not what the whole
     * counts, as "2 .plexmatch files written", leaves the whole out. A user task's results and a
     * system task's count are both worded here, so the two cannot drift apart.
     */
    public function partOfWhole(int $part, int $whole, string $verb): string
    {
        if ($this->unit === ReportUnit::Title && $this->noun === self::TITLE_FOLDER) {
            return CountFormatter::format($part) . ' of ' . $this->items(max($part, $whole)) . ' ' . $verb;
        }
        $counted = $this->counted(CountFormatter::format($part), $part);
        if ($counted !== '') {
            return $counted . ' ' . $verb;
        }
        if ($part >= $whole) {
            return $this->itemsDone($whole, $verb);
        }

        return CountFormatter::format($part) . ' of ' . $this->items($whole) . ' ' . $verb;
    }

    /** What happened to the run's blocked rows, as "not locked", or "blocked" for a task that declares nothing. */
    public function blockedWords(): string
    {
        return $this->blocked !== '' ? $this->blocked : 'blocked';
    }

    /**
     * A count in the task's own noun, as "1 skip" or "3 skips", or '' for a task that declares
     * none. A run stored before the plural was declared has a noun alone, and reads its noun with
     * an s, as those runs did.
     */
    public function counted(string $count, int $value): string
    {
        if ($this->noun === '') {
            return '';
        }

        return $count . ' ' . CountFormatter::noun($value, $this->noun, $this->nouns !== '' ? $this->nouns : $this->noun . 's');
    }

    /** How a run that found nothing reads mid-sentence, as "none untracked" or "no skips". */
    public function noneWords(): string
    {
        return $this->none !== '' ? $this->none : 'none ' . $this->changed;
    }

    /** How a run that found nothing reads at the start of a clause, as "None untracked" or "No skips". */
    public function noneClause(): string
    {
        $none = $this->noneWords();

        return mb_strtoupper(mb_substr($none, 0, 1)) . mb_substr($none, 1);
    }

    /**
     * Resolve the optional declared words against a profile's defaults. A blank or
     * whitespace string means use the default rather than naming a word. A Finder's change
     * verb comes from its match word, and any other profile ignores `$resultWords`.
     *
     * @param array<string, string> $resultWords keyed by the `WORD_*` constants
     */
    public static function forProfile(
        TaskResultProfile $profile,
        string            $changeVerb = '',
        string            $processedVerb = '',
        array             $resultWords = [],
    ): self {
        $processed = trim($processedVerb);
        if ($processed === '') {
            // A system task counts what it checked, as "3 of 12 checked" while it runs.
            $processed = $profile === TaskResultProfile::Finder || $profile === TaskResultProfile::System ? self::DEFAULT_FINDER_PROCESSED : self::DEFAULT_PROCESSED;
        }

        $noun = trim($resultWords[self::WORD_NOUN] ?? '');
        $nouns = trim($resultWords[self::WORD_NOUNS] ?? '');
        $blocked = trim($resultWords[self::WORD_BLOCKED] ?? '');
        $row = trim($resultWords[self::WORD_ROW] ?? '');
        $rows = trim($resultWords[self::WORD_ROWS] ?? '');
        if ($profile !== TaskResultProfile::Finder) {
            $changed = trim($changeVerb);
            return new self($processed, $changed !== '' ? $changed : self::defaultChangeVerb($profile), noun: $noun, nouns: $nouns, blocked: $blocked, row: $row, rows: $rows, profile: $profile);
        }

        $match = self::word($resultWords, self::WORD_MATCH, self::DEFAULT_MATCH);
        $changed = self::inSentence($match);

        return new self(
            $processed,
            $changed,
            $match,
            self::word($resultWords, self::WORD_RELATED, self::DEFAULT_RELATED),
            self::word($resultWords, self::WORD_NOT_MATCH, self::DEFAULT_NOT_MATCH),
            self::inSentence(self::word($resultWords, self::WORD_NONE, 'none ' . $changed)),
            $noun,
            $nouns,
            $blocked,
            $row,
            $rows,
            profile: $profile,
        );
    }

    /**
     * The wording a task definition's `toArray()` shape carries, as the task monitor's
     * partials receive it.
     *
     * @param array<array-key, mixed> $definition
     */
    public static function fromDefinitionArray(array $definition): self
    {
        $profile = TaskResultProfile::tryFrom(strtolower(Cast::toString($definition['result_profile'] ?? '')))
            ?? TaskResultProfile::Mutation;
        $words = [];
        $declared = $definition['result_words'] ?? null;
        if (is_array($declared)) {
            foreach (self::DECLARED_KEYS as $key) {
                $words[$key] = Cast::toString($declared[$key] ?? '');
            }
        }

        return self::forProfile(
            $profile,
            Cast::toString($definition['change_verb'] ?? ''),
            Cast::toString($definition['processed_verb'] ?? ''),
            $words,
        );
    }

    /** Profile default for the accomplished-change participle. */
    public static function defaultChangeVerb(TaskResultProfile $profile): string
    {
        return match ($profile) {
            TaskResultProfile::Metadata => self::DEFAULT_METADATA_CHANGE,
            TaskResultProfile::Finder   => self::inSentence(self::DEFAULT_MATCH),
            default                     => self::DEFAULT_MUTATION_CHANGE,
        };
    }

    /**
     * The words a task declared, as the run's stored snapshot and the task monitor's definition
     * carry them: the three cell labels, and the words of a run that found nothing when the
     * task declared its own.
     *
     * @return array<string, string>
     */
    public function declaredWords(): array
    {
        return $this->resultWords()
            + ($this->none !== '' && $this->none !== 'none ' . $this->changed ? [self::WORD_NONE => $this->none] : [])
            + ($this->noun !== '' ? [self::WORD_NOUN => $this->noun] : [])
            + ($this->nouns !== '' ? [self::WORD_NOUNS => $this->nouns] : [])
            + ($this->row !== '' ? [self::WORD_ROW => $this->row] : [])
            + ($this->rows !== '' ? [self::WORD_ROWS => $this->rows] : [])
            + ($this->blocked !== '' ? [self::WORD_BLOCKED => $this->blocked] : []);
    }

    /** @return array{match: string, related: string, not_match: string} */
    public function resultWords(): array
    {
        return [
            self::WORD_MATCH     => $this->match,
            self::WORD_RELATED   => $this->related,
            self::WORD_NOT_MATCH => $this->notMatch,
        ];
    }

    /**
     * A cell label as it reads mid-sentence. The first letter drops to lowercase unless the
     * first word is an acronym, so "Multi-track" reads "multi-track" and "AAC" stays.
     */
    public static function inSentence(string $word): string
    {
        if (preg_match('/^\p{Lu}(?!\p{Lu})/u', $word) !== 1) {
            return $word;
        }
        $first = mb_substr($word, 0, 1);

        return mb_strtolower($first) . mb_substr($word, 1);
    }

    /** @param array<string, string> $words */
    private static function word(array $words, string $key, string $default): string
    {
        $word = trim($words[$key] ?? '');

        return $word !== '' ? $word : $default;
    }
}
