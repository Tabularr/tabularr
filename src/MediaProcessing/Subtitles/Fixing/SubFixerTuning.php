<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Utils\NameMark;
use App\Core\Utils\Cast;

/**
 * The numeric SubFixer tunables a run can set.
 *
 * {@see SubFixerOptions} owns each default. {@see SubFixerTaskOptionsMapper} passes each task
 * option through, and {@see \App\Tasks\User\Subtitles\FixSubtitleFiles} lists {@see SCHEMA}.
 * `SubFixerTuningTest` holds the lists to the same keys and defaults.
 */
final class SubFixerTuning
{
    /**
     * Task option key => [pipeline flag, value type, default].
     *
     * @var array<string, array{0: string, 1: 'int'|'float', 2: int|float}>
     */
    public const array TUNABLES = [
        'target_chars_per_second' => ['target-chars-per-second', 'int', SubFixerOptions::DEFAULT_TARGET_CHAR_PER_SEC],
        'fast_chars_per_second' => ['fast-chars-per-second', 'int', SubFixerOptions::DEFAULT_FAST_CHAR_PER_SEC],
        'too_fast_chars_per_second' => ['too-fast-chars-per-second', 'int', SubFixerOptions::DEFAULT_TOO_FAST_CHAR_PER_SEC],
        'gap_between_lines_ms' => ['gap-between-lines-ms', 'int', SubFixerOptions::DEFAULT_GAP_BETWEEN_LINES],
        'min_duration_ms' => ['minimum-duration-ms', 'int', SubFixerOptions::DEFAULT_MINIMUM_DURATION],
        'max_duration_ms' => ['max-duration-ms', 'int', SubFixerOptions::DEFAULT_MAX_DURATION],
        'max_lyrics_duration_ms' => ['max-lyrics-duration-ms', 'int', SubFixerOptions::DEFAULT_MAX_DURATION_MUSIC],
        'lyrics_padding_ms' => ['lyrics-padding-ms', 'int', SubFixerOptions::DEFAULT_LYRICS_DURATION_PADDING],
        'merge_above_chars_per_second' => ['merge-above-chars-per-second', 'int', SubFixerOptions::DEFAULT_MERGE_OVER_CHAR_PER_SEC],
        'merge_max_gap_ms' => ['merge-max-gap-ms', 'int', SubFixerOptions::DEFAULT_MERGE_MAX_GAP],
        'doubtful_merge_chars_per_second' => ['doubtful-merge-chars-per-second', 'int', SubFixerOptions::DEFAULT_MERGE_OVER_CHAR_PER_SEC_FORCE],
        'doubtful_merge_gain' => ['doubtful-merge-gain', 'int', SubFixerOptions::DEFAULT_MERGE_FORCE_CHAR_PER_SEC_DIFF],
        'merge_two_rows_min_chars' => ['merge-two-rows-min-chars', 'int', SubFixerOptions::DEFAULT_MERGE_MIN_CHAR_REMOVE_BREAK],
        'merge_two_rows_max_chars' => ['merge-two-rows-max-chars', 'int', SubFixerOptions::DEFAULT_MERGE_MAX_CHAR_REMOVE_BREAK],
        'duplicate_merge_gap_ms' => ['duplicate-merge-gap-ms', 'int', SubFixerOptions::DEFAULT_SPLIT_MERGE_MAX_GAP],
        'split_above_chars' => ['split-above-chars', 'int', SubFixerOptions::DEFAULT_TOO_MANY_CHARS_SPLIT],
        'split_max_chars_per_second' => ['split-max-chars-per-second', 'int', SubFixerOptions::DEFAULT_DO_NOT_SPLIT_PAST_CHAR_PER_SEC],
        'forced_split_chars' => ['forced-split-chars', 'int', SubFixerOptions::DEFAULT_TOO_MANY_CHARS_FORCE_SPLIT],
        'slow_split_chars_per_second' => ['slow-split-chars-per-second', 'int', SubFixerOptions::DEFAULT_SPLIT_UNDER_CHAR_PER_SEC],
        'slow_split_chars' => ['slow-split-chars', 'int', SubFixerOptions::DEFAULT_SPLIT_UNDER_CHAR_PER_SEC_OVER_CHARS],
        'split_row_chars' => ['split-row-chars', 'int', SubFixerOptions::DEFAULT_TOO_MANY_CHARS_IN_BREAK_SPLIT],
        'split_part_chars' => ['split-part-chars', 'int', SubFixerOptions::DEFAULT_MIN_CHAR_SPLIT],
        'shortest_split_part_chars' => ['shortest-split-part-chars', 'int', SubFixerOptions::DEFAULT_ABSOLUTE_MIN_CHAR_SPLIT],
        'wrap_above_chars' => ['wrap-above-chars', 'int', SubFixerOptions::DEFAULT_TOO_MANY_CHARS_BREAK],
        'forced_wrap_chars' => ['forced-wrap-chars', 'int', SubFixerOptions::DEFAULT_TOO_MANY_CHARS_FORCE_BREAK],
        'unwrap_below_chars' => ['unwrap-below-chars', 'int', SubFixerOptions::DEFAULT_MAX_CHAR_UNBREAK],
        'shortest_wrap_row_chars' => ['shortest-wrap-row-chars', 'int', SubFixerOptions::DEFAULT_MIN_CHAR_BREAK],
        'wrap_balance_ratio' => ['wrap-balance-ratio', 'float', SubFixerOptions::DEFAULT_MIN_RATIO_BREAK],
        'top_heavy_ratio' => ['top-heavy-ratio', 'float', SubFixerOptions::DEFAULT_MIN_RATIO_TOP_HEAVY],
        'top_overlap_ms' => ['top-overlap-ms', 'int', SubFixerOptions::DEFAULT_MIN_OVERLAPPING_MOVE_UP],
    ];

