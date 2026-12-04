<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Every knob SubFixer's pipeline reads: the feature toggles and the tuning constants.
 *
 * {@see SubFixerTaskOptionsMapper} builds the flag map from a task's options, and this class
 * only turns the map into typed values, so constructing it has no side effects.
 * `new SubFixerOptions()` yields the documented defaults.
 *
 * It is not final, because unit tests mock it. See SrtLineFactoryTest.
 */
class SubFixerOptions
{
    // The defaults of the tunables in SubFixerTuning, the one place each value is written.
    public const int DEFAULT_TARGET_CHAR_PER_SEC = 15;
    public const int DEFAULT_FAST_CHAR_PER_SEC = 20;
    public const int DEFAULT_TOO_FAST_CHAR_PER_SEC = 30;
    public const int DEFAULT_GAP_BETWEEN_LINES = 25;
    public const int DEFAULT_MINIMUM_DURATION = 1000;
    public const int DEFAULT_MAX_DURATION = 8000;
    public const int DEFAULT_MAX_DURATION_MUSIC = 10000;
    public const int DEFAULT_LYRICS_DURATION_PADDING = 2000;
    public const int DEFAULT_MERGE_OVER_CHAR_PER_SEC = 20;
    public const int DEFAULT_MERGE_MAX_GAP = 2000;
    public const int DEFAULT_MERGE_OVER_CHAR_PER_SEC_FORCE = 35;
    public const int DEFAULT_MERGE_FORCE_CHAR_PER_SEC_DIFF = 10;
    public const int DEFAULT_MERGE_MIN_CHAR_REMOVE_BREAK = 20;
    public const int DEFAULT_MERGE_MAX_CHAR_REMOVE_BREAK = 50;
    public const int DEFAULT_SPLIT_MERGE_MAX_GAP = 2000;
    public const int DEFAULT_TOO_MANY_CHARS_SPLIT = 80;
    public const int DEFAULT_DO_NOT_SPLIT_PAST_CHAR_PER_SEC = 20;
    public const int DEFAULT_TOO_MANY_CHARS_FORCE_SPLIT = 90;
    public const int DEFAULT_SPLIT_UNDER_CHAR_PER_SEC = 15;
    public const int DEFAULT_SPLIT_UNDER_CHAR_PER_SEC_OVER_CHARS = 70;
    public const int DEFAULT_TOO_MANY_CHARS_IN_BREAK_SPLIT = 45;
    public const int DEFAULT_MIN_CHAR_SPLIT = 24;
    public const int DEFAULT_ABSOLUTE_MIN_CHAR_SPLIT = 8;
    public const int DEFAULT_TOO_MANY_CHARS_BREAK = 50;
    /**
     * The wrap length the tasks run with, which is longer than any row of a subtitle from a
     * disc or a streaming service that the SAFE-FIX-PRESETS corpus run measured, so the task
     * defaults wrap no such row. Advanced One-Line Reshape and the command line wrap at
     * {@see DEFAULT_TOO_MANY_CHARS_BREAK}.
     */
    public const int DEFAULT_TASK_TOO_MANY_CHARS_BREAK = 80;
    public const int DEFAULT_TOO_MANY_CHARS_FORCE_BREAK = 90;
    public const int DEFAULT_MAX_CHAR_UNBREAK = 45;
    public const int DEFAULT_MIN_CHAR_BREAK = 16;
    public const float DEFAULT_MIN_RATIO_BREAK = 0.5;
    public const float DEFAULT_MIN_RATIO_TOP_HEAVY = 0.5;
    public const int DEFAULT_MIN_OVERLAPPING_MOVE_UP = 500;

    // Special run only.
    public readonly bool $ONLY_MERGE_DUPLICATE;

    // On by default.
    public bool $MOVE_SDH_UP_ENABLED;
    public bool $MOVE_LYRICS_UP_ENABLED;
    public bool $SPLIT_LONG_LINES_ENABLED;
    public bool $BREAK_LONG_LINES_ENABLED;
    public bool $SPLIT_MUSIC_LINES_ENABLED;
    public bool $SPLIT_SDH_LINES_ENABLED;
    public bool $BRING_UNCROWDED_DOWN_ENABLED;
    public readonly bool $MERGE_TOO_FAST_ENABLED;
    public readonly bool $MERGE_OVERLAPPING_ENABLED;
    public readonly bool $MERGE_REPEATING_LINES_ENABLED;
    public readonly bool $EXTEND_SHORT_LINES_ENABLED;
    public readonly bool $JOIN_SHORT_LINES_ENABLED;
    public bool $MODIFY_LINES_ENABLED;
    public readonly bool $OTHER_LYRIC_MARKERS_ENABLED;
    /**
     * The repairs of text that no correct subtitle holds, such as broken characters, escape
     * codes, and unclosed italic tags, which leave correct text as it is.
     */
    public readonly bool $NORMALIZE_TEXT_ENABLED;
    /**
     * The rewrites of punctuation, quotation marks, capitals, dialogue dashes, and spacing into
     * one style, which suit OCR and fan subtitles and also change correct text.
     */
    public readonly bool $RESTYLE_TEXT_ENABLED;
    /** The repair of plain timing mistakes: cues out of order, an end not after its start, and an overlap. */
    public readonly bool $REPAIR_TIMING_ENABLED;

