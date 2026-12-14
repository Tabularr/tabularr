<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\ValueCatalog;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Declares the language, text correction and pattern fields shared by eight subtitle tasks.
 * `SubtitleCleaningOptions` maps these values for previews and execution.
 */
final class SubtitleCleaningTaskOption
{
    public const string KEY = 'cleaning_languages';

    /**
     * The schema entry the eight tasks list in their own `optionsSchema`.
     *
     * @var array{key: string, type: string, suggest: ValueCatalog, label: string, description: string}
     */
    public const array FIELD = [
        'key'         => self::KEY,
        'type'        => 'tag-input',
        'suggest'     => ValueCatalog::SubtitleLanguage,
        'label'       => 'Subtitle Languages to Clean',
        'description' => 'Only subtitles in these languages are cleaned, and und covers undetermined languages, including missing language tags. Leave blank to clean every language.',
    ];

    /** The heading the Clean tasks list the text corrections under. */
    private const string CORRECTIONS_HEADING = 'Text Corrections';

    /** The heading Fix Subtitle Files lists every cleaning field under. */
    private const string FIX_HEADING = 'Cleaning';

    /** The switch over every ad check, which the shipped patterns and the person's strings depend on. */
    private const array ADVERTISEMENTS_FIELD = [
        'key'         => SubtitleCleaningOptions::ADVERTISEMENTS,
        'type'        => 'checkbox',
        'label'       => 'Advertisements',
        'description' => 'Cues that hold an ad, such as a subtitle site\'s address, are removed or flagged, and so are credits when Remove Subtitle Credits is on. When this is off, no cue is removed or flagged, and only the text corrections run.',
    ];

    /**
     * The person's own strings, each a whole value, because a string may hold a comma.
     * `whole_values` keeps the token field from ending a value at a comma.
     */
    private const array STRINGS_TO_KEEP_FIELD = [
        'key'          => SubtitleCleaningOptions::STRINGS_TO_KEEP,
        'type'         => 'tag-input',
        'whole_values' => true,
        'label'        => 'Strings to Keep',
        'description'  => 'A cue that holds one of these strings is never removed, even when it matches an ad pattern. A string matches anywhere in the cue, and capital and small letters are the same. Press Enter after each string.',
        'depends_on'   => SubtitleCleaningOptions::ADVERTISEMENTS,
    ];

    private const array STRINGS_TO_REMOVE_FIELD = [
        'key'          => SubtitleCleaningOptions::STRINGS_TO_REMOVE,
        'type'         => 'tag-input',
        'whole_values' => true,
        'label'        => 'Strings to Remove',
        'description'  => 'A whole cue that holds one of these strings is removed, even when the keep list would keep it, unless it also holds a string to keep. A string matches anywhere in the cue, and capital and small letters are the same. Press Enter after each string.',
        'depends_on'   => SubtitleCleaningOptions::ADVERTISEMENTS,
    ];

    /** @var array{key: string, type: string, label: string, description: string} */
    private const array MUSIC_NOTES_FIELD = [
        'key'         => CueTextCorrection::MusicNotes->value,
        'type'        => 'checkbox',
        'label'       => 'Fix Music Notes',
        'description' => '¶, <s m/>, and a cue wrapped in # become ♪.',
    ];

    /** @var array{key: string, type: string, label: string, description: string} */
    private const array BROKEN_CHARACTERS_FIELD = [
        'key'         => CueTextCorrection::BrokenCharacters->value,
        'type'        => 'checkbox',
        'label'       => 'Repair Broken Characters',
        'description' => 'Text saved in the wrong encoding is repaired: â€™ becomes \', Γ© becomes é, and â™ª becomes ♪.',
    ];

    /** @var array{key: string, type: string, label: string, description: string} */
    private const array ESCAPE_CODES_FIELD = [
        'key'         => CueTextCorrection::EscapeCodes->value,
        'type'        => 'checkbox',
        'label'       => 'Remove Escape Codes',
        'description' => '\\h is removed and \\" becomes a quote.',
    ];

    /** @var array{key: string, type: string, label: string, description: string} */
    private const array STRAY_CUE_NUMBERS_FIELD = [
        'key'         => CueTextCorrection::StrayCueNumbers->value,
        'type'        => 'checkbox',
        'label'       => 'Remove Stray Cue Numbers',
        'description' => 'The cue number that a broken subtitle repeats on the last row of most cues is removed.',
    ];

    /** @var array{key: string, type: string, label: string, description: string} */
    private const array MALFORMED_TIMING_LINES_FIELD = [
        'key'         => CueTextCorrection::MalformedTimingLines->value,
        'type'        => 'checkbox',
        'label'       => 'Remove Malformed Timing Lines',
        'description' => 'The number and the timing of another cue, which a malformed subtitle file left inside the text of a cue, such as 299 00:15: 00:15:14,145, are removed before any line is wrapped or measured. A cue that only mentions a time or a number, such as Meet me at 10:30, is kept as it is.',
    ];

