<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;

/**
 * Turns a task's snake_case options into {@see SubFixerOptions}.
 *
 * The task defaults to the standard values, which only repair a subtitle and merge, split,
 * and extend no cue. They differ from the defaults of {@see SubFixerOptions}.
 * The Task Picker posts every checkbox, but a webhook,
 * the API, or a preset can omit keys, and an omitted key means the task default rather than
 * false. {@see FLAG_DEFAULTS} is the single list, and `SubFixerTaskOptionsMapperTest` pins it
 * on its own.
 *
 * `clean_first` is a task option and not a pipeline flag. The task runs the app's own cleaner
 * on its staged input before the pipeline sees it. See
 * {@see \App\Tasks\User\Subtitles\FixSubtitleFiles}. The numeric tunables pass through
 * {@see SubFixerTuning}, which owns their keys and flags.
 */
final class SubFixerTaskOptionsMapper
{
    /**
     * task option key => [pipeline flag name, task default].
     *
     * Keys are snake_case because that is the task-options convention, and flags are the
     * spelling {@see SubFixerOptions} reads. FixSubtitleFiles' `optionsSchema` sets the order
     * the options render in.
     *
     * @var array<string, array{0: string, 1: bool}>
     */
    public const array FLAG_DEFAULTS = [
        // Exclusive mode. See FixSubtitleFiles' option description.
        'only_merge_duplicate'      => ['only-merge-duplicate', false],

        // The master switch of every merge and split, off by default because a merge or a
        // split changes the cues a person reads. See MASTER_SWITCHES.
        'modify_lines'              => ['modify-lines', false],

        // Repairs, on by default. Each leaves a correct subtitle, such as one from a disc or a
        // streaming service, as it is.
        'normalize_text'            => ['normalize-text', true],
        'repair_timing'             => ['repair-timing', true],
        'break_long_lines'          => ['break-long-lines', true],
        'keep_line_breaks'          => ['keep-line-breaks', true],
        'merge_overlapping'         => ['merge-overlapping', true],

        // Off by default, because it moves the end of a cue a person may have timed on purpose.
        'extend_short_lines'        => ['extend-short-lines', false],

        // Choices that shape a subtitle to cover a burned-in one, off by default.
        'move_sdh_up'               => ['move-sdh-up', false],
        'move_lyrics_up'            => ['move-lyrics-up', false],
        'split_long_lines'          => ['split-long-lines', false],
        'split_music_lines'         => ['split-music-lines', false],
        'split_sdh_lines'           => ['split-sdh-lines', false],
        'bring_uncrowded_down'      => ['bring-uncrowded-down', false],
        'merge_too_fast'            => ['merge-too-fast', false],
        'merge_repeating_lines'     => ['merge-repeating-lines', false],
        'join_short_lines'          => ['join-short-lines', false],
        'join_dialogue'             => ['join-dialogue', false],

        // Off by default, because it rewrites correct text into one style. It suits OCR and fan
        // subtitles, and Advanced One-Line Reshape turns it on.
        'restyle_text'              => ['restyle-text', false],
        // Off by default, because some subtitles from a disc mark a song with asterisks.
        'other_lyric_markers'       => ['other-lyric-markers', false],

        // Off by default in the task and in SubFixerOptions.
        'equals_to_notes'           => ['equals-to-notes', false],
        'remove_chinese_characters' => ['remove-chinese-characters', false],
        'parenthesis_to_sdh'        => ['parenthesis-to-sdh', false],
        'italics_to_sdh'            => ['italics-to-sdh', false],
        'remove_translator_notes'   => ['remove-translator-notes', false],
        'shorten_long_duration'     => ['shorten-long-duration', false],
    ];

    /**
     * Each master switch of the fix and the switches it covers. A covered switch does nothing
     * while its master is off, which {@see SubFixerOptions} enforces for the pipeline and the
     * `depends_on` of each covered field shows in the panel. `FixMasterSwitchTest` runs every
     * master off with each covered switch on and off and finds the same output.
     *
     * Merge and Split Cues also covers the removal of a cue with no words, such as a lone note
     * sign, which has no switch of its own.
     *
     * @var array<string, list<string>>
     */
    public const array MASTER_SWITCHES = [
        'modify_lines' => [
            'merge_too_fast',
            'merge_repeating_lines',
            'merge_overlapping',
            'only_merge_duplicate',
            'split_long_lines',
            'split_music_lines',
            'split_sdh_lines',
        ],
        'merge_repeating_lines' => ['only_merge_duplicate'],
        'break_long_lines'      => ['keep_line_breaks'],
        'join_short_lines'      => ['join_dialogue'],
    ];

    /** The task option that runs the app's cleaner first. Not a pipeline flag. */
    public const string CLEAN_FIRST_OPTION = 'clean_first';

