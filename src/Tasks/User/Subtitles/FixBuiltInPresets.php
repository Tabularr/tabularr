<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTuning;

/**
 * The three Fix built-ins, which Fix Subtitle Files and Fix Embedded Subtitles both declare.
 *
 * Each preset sets every Fix switch, every tunable, the credit removal, and Advertisements, so
 * choosing one returns a run to exactly those values. Each turns Subtitle Cleaning on, which
 * the task leaves off, so text errors are repaired. The other cleaning options are left to the
 * task. Both
 * tasks use the same three names, because a preset name is unique within its task, and a menu
 * that lists both groups them by task. The embedded task's presets also set Remove MP4 Cue
 * Overlaps, which Safe Text Normalization turns off.
 *
 * Safe Text Normalization and Standard Fix leave a subtitle from a disc or a streaming service
 * as it is, apart from a plain timing mistake that Standard Fix repairs. The SAFE-FIX-PRESETS
 * corpus run, in the private notes, measured both on official subtitles. Advanced One-Line
 * Reshape rewrites a subtitle a great deal, for a person who wants that.
 */
final class FixBuiltInPresets
{
    /**
     * The task defaults with Subtitle Cleaning and Advertisements on, which repair text errors
     * and plain timing mistakes, remove advertisements, wrap only a row past the wrap length,
     * merge, split, and extend no cue, and keep every credit.
     */
    public const array STANDARD = [
        ...SubFixerTaskOptionsMapper::CLEANING_DEFAULTS,
        ...SubFixerTaskOptionsMapper::TASK_DEFAULTS,
        ...SubFixerTuning::DEFAULTS,
        SubFixerTaskOptionsMapper::CLEAN_FIRST_OPTION => true,
        SubtitleCleaningOptions::ADVERTISEMENTS       => true,
    ];

    /**
     * Standard Fix with every step that moves a start or an end, wraps a row, or removes an
     * advertisement off, so only the text errors are repaired.
     */
    public const array SAFE_TEXT = [
        ...self::STANDARD,
        SubtitleCleaningOptions::ADVERTISEMENTS => false,
        'repair_timing'                          => false,
        'break_long_lines'                       => false,
        'merge_overlapping'                      => false,
    ];

    /**
     * The CLI's defaults, which shape a subtitle toward one wide line and restyle its text. It
     * merges, splits, and extends cues, which Standard Fix leaves off, converts asterisk lyric
     * markers, wraps at the pipeline's shorter wrap length, and removes credits.
     */
    public const array ONE_LINE_RESHAPE = [
        ...self::STANDARD,
        'modify_lines'          => true,
        'extend_short_lines'    => true,
        'keep_line_breaks'      => false,
        'move_sdh_up'           => true,
        'move_lyrics_up'        => true,
        'split_long_lines'      => true,
        'split_music_lines'     => true,
        'split_sdh_lines'       => true,
        'bring_uncrowded_down'  => true,
        'merge_too_fast'        => true,
        'merge_repeating_lines' => true,
        'join_short_lines'      => true,
        'restyle_text'          => true,
        'other_lyric_markers'   => true,
        'wrap_above_chars'      => SubFixerOptions::DEFAULT_TOO_MANY_CHARS_BREAK,
        'score_credits'         => true,
        'remove_credits'        => true,
    ];

    /**
     * The built-ins that left the code, which Safe Text Normalization takes the place of in
     * every schedule and trigger that named them. Both moved no start or end and wrapped as
     * little as they could, which Safe Text Normalization keeps.
     */
    private const array REPLACED = ['repairs-only', 'timing-unchanged'];

    private const string SAFE_TEXT_DESCRIPTION = 'Only text errors are repaired, such as broken characters, escape codes, and empty brackets, and a cue that held nothing else is removed. No start or end moves, no line is wrapped, and no advertisement or credit is removed, so a subtitle from a disc or a streaming service stays as it is.';

    /** MP4 overlap removal shortens and merges cues, so this preset leaves such an MP4 as it is. */
    private const string EMBEDDED_SAFE_TEXT_DESCRIPTION = 'Only text errors are repaired, such as broken characters, escape codes, and empty brackets, and a cue that held nothing else is removed. No start or end moves, no line is wrapped, and no advertisement or credit is removed, so an MP4 whose subtitles overlap is left as it is.';

    private const string STANDARD_DESCRIPTION = 'Text errors and plain timing mistakes are repaired, advertisements are removed, and only a row longer than the wrap length is wrapped. No cue is merged, split, or extended, and every credit stays.';

    private const string ONE_LINE_RESHAPE_DESCRIPTION = 'Each subtitle is reshaped a great deal: it is shaped toward one wide line, and a long one keeps two. Cues are merged, split, extended, and moved to the top, the punctuation and capitals are restyled, and credits are removed.';

    /** Fix Subtitle Files' built-ins. */
    public const array FILES = [
        ['key' => 'safe-text', 'name' => 'Safe Text Normalization', 'description' => self::SAFE_TEXT_DESCRIPTION, 'options' => self::SAFE_TEXT,
            'replaces' => self::REPLACED],
        ['key' => 'standard', 'name' => 'Standard Fix', 'description' => self::STANDARD_DESCRIPTION, 'options' => self::STANDARD],
        ['key' => 'prefer-one-line', 'name' => 'Advanced One-Line Reshape', 'description' => self::ONE_LINE_RESHAPE_DESCRIPTION, 'options' => self::ONE_LINE_RESHAPE],
    ];

    /** Fix Embedded Subtitles' built-ins, the same three under the same names. */
    public const array EMBEDDED = [
        ['key' => 'safe-text', 'name' => 'Safe Text Normalization', 'description' => self::EMBEDDED_SAFE_TEXT_DESCRIPTION,
            'options' => [...self::SAFE_TEXT, FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL => false], 'replaces' => self::REPLACED],
        ['key' => 'standard', 'name' => 'Standard Fix', 'description' => self::STANDARD_DESCRIPTION,
            'options' => [...self::STANDARD, FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL => FixEmbeddedSubtitles::DEFAULT_MP4_OVERLAP_REMOVAL]],
        ['key' => 'prefer-one-line', 'name' => 'Advanced One-Line Reshape', 'description' => self::ONE_LINE_RESHAPE_DESCRIPTION,
            'options' => [...self::ONE_LINE_RESHAPE, FixEmbeddedSubtitles::MP4_OVERLAP_REMOVAL => FixEmbeddedSubtitles::DEFAULT_MP4_OVERLAP_REMOVAL]],
    ];
}