    // Off by default
    public readonly bool $EQUALS_TO_NOTES_ENABLED;
    public readonly bool $REMOVE_CHINESE_CHARACTERS_ENABLED;
    public readonly bool $PARENTHESIS_TO_SDH_ENABLED;
    public readonly bool $ITALICS_TO_SDH_ENABLED;
    public readonly bool $REMOVE_TRANSLATOR_NOTES_ENABLED;
    public bool $SHORTEN_LONG_DURATION_ENABLED;
    public readonly bool $JOIN_DIALOGUE_ENABLED;
    public readonly bool $KEEP_LINE_BREAKS_ENABLED;

    // Set by a caller writing into a container that shows one cue at a time. No Fix Subtitle
    // Files option sets it.
    public bool $NO_OVERLAPS_ENABLED;


    // Static config.
    public readonly int $TARGET_CHAR_PER_SEC;
    public readonly int $SLOW_CHAR_PER_SEC;
    public readonly int $FAST_CHAR_PER_SEC;
    public readonly int $TOO_FAST_CHAR_PER_SEC;
    public readonly int $DO_NOT_SPLIT_PAST_CHAR_PER_SEC;
    public readonly int $MAX_LINE_LOOKAHEAD;
    public readonly int $GAP_BETWEEN_LINES; // ms

    public readonly int $MERGE_OVER_CHAR_PER_SEC;
    public readonly int $MERGE_OVER_CHAR_PER_SEC_FORCE;
    public readonly int $MERGE_MAX_GAP; // ms
    public readonly int $MERGE_MIN_CHAR_REMOVE_BREAK;
    public readonly int $MERGE_MAX_CHAR_REMOVE_BREAK;
    public readonly int $MERGE_FORCE_CHAR_PER_SEC_DIFF;

    public readonly int $SPLIT_UNDER_CHAR_PER_SEC;
    public readonly int $SPLIT_UNDER_CHAR_PER_SEC_OVER_CHARS;
    public readonly int $TOO_MANY_CHARS_SPLIT;
    public readonly int $TOO_MANY_CHARS_FORCE_SPLIT;
    public readonly int $TOO_MANY_CHARS_IN_BREAK_SPLIT;
    public readonly int $TOO_MANY_CHARS_IN_BREAK_FORCE_SPLIT;
    public readonly int $TOO_MANY_CHARS_IN_BREAK_FORCE_BREAK;
    public readonly int $TOO_MANY_CHARS_BREAK;
    public readonly int $TOO_MANY_CHARS_FORCE_BREAK;

    public readonly int $MAX_CHAR_UNBREAK;
    public readonly int $ABSOLUTE_MIN_CHAR_SPLIT;
    public readonly int $MIN_CHAR_SPLIT;
    public readonly int $MIN_CHAR_BREAK;
    public readonly float $MIN_RATIO_BREAK; // decimal percent
    public readonly float $MIN_RATIO_FORCE_SPLIT; // decimal percent
    public readonly int $MIN_RATIO_MIN_CHARS_FORCE_SPLIT;
    public readonly float $MIN_RATIO_FORCE_BREAK; // decimal percent
    public readonly float $MIN_RATIO_TOP_HEAVY; // decimal percent
    public readonly int $MIN_RATIO_MIN_CHARS_FORCE_BREAK;
    public readonly int $LYRICS_DURATION_PADDING;
    public readonly int $MINIMUM_DURATION;
    public readonly int $MAX_DURATION;
    public readonly int $MAX_DURATION_MUSIC;
    public readonly int $AN8_CHAR_PER_SEC_ALLOWANCE;
    public readonly int $MIN_OVERLAPPING_MOVE_UP;

    public readonly int $SPLIT_MERGE_MAX_GAP; // ms
    public readonly string $DASH_DIALOG_STYLE;
    public readonly int $COLUMN_WIDTH;

    public readonly int $STRIP_KEEP_NOTES;
    public readonly int $STRIP_KEEP_SYMBOLS;
    public readonly int $STRIP_TAGS;