    /**
     * The text correction fields the Clean tasks list in their own `optionsSchema`.
     *
     * @var list<array<string, string|bool>>
     */
    public const array CORRECTION_FIELDS = [
        [...self::ADVERTISEMENTS_FIELD, 'heading' => self::CORRECTIONS_HEADING],
        [...self::MUSIC_NOTES_FIELD, 'heading' => self::CORRECTIONS_HEADING],
        [...self::BROKEN_CHARACTERS_FIELD, 'heading' => self::CORRECTIONS_HEADING],
        [...self::ESCAPE_CODES_FIELD, 'heading' => self::CORRECTIONS_HEADING],
        [...self::STRAY_CUE_NUMBERS_FIELD, 'heading' => self::CORRECTIONS_HEADING],
        [...self::MALFORMED_TIMING_LINES_FIELD, 'heading' => self::CORRECTIONS_HEADING],
        [...self::STRINGS_TO_KEEP_FIELD, 'heading' => self::CORRECTIONS_HEADING, 'folded' => true],
        [...self::STRINGS_TO_REMOVE_FIELD, 'heading' => self::CORRECTIONS_HEADING, 'folded' => true],
    ];

    /**
     * The same fields as Fix Subtitle Files lists them under its Cleaning heading, all in the
     * closed fold with Subtitle Cleaning, because a fix cleans only when a person turns that on.
     * Each depends on Subtitle Cleaning, the master switch of the fix's cleaning, and the strings
     * also on Advertisements.
     *
     * @var list<array<string, string|bool>>
     */
    public const array FIX_CORRECTION_FIELDS = [
        [...self::ADVERTISEMENTS_FIELD, 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => self::FIX_MASTER],
        [...self::MUSIC_NOTES_FIELD, 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => self::FIX_MASTER],
        [...self::BROKEN_CHARACTERS_FIELD, 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => self::FIX_MASTER],
        [...self::ESCAPE_CODES_FIELD, 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => self::FIX_MASTER],
        [...self::STRAY_CUE_NUMBERS_FIELD, 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => self::FIX_MASTER],
        [...self::MALFORMED_TIMING_LINES_FIELD, 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => self::FIX_MASTER],
        [...self::STRINGS_TO_KEEP_FIELD, 'heading' => self::FIX_HEADING, 'folded' => true],
        [...self::STRINGS_TO_REMOVE_FIELD, 'heading' => self::FIX_HEADING, 'folded' => true],
    ];

    /** The fix task's switch that runs the cleaner, the master of every cleaning field there. */
    public const string FIX_MASTER = 'clean_first';

    private const string PURGE_HEADING = 'Removal Patterns';
    private const string WARNING_HEADING = 'Warning Patterns';
    private const string ALWAYS_WARN_HEADING = 'Always Warn Patterns';
    private const string WHITELIST_HEADING = 'Keep List Patterns';


