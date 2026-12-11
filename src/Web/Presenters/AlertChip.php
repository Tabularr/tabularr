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
 * tooltip is `note()`, which a keyboard reaches to read the tooltip and which has no hover. Both
 * are labels that only report, so both are badges.
 *
 * An alert that does something when clicked, such as opening the step of Edit Subtitles that fixes
 * what it found, is `action()`, in the row of New Subtitles and in the strip of Edit Subtitles alike:
 * a button with a button's classes, corner, hover, and focus, which keeps its tone's wash, edge, and
 * text, so it still reads as an alert. A faded action, which the row of New Subtitles gives a
 * check against the speech that found nothing to change, draws its text and its edge lighter but
 * keeps a button's fill, pointer, and hover, so it never looks like an off button.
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
     * An alert that is a button in its tone, which opens something, with its tooltip, which says
     * what it opens. A screen reader reads the label and the tooltip as the button's name.
     *
     * @param array<string, string|true> $attributes What the button does, such as its `data-action` and `data-step`.
     * @param bool $faded whether the button draws its text and its edge lighter, for an alert that leaves nothing to do
     */
    public static function action(string $label, string $tooltip, BadgeTone $tone, array $attributes, ?Icon $icon = null, bool $faded = false): string
    {
        $toneClass = self::actionTone($tone);
        $html = '<button type="button" class="btn alert-chip-action alert-chip-action--opens' . ($toneClass === '' ? '' : ' ' . $toneClass) . ($faded ? ' alert-chip-action--faded' : '') . '"';
        foreach ([...$attributes, 'data-tooltip' => $tooltip, 'aria-label' => $label . '. ' . $tooltip] as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html . '>' . ($icon === null ? '' : $icon->html()) . ViewEscape::escape($label) . '</button>';
    }

    /**
     * The modifier that sets an alert button's tone, written out whole so the class guard can
     * read it. A neutral alert, and a tone no alert takes, is a plain button.
     */
    private static function actionTone(BadgeTone $tone): string
    {
        return match ($tone) {
            BadgeTone::Muted => 'alert-chip-action--muted',
            BadgeTone::Accent => 'alert-chip-action--accent',
            BadgeTone::Info => 'alert-chip-action--info',
            BadgeTone::Success => 'alert-chip-action--success',
            BadgeTone::Warning => 'alert-chip-action--warning',
            BadgeTone::Danger => 'alert-chip-action--danger',
            BadgeTone::Neutral, BadgeTone::Accent2, BadgeTone::AccentHighlight, BadgeTone::Data, BadgeTone::Overlay => '',
        };
    }
}