    /**
     * @param array<string, mixed> $args Flag map from {@see SubFixerTaskOptionsMapper::map()}.
     *                                   Empty, the default, yields the documented defaults.
     */
    public function __construct(array $args = [])
    {
        // A master switch covers its parts, so a part reads as off while its master is off.
        // SubFixerTaskOptionsMapper::MASTER_SWITCHES lists the masters, and FixMasterSwitchTest
        // holds every step to them.
        $this->MODIFY_LINES_ENABLED = (bool) ($args['modify-lines'] ?? 1);
        $modify = $this->MODIFY_LINES_ENABLED;

        // On by default, so the fallback is 1.
        $this->MOVE_SDH_UP_ENABLED = (bool) ($args['move-sdh-up'] ?? 1);
        $this->MOVE_LYRICS_UP_ENABLED = (bool) ($args['move-lyrics-up'] ?? 1);
        $this->SPLIT_LONG_LINES_ENABLED = $modify && (bool) ($args['split-long-lines'] ?? 1);
        $this->BREAK_LONG_LINES_ENABLED = (bool) ($args['break-long-lines'] ?? 1);
        $this->SPLIT_MUSIC_LINES_ENABLED = $modify && (bool) ($args['split-music-lines'] ?? 1);
        $this->SPLIT_SDH_LINES_ENABLED = $modify && (bool) ($args['split-sdh-lines'] ?? 1);
        $this->BRING_UNCROWDED_DOWN_ENABLED = (bool) ($args['bring-uncrowded-down'] ?? 1);
        $this->MERGE_TOO_FAST_ENABLED = $modify && (bool) ($args['merge-too-fast'] ?? 1);
        $this->MERGE_OVERLAPPING_ENABLED = $modify && (bool) ($args['merge-overlapping'] ?? 1);
        $this->MERGE_REPEATING_LINES_ENABLED = $modify && (bool) ($args['merge-repeating-lines'] ?? 1);
        $this->EXTEND_SHORT_LINES_ENABLED = (bool) ($args['extend-short-lines'] ?? 1);
        $this->JOIN_SHORT_LINES_ENABLED = (bool) ($args['join-short-lines'] ?? 1);
        $this->OTHER_LYRIC_MARKERS_ENABLED = (bool) ($args['other-lyric-markers'] ?? 1);
        $this->NORMALIZE_TEXT_ENABLED = (bool) ($args['normalize-text'] ?? 1);
        $this->RESTYLE_TEXT_ENABLED = (bool) ($args['restyle-text'] ?? 1);
        $this->REPAIR_TIMING_ENABLED = (bool) ($args['repair-timing'] ?? 1);

        // The exclusive mode merges duplicates alone, so it is a part of Merge Duplicate Cues.
        $this->ONLY_MERGE_DUPLICATE = $this->MERGE_REPEATING_LINES_ENABLED && (bool) ($args['only-merge-duplicate'] ?? 0);

        // Off by default, so the fallback is 0.
        $this->EQUALS_TO_NOTES_ENABLED = (bool) ($args['equals-to-notes'] ?? 0);
        $this->REMOVE_CHINESE_CHARACTERS_ENABLED = (bool) ($args['remove-chinese-characters'] ?? 0);
        $this->PARENTHESIS_TO_SDH_ENABLED = (bool) ($args['parenthesis-to-sdh'] ?? 0);
        $this->ITALICS_TO_SDH_ENABLED = (bool) ($args['italics-to-sdh'] ?? 0);
        $this->REMOVE_TRANSLATOR_NOTES_ENABLED = (bool) ($args['remove-translator-notes'] ?? 0);
        $this->SHORTEN_LONG_DURATION_ENABLED = (bool) ($args['shorten-long-duration'] ?? 0);
        $this->JOIN_DIALOGUE_ENABLED = $this->JOIN_SHORT_LINES_ENABLED && (bool) ($args['join-dialogue'] ?? 0);
        $this->KEEP_LINE_BREAKS_ENABLED = $this->BREAK_LONG_LINES_ENABLED && (bool) ($args['keep-line-breaks'] ?? 0);
        $this->NO_OVERLAPS_ENABLED = (bool) ($args['no-overlaps'] ?? 0);


        $this->TARGET_CHAR_PER_SEC = (int) SubFixerTuning::read($args, 'target_chars_per_second');
        $this->SLOW_CHAR_PER_SEC = 10;
        $this->FAST_CHAR_PER_SEC = (int) SubFixerTuning::read($args, 'fast_chars_per_second');
        $this->TOO_FAST_CHAR_PER_SEC = (int) SubFixerTuning::read($args, 'too_fast_chars_per_second');
        $this->DO_NOT_SPLIT_PAST_CHAR_PER_SEC = (int) SubFixerTuning::read($args, 'split_max_chars_per_second');
        $this->MAX_LINE_LOOKAHEAD = 5;
        $this->GAP_BETWEEN_LINES = (int) SubFixerTuning::read($args, 'gap_between_lines_ms');

        $this->MERGE_OVER_CHAR_PER_SEC = (int) SubFixerTuning::read($args, 'merge_above_chars_per_second');
        $this->MERGE_OVER_CHAR_PER_SEC_FORCE = (int) SubFixerTuning::read($args, 'doubtful_merge_chars_per_second');
        $this->MERGE_MAX_GAP = (int) SubFixerTuning::read($args, 'merge_max_gap_ms');
        $this->MERGE_MIN_CHAR_REMOVE_BREAK = (int) SubFixerTuning::read($args, 'merge_two_rows_min_chars');
        $this->MERGE_MAX_CHAR_REMOVE_BREAK = (int) SubFixerTuning::read($args, 'merge_two_rows_max_chars');
        $this->MERGE_FORCE_CHAR_PER_SEC_DIFF = (int) SubFixerTuning::read($args, 'doubtful_merge_gain');

        $this->SPLIT_UNDER_CHAR_PER_SEC = (int) SubFixerTuning::read($args, 'slow_split_chars_per_second');
        $this->SPLIT_UNDER_CHAR_PER_SEC_OVER_CHARS = (int) SubFixerTuning::read($args, 'slow_split_chars');
        $this->TOO_MANY_CHARS_SPLIT = (int) SubFixerTuning::read($args, 'split_above_chars');
        $this->TOO_MANY_CHARS_FORCE_SPLIT = (int) SubFixerTuning::read($args, 'forced_split_chars');
        $this->TOO_MANY_CHARS_IN_BREAK_SPLIT = (int) SubFixerTuning::read($args, 'split_row_chars');
        $this->TOO_MANY_CHARS_IN_BREAK_FORCE_SPLIT = 50;
        $this->TOO_MANY_CHARS_BREAK = (int) SubFixerTuning::read($args, 'wrap_above_chars');
        // A row longer than the wrap length is wrapped even in a cue of several rows, so the
        // wrap length is the one limit on a row, as Wrap Length Threshold says.
        $this->TOO_MANY_CHARS_IN_BREAK_FORCE_BREAK = $this->TOO_MANY_CHARS_BREAK;
        $this->TOO_MANY_CHARS_FORCE_BREAK = (int) SubFixerTuning::read($args, 'forced_wrap_chars');

        $this->MAX_CHAR_UNBREAK = (int) SubFixerTuning::read($args, 'unwrap_below_chars');
        $this->ABSOLUTE_MIN_CHAR_SPLIT = (int) SubFixerTuning::read($args, 'shortest_split_part_chars');
        $this->MIN_CHAR_SPLIT = (int) SubFixerTuning::read($args, 'split_part_chars');
        $this->MIN_CHAR_BREAK = (int) SubFixerTuning::read($args, 'shortest_wrap_row_chars');
        $this->MIN_RATIO_BREAK = (float) SubFixerTuning::read($args, 'wrap_balance_ratio');
        $this->MIN_RATIO_FORCE_SPLIT = 0.40; // decimal percent
        $this->MIN_RATIO_MIN_CHARS_FORCE_SPLIT = 50;
        $this->MIN_RATIO_FORCE_BREAK = 0.40; // decimal percent
        $this->MIN_RATIO_TOP_HEAVY = (float) SubFixerTuning::read($args, 'top_heavy_ratio');
        $this->MIN_RATIO_MIN_CHARS_FORCE_BREAK = 50;
        $this->LYRICS_DURATION_PADDING = (int) SubFixerTuning::read($args, 'lyrics_padding_ms');
        $this->MINIMUM_DURATION = (int) SubFixerTuning::read($args, 'min_duration_ms');
        $this->MAX_DURATION = (int) SubFixerTuning::read($args, 'max_duration_ms');
        $this->MAX_DURATION_MUSIC = (int) SubFixerTuning::read($args, 'max_lyrics_duration_ms');
        $this->AN8_CHAR_PER_SEC_ALLOWANCE = 3;
        $this->MIN_OVERLAPPING_MOVE_UP = (int) SubFixerTuning::read($args, 'top_overlap_ms');

        $this->SPLIT_MERGE_MAX_GAP = (int) SubFixerTuning::read($args, 'duplicate_merge_gap_ms');
        $this->DASH_DIALOG_STYLE = "- ";
        $this->COLUMN_WIDTH = 38;

        $this->STRIP_KEEP_NOTES = 1;
        $this->STRIP_KEEP_SYMBOLS = 2;
        $this->STRIP_TAGS = 3;
    }
}
