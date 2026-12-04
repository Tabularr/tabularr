<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The progress bar, a track filled to a share.
 *
 * Every bar a view draws comes from here, and `app/progress` is the twin for the ones a
 * script builds. Both follow the progress catalog entry in docs/STYLE_GUIDELINES.md.
 */
final readonly class Progress
{
    /**
     * A bar with one fill. An attribute whose value is `true` is written bare.
     *
     * @param float                      $percent        The share, clamped to 0 through 100.
     * @param bool                       $small          The 4px size for a dense row, a card or a chip.
     * @param ProgressTone               $tone           The fill's color.
     * @param bool                       $busy           The sweep for a run that has not started.
     * @param array<string, string|true> $attributes     The track's own attributes, such as a role.
     * @param array<string, string|true> $fillAttributes The fill's attributes, such as a script hook.
     * @param string                     $extra          Further classes on the track, such as a hook.
     */
    public static function html(
        float $percent,
        bool $small = false,
        ProgressTone $tone = ProgressTone::Accent,
        bool $busy = false,
        array $attributes = [],
        array $fillAttributes = [],
        string $extra = '',
    ): string {
        $modifier = $tone->modifier();
        $classes = self::trackClasses($small, $extra)
            . ($modifier === '' ? '' : ' ' . $modifier)
            . ($busy ? ' progress--busy' : '');

        return '<div class="' . ViewEscape::escape($classes) . '"' . self::attributes($attributes) . '>'
            . '<div class="progress__fill" style="width: ' . self::width($percent) . '%"'
            . self::attributes($fillAttributes) . '></div></div>';
    }

    /**
     * A bar split into segments, one per part of a whole. A segment's color is data: its
     * class sets `--progress-color` or a background, or its `color` is a CSS color value.
     *
     * @param list<array{class?: string, color?: string, percent: float}> $segments The parts, in order.
     * @param bool                                                        $small      The 4px size.
     * @param array<string, string|true>                                  $attributes The track's own attributes.
     * @param string                                                      $extra      Further classes on the track.
     */
    public static function segments(
        array $segments,
        bool $small = false,
        array $attributes = [],
        string $extra = '',
    ): string {
        $html = '<div class="' . ViewEscape::escape(self::trackClasses($small, $extra)) . '"' . self::attributes($attributes) . '>';
        foreach ($segments as $segment) {
            $color = $segment['color'] ?? '';
            $html .= '<div class="' . ViewEscape::escape(trim('progress__segment ' . ($segment['class'] ?? ''))) . '"'
                . ' style="' . ViewEscape::escape(($color === '' ? '' : '--progress-color: ' . $color . '; ')
                    . 'width: ' . self::width($segment['percent']) . '%') . '"></div>';
        }

        return $html . '</div>';
    }

    private static function trackClasses(bool $small, string $extra): string
    {
        return 'progress' . ($small ? ' progress--sm' : '') . ($extra === '' ? '' : ' ' . $extra);
    }

    private static function width(float $percent): string
    {
        $clamped = max(0.0, min(100.0, $percent));

        return rtrim(rtrim(number_format($clamped, 2, '.', ''), '0'), '.');
    }

    /** @param array<string, string|true> $attributes */
    private static function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html;
    }
}