    /**
     * The `#[Task]` defaults, spelled out because an attribute argument must be a constant
     * expression. They are the pipeline's own defaults except the wrap length, which is longer
     * for a task so that the task defaults wrap no row a subtitle from a disc or a streaming
     * service holds.
     *
     * @var array<string, int|float>
     */
    public const array DEFAULTS = [
        'target_chars_per_second' => SubFixerOptions::DEFAULT_TARGET_CHAR_PER_SEC,
        'fast_chars_per_second' => SubFixerOptions::DEFAULT_FAST_CHAR_PER_SEC,
        'too_fast_chars_per_second' => SubFixerOptions::DEFAULT_TOO_FAST_CHAR_PER_SEC,
        'gap_between_lines_ms' => SubFixerOptions::DEFAULT_GAP_BETWEEN_LINES,
        'min_duration_ms' => SubFixerOptions::DEFAULT_MINIMUM_DURATION,
        'max_duration_ms' => SubFixerOptions::DEFAULT_MAX_DURATION,
        'max_lyrics_duration_ms' => SubFixerOptions::DEFAULT_MAX_DURATION_MUSIC,
        'lyrics_padding_ms' => SubFixerOptions::DEFAULT_LYRICS_DURATION_PADDING,
        'merge_above_chars_per_second' => SubFixerOptions::DEFAULT_MERGE_OVER_CHAR_PER_SEC,
        'merge_max_gap_ms' => SubFixerOptions::DEFAULT_MERGE_MAX_GAP,
        'doubtful_merge_chars_per_second' => SubFixerOptions::DEFAULT_MERGE_OVER_CHAR_PER_SEC_FORCE,
        'doubtful_merge_gain' => SubFixerOptions::DEFAULT_MERGE_FORCE_CHAR_PER_SEC_DIFF,
        'merge_two_rows_min_chars' => SubFixerOptions::DEFAULT_MERGE_MIN_CHAR_REMOVE_BREAK,
        'merge_two_rows_max_chars' => SubFixerOptions::DEFAULT_MERGE_MAX_CHAR_REMOVE_BREAK,
        'duplicate_merge_gap_ms' => SubFixerOptions::DEFAULT_SPLIT_MERGE_MAX_GAP,
        'split_above_chars' => SubFixerOptions::DEFAULT_TOO_MANY_CHARS_SPLIT,
        'split_max_chars_per_second' => SubFixerOptions::DEFAULT_DO_NOT_SPLIT_PAST_CHAR_PER_SEC,
        'forced_split_chars' => SubFixerOptions::DEFAULT_TOO_MANY_CHARS_FORCE_SPLIT,
        'slow_split_chars_per_second' => SubFixerOptions::DEFAULT_SPLIT_UNDER_CHAR_PER_SEC,
        'slow_split_chars' => SubFixerOptions::DEFAULT_SPLIT_UNDER_CHAR_PER_SEC_OVER_CHARS,
        'split_row_chars' => SubFixerOptions::DEFAULT_TOO_MANY_CHARS_IN_BREAK_SPLIT,
        'split_part_chars' => SubFixerOptions::DEFAULT_MIN_CHAR_SPLIT,
        'shortest_split_part_chars' => SubFixerOptions::DEFAULT_ABSOLUTE_MIN_CHAR_SPLIT,
        'wrap_above_chars' => SubFixerOptions::DEFAULT_TASK_TOO_MANY_CHARS_BREAK,
        'forced_wrap_chars' => SubFixerOptions::DEFAULT_TOO_MANY_CHARS_FORCE_BREAK,
        'unwrap_below_chars' => SubFixerOptions::DEFAULT_MAX_CHAR_UNBREAK,
        'shortest_wrap_row_chars' => SubFixerOptions::DEFAULT_MIN_CHAR_BREAK,
        'wrap_balance_ratio' => SubFixerOptions::DEFAULT_MIN_RATIO_BREAK,
        'top_heavy_ratio' => SubFixerOptions::DEFAULT_MIN_RATIO_TOP_HEAVY,
        'top_overlap_ms' => SubFixerOptions::DEFAULT_MIN_OVERLAPPING_MOVE_UP,
    ];