    /** Cleaning is what the Clean tasks are named for, so a fix runs the cleaner only when a person turns it on. */
    public const bool CLEAN_FIRST_DEFAULT = false;

    /**
     * The cleaning categories whose fix default differs from the Clean tasks' default. A
     * subtitle from a disc or a streaming service credits its makers as a fan subtitle does,
     * so a fix that cleans keeps every credit unless the run turns credit removal on.
     *
     * @var array<string, bool>
     */
    public const array CLEANING_DEFAULTS = [
        'score_credits'  => false,
        'remove_credits' => false,
    ];

    /** The task option that selects which subtitle languages are cleaned. */
    public const string CLEANING_LANGUAGES_OPTION = 'cleaning_languages';

    /**
     * Build the pipeline's options from the task's merged options.
     *
     * @param array<string, mixed> $taskOptions The job's merged options, as the run's
     *                                          TaskRunOptions exposes them via all().
     *                                          Missing keys take their task default.
     */
    public function map(array $taskOptions): SubFixerOptions
    {
        $flags = [];
        foreach (self::FLAG_DEFAULTS as $optionKey => [$flag, $default]) {
            $flags[$flag] = array_key_exists($optionKey, $taskOptions)
                ? Cast::toBool($taskOptions[$optionKey])
                : $default;
        }

        // A tunable the run leaves out takes the task default, which differs from the
        // pipeline's own default for the wrap length.
        $flags += SubFixerTuning::flagsFrom([...SubFixerTuning::DEFAULTS, ...$taskOptions]);

        return new SubFixerOptions($flags);
    }

    /**
     * Whether this run should clean the subtitle before fixing it.
     *
     * Separate from {@see map()} because it does not reach the pipeline. The task acts on
     * it directly.
     *
     * @param array<string, mixed> $taskOptions
     */
    public function cleansFirst(array $taskOptions): bool
    {
        return array_key_exists(self::CLEAN_FIRST_OPTION, $taskOptions)
            ? Cast::toBool($taskOptions[self::CLEAN_FIRST_OPTION])
            : self::CLEAN_FIRST_DEFAULT;
    }

    /**
     * The cleaning options a run cleans with before the fix.
     *
     * The task reads the language gate and the text corrections, and keeps the cleaner's
     * default threshold, gap and grace, as `SubtitleCleaningTaskOption::optionsFrom()` does.
     * `SubFixerTaskOptionsMapperTest` pins the keys against that class, which this layer
     * cannot import.
     *
     * @param array<string, mixed> $taskOptions
     */
    public function cleaningOptions(array $taskOptions): SubtitleCleaningOptions
    {
        return SubtitleCleaningOptions::fromValues([...self::CLEANING_DEFAULTS, ...$taskOptions], false);
    }

    /**
     * The `#[Task]` attribute's `defaults` for the toggles, so the Task Picker renders each
     * checkbox pre-checked as the task runs it.
     *
     * Spelled out rather than derived from {@see FLAG_DEFAULTS}, because an attribute
     * argument must be a constant expression and cannot call {@see deriveTaskDefaults()}.
     * The duplication is enforced rather than trusted: `SubFixerTaskOptionsMapperTest`
     * asserts this equals the derivation, so the build fails if a flag is added to one list
     * and not the other.
     *
     * @var array<string, bool>
     */
    public const array TASK_DEFAULTS = [
        'clean_first'               => false,
        'only_merge_duplicate'      => false,
        'modify_lines'              => false,
        'normalize_text'            => true,
        'repair_timing'             => true,
        'break_long_lines'          => true,
        'keep_line_breaks'          => true,
        'merge_overlapping'         => true,
        'extend_short_lines'        => false,
        'move_sdh_up'               => false,
        'move_lyrics_up'            => false,
        'split_long_lines'          => false,
        'split_music_lines'         => false,
        'split_sdh_lines'           => false,
        'bring_uncrowded_down'      => false,
        'merge_too_fast'            => false,
        'merge_repeating_lines'     => false,
        'join_short_lines'          => false,
        'join_dialogue'             => false,
        'restyle_text'              => false,
        'other_lyric_markers'       => false,
        'equals_to_notes'           => false,
        'remove_chinese_characters' => false,
        'parenthesis_to_sdh'        => false,
        'italics_to_sdh'            => false,
        'remove_translator_notes'   => false,
        'shorten_long_duration'     => false,
    ];

    /**
     * {@see TASK_DEFAULTS}'s single source of truth, for the test that pins it.
     *
     * @return array<string, bool>
     */
    public static function deriveTaskDefaults(): array
    {
        $defaults = [self::CLEAN_FIRST_OPTION => self::CLEAN_FIRST_DEFAULT];
        foreach (self::FLAG_DEFAULTS as $optionKey => [, $default]) {
            $defaults[$optionKey] = $default;
        }

        return $defaults;
    }
}
