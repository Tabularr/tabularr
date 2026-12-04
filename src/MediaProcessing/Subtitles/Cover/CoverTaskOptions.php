<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

use App\Core\Utils\Cast;

/**
 * Reads the cover options of a task run into the engine's inputs.
 *
 * Every key starts with `cover_`, so none collides with a Fix key in the same option set.
 * {@see DEFAULTS} holds the values the engine classes default to, and a missing key takes
 * its default. `CoverTaskOptionsTest` holds the two equal.
 */
final class CoverTaskOptions
{
    public const string FIX_FIRST = 'cover_fix_first';
    public const string START_EARLIER = 'cover_start_earlier_ms';
    public const string END_LATER = 'cover_end_later_ms';
    public const string CLOSE_GAPS = 'cover_close_gaps';
    public const string CLOSE_GAPS_UP_TO = 'cover_close_gaps_up_to_ms';
    public const string GAP_LEFT = 'cover_gap_left_ms';
    public const string INCLUDE_TOP_LINES = 'cover_include_top_lines';
    public const string LINE_PADDING = 'cover_line_padding';
    public const string PADDING_WIDTH = 'cover_padding_width';
    public const string FONT = 'cover_font';
    public const string FONT_SIZE = 'cover_font_size';
    public const string BOLD = 'cover_bold';
    public const string BOX_PADDING = 'cover_box_padding';
    public const string BOX_COLOR = 'cover_box_color';
    public const string BOX_OPACITY = 'cover_box_opacity';
    public const string TEXT_COLOR = 'cover_text_color';
    public const string BOTTOM_MARGIN = 'cover_bottom_margin';
    public const string KEEP_ORIGINAL = 'cover_keep_original';

    /** The most no-break spaces a line takes on each side. */
    public const int PADDING_WIDTH_MAX = 4;

    /** The longest a timing step reaches, in milliseconds. */
    public const int TIMING_MAX_MS = 5000;

    /** The measured cover, as the engine classes default to it. */
    public const array DEFAULTS = [
        self::FIX_FIRST         => true,
        self::START_EARLIER     => 200,
        self::END_LATER         => 200,
        self::CLOSE_GAPS        => true,
        self::CLOSE_GAPS_UP_TO  => 1000,
        self::GAP_LEFT          => 0,
        self::INCLUDE_TOP_LINES => false,
        self::LINE_PADDING      => true,
        self::PADDING_WIDTH     => 1,
        self::FONT              => 'Arial',
        self::FONT_SIZE         => 20,
        self::BOLD              => true,
        self::BOX_PADDING       => 3,
        self::BOX_COLOR         => '#000000',
        self::BOX_OPACITY       => 100,
        self::TEXT_COLOR        => '#FFFFFF',
        self::BOTTOM_MARGIN     => 26,
        self::KEEP_ORIGINAL     => true,
    ];

    /** @param array<string, mixed> $options */
    public static function fixFirst(array $options): bool
    {
        return self::bool($options, self::FIX_FIRST);
    }

    /** @param array<string, mixed> $options */
    public static function keepOriginal(array $options): bool
    {
        return self::bool($options, self::KEEP_ORIGINAL);
    }

    /** @param array<string, mixed> $options */
    public static function timing(array $options): CoverTimingOptions
    {
        return new CoverTimingOptions(
            startEarlierMs: self::int($options, self::START_EARLIER),
            endLaterMs: self::int($options, self::END_LATER),
            closeGaps: self::bool($options, self::CLOSE_GAPS),
            closeGapsUpToMs: self::int($options, self::CLOSE_GAPS_UP_TO),
            gapLeftMs: self::int($options, self::GAP_LEFT),
            includeTopLines: self::bool($options, self::INCLUDE_TOP_LINES),
        );
    }

    /** @param array<string, mixed> $options */
    public static function text(array $options): CoverTextOptions
    {
        return new CoverTextOptions(
            linePadding: self::bool($options, self::LINE_PADDING),
            paddingWidth: self::int($options, self::PADDING_WIDTH),
        );
    }

    /** @param array<string, mixed> $options */
    public static function style(array $options): CoverBoxStyle
    {
        return new CoverBoxStyle(
            font: trim(self::string($options, self::FONT)),
            fontSize: Cast::toFloat($options[self::FONT_SIZE] ?? null, (float) self::DEFAULTS[self::FONT_SIZE]),
            bold: self::bool($options, self::BOLD),
            boxPadding: Cast::toFloat($options[self::BOX_PADDING] ?? null, (float) self::DEFAULTS[self::BOX_PADDING]),
            boxColor: trim(self::string($options, self::BOX_COLOR)),
            boxOpacity: self::int($options, self::BOX_OPACITY),
            textColor: trim(self::string($options, self::TEXT_COLOR)),
            bottomMargin: self::int($options, self::BOTTOM_MARGIN),
        );
    }

    /** @param array<string, mixed> $options */
    private static function bool(array $options, string $key): bool
    {
        $default = (bool) self::DEFAULTS[$key];

        return Cast::toBool($options[$key] ?? null, $default);
    }

    /**
     * A whole number of at least zero, so no step runs backwards.
     *
     * @param array<string, mixed> $options
     */
    private static function int(array $options, string $key): int
    {
        return max(0, Cast::toInt($options[$key] ?? null, (int) self::DEFAULTS[$key]));
    }

    /** @param array<string, mixed> $options */
    private static function string(array $options, string $key): string
    {
        return Cast::toString($options[$key] ?? null, (string) self::DEFAULTS[$key]);
    }
}