    /**
     * The Run Task panel fields, folded under the heading of the fixes each one tunes.
     *
     * @var list<array<string, mixed>>
     */
    public const array SCHEMA = [
        ['key' => 'target_chars_per_second', 'type' => 'number', 'label' => 'Target Reading Speed', 'description' => 'Each line\'s ideal time on screen is its length read at this speed. A lower speed gives every line more time, and merging and lengthening aim for that time.', 'min' => 1, 'unit' => 'chars/s', 'heading' => 'Reading Speed', 'folded' => true],
        ['key' => 'fast_chars_per_second', 'type' => 'number', 'label' => 'Fast Speed Threshold', 'description' => 'Lines faster than this are counted as fast in the run log.', 'min' => 1, 'unit' => 'chars/s', 'heading' => 'Reading Speed', 'folded' => true],
        ['key' => 'too_fast_chars_per_second', 'type' => 'number', 'label' => 'Unreadable Speed Threshold', 'description' => 'Lines faster than this are counted as too fast to read in the run log.', 'min' => 1, 'unit' => 'chars/s', 'heading' => 'Reading Speed', 'folded' => true],
        ['key' => 'gap_between_lines_ms', 'type' => 'number', 'label' => 'Gap Between Cues', 'description' => 'A lengthened or merged line ends at least this long before the next line starts.', 'min' => 0, 'unit' => 'ms', 'heading' => 'Reading Speed', 'folded' => true],
        ['key' => 'min_duration_ms', 'type' => 'number', 'label' => 'Minimum Cue Duration', 'description' => 'No line\'s ideal time on screen is shorter than this, however short its text.', 'min' => 0, 'unit' => 'ms', 'heading' => 'Timing', 'folded' => true],
        ['key' => 'max_duration_ms', 'type' => 'number', 'label' => 'Maximum Cue Duration', 'description' => 'A line shown longer than this is reported, and ' . NameMark::OPEN . 'Limit Cue Duration' . NameMark::CLOSE . ' cuts it to this.', 'min' => 1000, 'unit' => 'ms', 'heading' => 'Timing', 'folded' => true],
        ['key' => 'max_lyrics_duration_ms', 'type' => 'number', 'label' => 'Maximum Lyrics Duration', 'description' => 'Lyrics longer than this are reported, and ' . NameMark::OPEN . 'Limit Cue Duration' . NameMark::CLOSE . ' shortens them to this duration. Lyrics stay on screen while they are sung.', 'min' => 1000, 'unit' => 'ms', 'heading' => 'Timing', 'folded' => true],
        ['key' => 'lyrics_padding_ms', 'type' => 'number', 'label' => 'Extra Lyrics Time', 'description' => 'Lyrics get this much more time than their length needs at the target reading speed.', 'min' => 0, 'unit' => 'ms', 'heading' => 'Timing', 'folded' => true],
        ['key' => 'merge_above_chars_per_second', 'type' => 'number', 'label' => 'Merge Speed Threshold', 'description' => NameMark::OPEN . 'Merge Fast Cues' . NameMark::CLOSE . ' considers a pair of lines when either one reads faster than this.', 'min' => 1, 'unit' => 'chars/s', 'heading' => 'Merging', 'folded' => true],
        ['key' => 'merge_max_gap_ms', 'type' => 'number', 'label' => 'Maximum Fast Merge Gap', 'description' => 'Two lines further apart than this are never merged for speed.', 'min' => 0, 'unit' => 'ms', 'heading' => 'Merging', 'folded' => true],
        ['key' => 'doubtful_merge_chars_per_second', 'type' => 'number', 'label' => 'Doubtful Merge Speed', 'description' => 'A merge the rules count as doubtful happens only when the first line reads faster than this.', 'min' => 1, 'unit' => 'chars/s', 'heading' => 'Merging', 'folded' => true],
        ['key' => 'doubtful_merge_gain', 'type' => 'number', 'label' => 'Doubtful Merge Speed Gain', 'description' => 'A doubtful merge is dropped unless it changes the reading speed by at least this much.', 'min' => 0, 'unit' => 'chars/s', 'heading' => 'Merging', 'folded' => true],
        ['key' => 'merge_two_rows_min_chars', 'type' => 'number', 'label' => 'Two-Row Merge Minimum Length', 'description' => 'Merged lines keep a row each when both are at least this long. Otherwise they share one row.', 'min' => 0, 'unit' => 'characters', 'heading' => 'Merging', 'folded' => true],
        ['key' => 'merge_two_rows_max_chars', 'type' => 'number', 'label' => 'Two-Row Merge Maximum Length', 'description' => 'Merged lines keep a row each when neither is longer than this. Otherwise they share one row.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Merging', 'folded' => true],
        ['key' => 'duplicate_merge_gap_ms', 'type' => 'number', 'label' => 'Maximum Duplicate Merge Gap', 'description' => NameMark::OPEN . 'Merge Duplicate Cues' . NameMark::CLOSE . ' joins repeated lines no further apart than this.', 'min' => 0, 'unit' => 'ms', 'heading' => 'Merging', 'folded' => true],
        ['key' => 'split_above_chars', 'type' => 'number', 'label' => 'Split Length Threshold', 'description' => 'A line longer than this can split at a suitable text break if it stays below the split speed limit.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Splitting', 'folded' => true],
        ['key' => 'split_max_chars_per_second', 'type' => 'number', 'label' => 'Split Speed Limit', 'description' => 'Faster lines usually stay together, since each part would get less time. Forced splitting can override this limit.', 'min' => 1, 'unit' => 'chars/s', 'heading' => 'Splitting', 'folded' => true],
        ['key' => 'forced_split_chars', 'type' => 'number', 'label' => 'Forced Split Length', 'description' => 'Splitting ignores the speed limit beyond this length but still requires a suitable text break.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Splitting', 'folded' => true],
        ['key' => 'slow_split_chars_per_second', 'type' => 'number', 'label' => 'Slow Split Speed', 'description' => 'A line slower than this and longer than ' . NameMark::OPEN . 'Slow Split Length' . NameMark::CLOSE . ' is split, since it has time for two.', 'min' => 1, 'unit' => 'chars/s', 'heading' => 'Splitting', 'folded' => true],
        ['key' => 'slow_split_chars', 'type' => 'number', 'label' => 'Slow Split Length', 'description' => 'A slow line longer than this is split. ' . NameMark::OPEN . 'Slow Split Speed' . NameMark::CLOSE . ' sets what counts as slow.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Splitting', 'folded' => true],
        ['key' => 'split_row_chars', 'type' => 'number', 'label' => 'Row Length to Split', 'description' => 'A line on several rows is split when its longest row is longer than this.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Splitting', 'folded' => true],
        ['key' => 'split_part_chars', 'type' => 'number', 'label' => 'Minimum Split Part Length', 'description' => 'A split is made only when each part is longer than this, unless the split is forced.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Splitting', 'folded' => true],
        ['key' => 'shortest_split_part_chars', 'type' => 'number', 'label' => 'Forced Split Part Minimum', 'description' => 'No split leaves a part shorter than this, even a forced one.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Splitting', 'folded' => true],
        ['key' => 'wrap_above_chars', 'type' => 'number', 'label' => 'Wrap Length Threshold', 'description' => 'A one-row line longer than this is wrapped onto two rows, and a wrap leaves no row longer than this.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Wrapping', 'folded' => true],
        ['key' => 'forced_wrap_chars', 'type' => 'number', 'label' => 'Forced Wrap Length', 'description' => 'A line longer than this is rewrapped even when it already has rows.', 'min' => 1, 'unit' => 'characters', 'heading' => 'Wrapping', 'folded' => true],
        ['key' => 'unwrap_below_chars', 'type' => 'number', 'label' => 'Unwrap Length Threshold', 'description' => 'A line on several rows with fewer characters than this is joined onto one row, except where a break between speakers or before a sound description should stay.', 'min' => 0, 'unit' => 'characters', 'heading' => 'Wrapping', 'folded' => true],
        ['key' => 'shortest_wrap_row_chars', 'type' => 'number', 'label' => 'Minimum Wrapped Row Length', 'description' => 'A wrap is not made when it leaves a row shorter than this.', 'min' => 0, 'unit' => 'characters', 'heading' => 'Wrapping', 'folded' => true],
        ['key' => 'wrap_balance_ratio', 'type' => 'number', 'label' => 'Minimum Row Balance', 'description' => 'A line is rewrapped when its shorter row is less than this share of its longer row, and a new wrap must be at least this balanced.', 'min' => 0.0, 'max' => 1.0, 'step' => 0.05, 'unit' => 'of the longer row', 'heading' => 'Wrapping', 'folded' => true],
        ['key' => 'top_heavy_ratio', 'type' => 'number', 'label' => 'Minimum Bottom Row Share', 'description' => 'A wrap whose bottom row is less than this share of its top row is top heavy and is not used.', 'min' => 0.0, 'max' => 1.0, 'step' => 0.05, 'unit' => 'of the top row', 'heading' => 'Wrapping', 'folded' => true],
        ['key' => 'top_overlap_ms', 'type' => 'number', 'label' => 'Top Cue Overlap Threshold', 'description' => 'A line at the top that overlaps its neighbor by more than this stays at the top rather than being lowered.', 'min' => 0, 'unit' => 'ms', 'heading' => 'Placement', 'folded' => true],
    ];

    /**
     * The flag map entries for the tunables a run set. A missing or non-numeric value is
     * left out, so {@see SubFixerOptions} keeps its default.
     *
     * @param array<string, mixed> $taskOptions
     * @return array<string, int|float>
     */
    public static function flagsFrom(array $taskOptions): array
    {
        $flags = [];
        foreach (self::TUNABLES as $key => [$flag, $type, $default]) {
            if (!array_key_exists($key, $taskOptions) || !is_numeric($taskOptions[$key])) {
                continue;
            }
            $flags[$flag] = $type === 'float'
                ? Cast::toFloat($taskOptions[$key], (float) $default)
                : Cast::toInt($taskOptions[$key], (int) $default);
        }
        return $flags;
    }

    /**
     * One tunable read from a flag map, or its default when the flag is absent or
     * not a number.
     *
     * @param array<string, mixed> $args
     */
    public static function read(array $args, string $key): int|float
    {
        [$flag, $type, $default] = self::TUNABLES[$key];
        $value = $args[$flag] ?? null;
        if (!is_numeric($value)) {
            return $default;
        }
        return $type === 'float' ? (float) $value : (int) $value;
    }
}
