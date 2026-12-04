<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The state dot, a small round mark whose color names a state.
 *
 * Every dot a view draws comes from here, alone or inside a badge through `Badge::html()`.
 * The state dot catalog entry in docs/STYLE_GUIDELINES.md has the states.
 */
final readonly class StateDot
{
    /**
     * One dot. With a label it is an image that names its state, and without one it is
     * decoration beside a word that already does. An attribute whose value is `true` is
     * written bare.
     *
     * @param array<string, string|true> $attributes The dot's own attributes, such as `hidden`.
     * @param string                     $extra      Further classes on the dot, such as a hook.
     */
    public static function html(
        StateDotTone $tone = StateDotTone::Live,
        string $label = '',
        array $attributes = [],
        string $extra = '',
    ): string {
        $modifier = $tone->modifier();
        $html = '<span class="' . ViewEscape::escape('state-dot' . ($modifier === '' ? '' : ' ' . $modifier) . ($extra === '' ? '' : ' ' . $extra)) . '"';
        $html .= $label === ''
            ? ' aria-hidden="true"'
            : ' role="img" data-tooltip="' . ViewEscape::escape($label) . '" aria-label="' . ViewEscape::escape($label) . '"';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html . '></span>';
    }
}