    /**
     * One checkbox per section of the shipped `SubtitleCleanerRegex.php`, keyed as
     * `SubtitleRegexKind::optionKey()` spells it and listed in file order, with the heading of its kind.
     * `SubtitleRegexCategoryCatalogTest` keeps it equal to the file.
     *
     * @var list<array{key: string, type: string, label: string, description: string, heading: string}>
     */
    private const array REGEX_CATEGORY_BODIES = [
        ['key' => 'keep_companies', 'type' => 'checkbox', 'label' => 'Keep Company Credits', 'description' => 'Credits naming a captioning company or studio are never removed.', 'heading' => self::WHITELIST_HEADING],
        ['key' => 'keep_websites', 'type' => 'checkbox', 'label' => 'Keep Company Websites', 'description' => 'Captioning company websites are never removed.', 'heading' => self::WHITELIST_HEADING],
        ['key' => 'keep_phrases', 'type' => 'checkbox', 'label' => 'Keep Sponsor Phrases', 'description' => 'Cues with an official captioning sponsor are never removed.', 'heading' => self::WHITELIST_HEADING],
        ['key' => 'flag_credits', 'type' => 'checkbox', 'label' => 'Flag Credit Words', 'description' => 'Cues that mention subtitles or captions are flagged. The match adds no points toward removal.', 'heading' => self::ALWAYS_WARN_HEADING],
        ['key' => 'flag_phrases', 'type' => 'checkbox', 'label' => 'Flag Promotion Phrases', 'description' => 'Cues with a promotion, such as Join my Discord, are flagged. The match adds no points toward removal.', 'heading' => self::ALWAYS_WARN_HEADING],
        ['key' => 'score_credits', 'type' => 'checkbox', 'label' => 'Score Credit Words', 'description' => 'Credit words, such as synced, translated, or subtitles by, add one point each.', 'heading' => self::WARNING_HEADING],
        ['key' => 'score_names', 'type' => 'checkbox', 'label' => 'Score Subtitler Names', 'description' => 'Names of known subtitlers and fan groups add one point each.', 'heading' => self::WARNING_HEADING],
        ['key' => 'score_websites', 'type' => 'checkbox', 'label' => 'Score Web Addresses', 'description' => 'Web addresses and domain endings add one point each.', 'heading' => self::WARNING_HEADING],
        ['key' => 'score_phrases', 'type' => 'checkbox', 'label' => 'Score Sign-Off Phrases', 'description' => 'Sign-offs, such as Thanks for watching, add one point each.', 'heading' => self::WARNING_HEADING],
        ['key' => 'score_spam', 'type' => 'checkbox', 'label' => 'Score Spam Sponsors', 'description' => 'Spam sponsor names add one point each.', 'heading' => self::WARNING_HEADING],
        ['key' => 'score_release_tags', 'type' => 'checkbox', 'label' => 'Score Release Tags', 'description' => 'Release tags such as WEB-DL or 1080p add one point each.', 'heading' => self::WARNING_HEADING],
        ['key' => 'score_symbols', 'type' => 'checkbox', 'label' => 'Score Copyright Signs', 'description' => 'A © sign adds one point.', 'heading' => self::WARNING_HEADING],
        ['key' => 'remove_credits', 'type' => 'checkbox', 'label' => 'Remove Subtitle Credits', 'description' => 'Cues that credit the people or the company that made, translated, or timed the subtitle are removed, such as Subtitles by followed by a name. A subtitle from a disc or a streaming service holds such credits as well.', 'heading' => self::PURGE_HEADING],
        ['key' => 'remove_names', 'type' => 'checkbox', 'label' => 'Remove Subtitler Names', 'description' => 'Cues naming a known subtitler, fan group, or release group are removed.', 'heading' => self::PURGE_HEADING],
        ['key' => 'remove_websites', 'type' => 'checkbox', 'label' => 'Remove Website Lines', 'description' => 'Cues with a subtitle site or a web address are removed.', 'heading' => self::PURGE_HEADING],
        ['key' => 'remove_email', 'type' => 'checkbox', 'label' => 'Remove Email Addresses', 'description' => 'Cues with a known subber\'s email address are removed, and so are cues that frame any email address with marks such as ::: or ***, as a subber signs a subtitle.', 'heading' => self::PURGE_HEADING],
        ['key' => 'remove_phrases', 'type' => 'checkbox', 'label' => 'Remove Ad Phrases', 'description' => 'Known ad and credit phrases, such as rate this subtitle, are removed.', 'heading' => self::PURGE_HEADING],
        ['key' => 'remove_spam', 'type' => 'checkbox', 'label' => 'Remove Spam Lines', 'description' => 'Cues with a spam sponsor are removed.', 'heading' => self::PURGE_HEADING],
        ['key' => 'remove_release_tags', 'type' => 'checkbox', 'label' => 'Remove Release Tags', 'description' => 'Cues naming a fansub, a hardsub, or a rip tool are removed.', 'heading' => self::PURGE_HEADING],
    ];

    /**
     * The regex category fields the Clean tasks list, in the closed fold under the heading of
     * their kind. Most runs leave them alone, and each depends on Advertisements.
     *
     * @var list<array<string, string|bool>>
     */
    public const array REGEX_CATEGORY_FIELDS = [
        [...self::REGEX_CATEGORY_BODIES[0], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[1], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[2], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[3], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[4], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[5], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[6], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[7], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[8], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[9], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[10], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[11], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[12], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[13], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[14], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[15], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[16], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[17], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[18], 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
    ];

    /**
     * The same fields as Fix Subtitle Files lists them, in the closed fold of its Cleaning heading.
     *
     * @var list<array<string, string|bool>>
     */
    public const array FIX_REGEX_CATEGORY_FIELDS = [
        [...self::REGEX_CATEGORY_BODIES[0], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[1], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[2], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[3], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[4], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[5], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[6], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[7], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[8], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[9], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[10], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[11], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[12], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[13], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[14], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[15], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[16], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[17], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
        [...self::REGEX_CATEGORY_BODIES[18], 'heading' => self::FIX_HEADING, 'folded' => true, 'depends_on' => SubtitleCleaningOptions::ADVERTISEMENTS],
    ];

    /** What a preview says when the gate leaves a subtitle as it is. */
    public static function skippedNote(): string
    {
        return 'The subtitle is not cleaned. Its language is outside ' . self::FIELD['label'] . '.';
    }

    /**
     * The cleaning options of a run with the default threshold, gap and grace. A task that
     * does not declare a correction runs it, as its default is on.
     *
     * CleanSubtitleFiles builds its own, because it also exposes the threshold, the ad-block gap
     * and the opening grace.
     */
    public static function optionsFrom(TaskRunOptions $runOptions): SubtitleCleaningOptions
    {
        return SubtitleCleaningOptions::fromValues($runOptions->all(), false);
    }
}
