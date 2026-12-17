<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Core\Utils\Cast;

/**
 * How aggressively one run of the cleaning path removes ads.
 *
 * The cleaner scores every subtitle line against the regex lists in
 * `SubtitleCleanerRegex.php`. A PURGE_REGEX hit is worth 3 points and a WARNING_REGEX hit 1,
 * and a line is deleted once it reaches {@see $purgeThreshold}. At the default of 3 that
 * reads as one purge match or three warning matches, which is why the threshold is the one
 * number worth turning. Lower it and pairs of weak signals start deleting lines. Raise it
 * past 3 and a purge match no longer carries a line on its own.
 *
 * The point values stay code-owned. They are not independent of the threshold, since
 * PURGE_REGEX is worth 3 because the threshold is 3, so exposing both would offer two ways
 * to say one thing and a way to say nothing, which is every score below every threshold.
 *
 * The sibling of {@see \App\MediaProcessing\Subtitles\Fixing\SubFixerOptions}, and kept for
 * the same reason: this namespace never imports `App\Tasks`, so the task layer reads its
 * own options and hands the pipeline a plain value object.
 *
 * It is not named `SubtitleCleaningPolicy`, because in this domain `*Policy` means a
 * strategy interface, such as
 * {@see \App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingPolicy} and its
 * three siblings, rather than a bag of settings.
 */
