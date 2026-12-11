<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The alert chip, which draws every chip of the Alerts column of New Subtitles and of the strip of
 * Edit Subtitles that repeats a row's alerts.
 *
 * A chip is a badge in its tone with the `alert-chip` class of `badge.css`, which makes it as
 * tall as a button of the cell, `btn alert-chip-action`, with the same padding, so a line of chips
 * and buttons is as tall as each of them and a cell that wraps lines its second line up with its
 * first. The chip is the element that carries the tooltip, never a badge inside a wrapper, because
 * a wrapper set the badge on its own line of text, lower than a chip beside it.
 *
 * A chip that only names a state, such as Checked, is `state()`. A chip whose sentence is in its
 * tooltip is `note()`, which a keyboard reaches to read the tooltip and which has no hover. A chip
 * that opens something, such as the step of Edit Subtitles that fixes what the alert found, is
 * `opener()`, a button that takes the hover of the buttons beside it.
 */
final readonly class AlertChip
{
    /** A chip that names a state, such as Checked, with no tooltip. */
    public static function state(string $label, BadgeTone $tone): string
    {
        return Badge::html($label, $tone, extra: 'alert-chip');
    }

    /**
     * A chip that shows its whole sentence in its tooltip and opens nothing. A screen reader reads
     * the label and the sentence as the chip's name.
     */
    public static function note(string $label, string $sentence, BadgeTone $tone, ?Icon $icon = null): string
    {
        return Badge::html($label, $tone, icon: $icon, attributes: [
            'data-tooltip' => $sentence,
            'tabindex' => '0',
            'role' => 'img',
            'aria-label' => $label . '. ' . $sentence,
        ], extra: 'alert-chip');
    }

    /**
     * A chip that is a button which opens something, with its tooltip, which says what it opens.
     * A screen reader reads the label and the tooltip as the button's name.
     *
     * @param array<string, string|true> $attributes What the button does, such as its `data-action` and `data-step`.
     */
    public static function opener(string $label, string $tooltip, BadgeTone $tone, array $attributes, ?Icon $icon = null): string
    {
        return Badge::html($label, $tone, icon: $icon, attributes: [
            'type' => 'button',
            ...$attributes,
            'data-tooltip' => $tooltip,
            'aria-label' => $label . '. ' . $tooltip,
        ], extra: 'alert-chip alert-chip--opens', tag: 'button');
    }
}