final readonly class SubtitleCleaningOptions
{
    /** One PURGE_REGEX hit, or three WARNING_REGEX hits. */
    public const int DEFAULT_PURGE_THRESHOLD = 3;

    /** A first or last cue, or one between two deleted cues, this close to a deleted cue goes with it. */
    public const float DEFAULT_AD_BLOCK_GAP_SECONDS = 1.0;

    /** Ads open the file, so a line starting this early begins one point suspicious. */
    public const float DEFAULT_OPENING_GRACE_SECONDS = 2.0;

    /**
     * English and untagged subtitles are cleaned by default, and so are those tagged `enm`, Middle
     * English, which some release writers tag English subtitles with and which `en` does not cover.
     */
    public const array DEFAULT_LANGUAGES = ['en', 'enm', 'und'];

    /** Every {@see CueTextCorrection} runs by default, which keeps the text the parser once produced. */
    public const bool DEFAULT_CORRECTION = true;

    /**
     * The default of each correction's task option, for the `#[Task]` defaults of the tasks
     * that clean.
     *
     * @var array<string, bool>
     */
    public const array CORRECTION_DEFAULTS = [
        CueTextCorrection::MusicNotes->value       => self::DEFAULT_CORRECTION,
        CueTextCorrection::BrokenCharacters->value => self::DEFAULT_CORRECTION,
        CueTextCorrection::EscapeCodes->value      => self::DEFAULT_CORRECTION,
        CueTextCorrection::StrayCueNumbers->value  => self::DEFAULT_CORRECTION,
        CueTextCorrection::MalformedTimingLines->value => self::DEFAULT_CORRECTION,
    ];

    /** The task option that turns every ad check on or off, the master of the patterns and the strings. */
    public const string ADVERTISEMENTS = 'remove_advertisements';

    /** The task option that lists a person's own strings whose cues are never removed. */
    public const string STRINGS_TO_KEEP = 'strings_to_keep';

    /** The task option that lists a person's own strings whose cues are always removed. */
    public const string STRINGS_TO_REMOVE = 'strings_to_remove';

    /**
     * The defaults of the ad switch and the two string lists, for the `#[Task]` defaults of
     * the tasks that declare them. Ads are cleaned and no string is listed.
     *
     * @var array<string, bool|list<string>>
     */
    public const array ADVERTISEMENT_DEFAULTS = [
        self::ADVERTISEMENTS    => true,
        self::STRINGS_TO_KEEP   => [],
        self::STRINGS_TO_REMOVE => [],
    ];

    /** Every category of the regex profile scores by default. */
    public const bool DEFAULT_REGEX_CATEGORY = true;

    /**
     * The option of each section of `SubtitleCleanerRegex.php`, keyed as
     * {@see SubtitleRegexKind::optionKey()} spells it, with its default. `SubtitleRegexCategoryCatalogTest` keeps this
     * list and the file's sections equal.
     *
     * @var array<string, bool>
     */
    public const array REGEX_CATEGORY_DEFAULTS = [
        'keep_companies'      => self::DEFAULT_REGEX_CATEGORY,
        'keep_websites'       => self::DEFAULT_REGEX_CATEGORY,
        'keep_phrases'        => self::DEFAULT_REGEX_CATEGORY,
        'flag_credits'        => self::DEFAULT_REGEX_CATEGORY,
        'flag_phrases'        => self::DEFAULT_REGEX_CATEGORY,
        'score_credits'       => self::DEFAULT_REGEX_CATEGORY,
        'score_names'         => self::DEFAULT_REGEX_CATEGORY,
        'score_websites'      => self::DEFAULT_REGEX_CATEGORY,
        'score_phrases'       => self::DEFAULT_REGEX_CATEGORY,
        'score_spam'          => self::DEFAULT_REGEX_CATEGORY,
        'score_release_tags'  => self::DEFAULT_REGEX_CATEGORY,
        'score_symbols'       => self::DEFAULT_REGEX_CATEGORY,
        'remove_credits'      => self::DEFAULT_REGEX_CATEGORY,
        'remove_names'        => self::DEFAULT_REGEX_CATEGORY,
        'remove_websites'     => self::DEFAULT_REGEX_CATEGORY,
        'remove_email'        => self::DEFAULT_REGEX_CATEGORY,
        'remove_phrases'      => self::DEFAULT_REGEX_CATEGORY,
        'remove_spam'         => self::DEFAULT_REGEX_CATEGORY,
        'remove_release_tags' => self::DEFAULT_REGEX_CATEGORY,
    ];

    /** Below 1 every line scores high enough to delete, so the floor is not negotiable. */
    public int $purgeThreshold;

    /** A negative gap cannot be met, which means do not extend to neighbors. */
    public float $adBlockGapSeconds;

    public float $openingGraceSeconds;

    /** @var list<string> language codes to clean, with an empty list allowing every language */
    public array $languages;

    /** @var list<CueTextCorrection> the corrections that run, in case order */
    public array $corrections;

    /** @var list<string> the regex profile sections whose patterns are skipped */
    public array $disabledRegexCategories;

    /** False skips every ad check, so no cue is removed or flagged and only the corrections run. */
    public bool $removeAdvertisements;

    /** @var list<string> a person's strings: a cue holding one is kept, whatever else it matches */
    public array $stringsToKeep;

    /** @var list<string> a person's strings: a cue holding one is removed, unless it also holds a string to keep */
    public array $stringsToRemove;

    /**
     * Values are clamped rather than rejected. The number inputs carry a `min`, but the
     * CLI's `--option purge_threshold=0` does not go through them, and this object is the
     * last thing between a typo and a subtitle file with every line deleted.
     *
     * @param list<CueTextCorrection>|null $corrections null runs every correction
     * @param list<string> $disabledRegexCategories section names, as `PURGE_REGEX_NAMES`
     * @param list<string> $languages codes to clean, with `und` including untagged subtitles
     * @param list<string> $stringsToKeep a person's strings whose cues are kept
     * @param list<string> $stringsToRemove a person's strings whose cues are removed
     */
    public function __construct(
        int    $purgeThreshold          = self::DEFAULT_PURGE_THRESHOLD,
        float  $adBlockGapSeconds       = self::DEFAULT_AD_BLOCK_GAP_SECONDS,
        float  $openingGraceSeconds     = self::DEFAULT_OPENING_GRACE_SECONDS,
        array  $languages               = self::DEFAULT_LANGUAGES,
        ?array $corrections             = null,
        array  $disabledRegexCategories = [],
        bool   $removeAdvertisements    = true,
        array  $stringsToKeep           = [],
        array  $stringsToRemove         = [],
    ) {
        $this->purgeThreshold      = max(1, $purgeThreshold);
        $this->adBlockGapSeconds   = max(0.0, $adBlockGapSeconds);
        $this->openingGraceSeconds = max(0.0, $openingGraceSeconds);
        $this->languages           = array_values(array_unique(array_filter(array_map(
            static fn(string $language): string => strtolower(trim($language)),
            $languages,
        ), static fn(string $language): bool => $language !== '')));
        $this->corrections         = array_values(array_filter(
            CueTextCorrection::cases(),
            static fn(CueTextCorrection $case): bool => $corrections === null || in_array($case, $corrections, true),
        ));
        $this->disabledRegexCategories = array_values(array_unique($disabledRegexCategories));
        $this->removeAdvertisements = $removeAdvertisements;
        $this->stringsToKeep = self::cleanStrings($stringsToKeep);
        $this->stringsToRemove = self::cleanStrings($stringsToRemove);
    }

    /**
     * The options a run's values give, keyed as the Clean tasks declare them. A missing value
     * takes its default. With `$withThresholds` false the threshold, gap and grace keep their
     * defaults, as a task that declares none of them cleans with the defaults.
     *
     * @param array<string, mixed> $values
     */
    public static function fromValues(array $values, bool $withThresholds = true): self
    {
        $rawLanguages = $values['cleaning_languages'] ?? self::DEFAULT_LANGUAGES;
        $languages = is_string($rawLanguages)
            ? explode(',', $rawLanguages)
            : (is_array($rawLanguages) ? array_values(array_filter($rawLanguages, is_string(...))) : self::DEFAULT_LANGUAGES);
        $corrections = array_values(array_filter(
            CueTextCorrection::cases(),
            static fn(CueTextCorrection $case): bool => Cast::toBool($values[$case->value] ?? self::DEFAULT_CORRECTION, self::DEFAULT_CORRECTION),
        ));
        $disabled = [];
        foreach (self::REGEX_CATEGORY_DEFAULTS as $key => $default) {
            $section = SubtitleRegexKind::sectionOfOption($key);
            if ($section !== null && !Cast::toBool($values[$key] ?? $default, $default)) {
                $disabled[] = $section;
            }
        }
        $advertisements = Cast::toBool($values[self::ADVERTISEMENTS] ?? true, true);
        $keep = self::stringList($values[self::STRINGS_TO_KEEP] ?? []);
        $remove = self::stringList($values[self::STRINGS_TO_REMOVE] ?? []);
        if (!$withThresholds) {
            return new self(
                languages: $languages,
                corrections: $corrections,
                disabledRegexCategories: $disabled,
                removeAdvertisements: $advertisements,
                stringsToKeep: $keep,
                stringsToRemove: $remove,
            );
        }

        return new self(
            Cast::toInt($values['purge_threshold'] ?? self::DEFAULT_PURGE_THRESHOLD, self::DEFAULT_PURGE_THRESHOLD),
            Cast::toFloat($values['ad_block_gap_seconds'] ?? self::DEFAULT_AD_BLOCK_GAP_SECONDS, self::DEFAULT_AD_BLOCK_GAP_SECONDS),
            Cast::toFloat($values['opening_grace_seconds'] ?? self::DEFAULT_OPENING_GRACE_SECONDS, self::DEFAULT_OPENING_GRACE_SECONDS),
            $languages,
            $corrections,
            $disabled,
            $advertisements,
            $keep,
            $remove,
        );
    }

    /**
     * Whether a cue's text holds one of the person's strings to keep.
     *
     * A string matches anywhere in the cue, ignoring case, with the cue's rows joined by one
     * space, so `harbor lights` matches a cue whose rows are `Brought to you by Harbor` and
     * `Lights Fan Club`. {@see textForStrings()} gives the text to pass.
     */
    public function keeps(string $cueText): bool
    {
        return self::holdsAny($cueText, $this->stringsToKeep);
    }

    /** Whether a cue's text holds one of the person's strings to remove, matched as {@see keeps()} matches. */
    public function removes(string $cueText): bool
    {
        return self::holdsAny($cueText, $this->stringsToRemove);
    }

    /**
     * The text of a cue the person's strings are matched against: its rows joined by one space,
     * and for an ASS cue without its `{...}` override tags, which a viewer never sees, and with
     * its `\N`, `\n`, and `\h` read as the break or space a viewer sees.
     */
    public static function textForStrings(string $cueText, string $extension): string
    {
        $text = $cueText;
        if (in_array(strtolower($extension), ['ass', 'ssa'], true)) {
            $text = preg_replace('/\{[^}]*}/u', '', $text) ?? $text;
            $text = str_replace(['\N', '\n', '\h'], ["\n", ' ', ' '], $text);
        }
        $text = preg_replace('/\h*\R\h*/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /** @param list<string> $strings */
    private static function holdsAny(string $cueText, array $strings): bool
    {
        foreach ($strings as $string) {
            if (mb_stripos($cueText, $string) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * A list option's strings, from the list the Task Picker posts or from one string, which
     * is one entry because a person's string may hold a comma.
     *
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * The strings trimmed, without a blank one, because an empty string would match every cue,
     * and without a repeat that differs only in case.
     *
     * @param list<string> $strings
     * @return list<string>
     */
    private static function cleanStrings(array $strings): array
    {
        $kept = [];
        $seen = [];
        foreach ($strings as $string) {
            $trimmed = trim($string);
            $folded = mb_strtolower($trimmed);
            if ($trimmed !== '' && !isset($seen[$folded])) {
                $kept[] = $trimmed;
                $seen[$folded] = true;
            }
        }

        return $kept;
    }

    /**
     * The same options with `$keep` and `$remove` before their own Strings to Keep and Strings to
     * Remove, as {@see SavedCleaningStrings} joins the strings saved for every run.
     *
     * @param list<string> $keep
     * @param list<string> $remove
     */
    public function withStringsBefore(array $keep, array $remove): self
    {
        return new self(
            $this->purgeThreshold,
            $this->adBlockGapSeconds,
            $this->openingGraceSeconds,
            $this->languages,
            $this->corrections,
            $this->disabledRegexCategories,
            $this->removeAdvertisements,
            [...$keep, ...$this->stringsToKeep],
            [...$remove, ...$this->stringsToRemove],
        );
    }

    /** The same options with the language gate off, for a caller that has already applied it. */
    public function withoutLanguageGate(): self
    {
        return new self(
            $this->purgeThreshold,
            $this->adBlockGapSeconds,
            $this->openingGraceSeconds,
            [],
            $this->corrections,
            $this->disabledRegexCategories,
            $this->removeAdvertisements,
            $this->stringsToKeep,
            $this->stringsToRemove,
        );
    }

    /**
     * A line one point short of deletion is reported for the user to eyeball.
     *
     * Derived rather than declared so it cannot drift from the threshold.
     */
    public function warnThreshold(): int
    {
        return $this->purgeThreshold - 1;
    }
}
