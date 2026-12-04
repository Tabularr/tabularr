<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * A description that explains each option of a field in a bulleted list, one sentence per
 * option that opens with its name.
 *
 * It renders inside a row's `settings-row-desc`, `modal-form-desc` or `option-row-desc` and
 * writes only phrasing elements, so it is valid inside a `<p>`. The list and its lines carry
 * list roles, so a screen reader hears a list. A list of more than FOLD_AFTER options shows its
 * first SHOWN_WHEN_FOLDED lines and a button that opens the rest, which `app/option-lines` wires.
 * `SettingsSearchIndex` reads a call's literal arguments from the view source, so a Settings row
 * passes its text as literals.
 *
 * {@see self::listHtml()} draws a plain list the same way, for a description that names several
 * things that are each longer than a few words, which a sentence would join with commas.
 */
final readonly class OptionLines
{
    /** A list longer than this folds. */
    public const int FOLD_AFTER = 3;

    /** The lines a folded list shows before its button. */
    public const int SHOWN_WHEN_FOLDED = 2;

    /**
     * The lead sentence, then one line per option. Both take words, never markup.
     *
     * @param string                $lead  What the field does, or '' for none.
     * @param array<string, string> $lines Each option's name and its effect, which reads on from the name.
     */
    public static function html(string $lead, array $lines): string
    {
        $folds = count($lines) > self::FOLD_AFTER;
        $html = '<span class="option-lines">';
        if ($lead !== '') {
            $html .= '<span class="option-lines__lead">' . ViewEscape::escape($lead) . '</span>';
        }

        $html .= '<span class="option-lines__list" role="list">';
        $index = 0;
        foreach ($lines as $name => $effect) {
            $html .= '<span class="option-lines__line" role="listitem"' . ($folds && $index >= self::SHOWN_WHEN_FOLDED ? ' hidden' : '') . '>'
                . '<span class="option-name">' . ViewEscape::escape((string) $name) . '</span> '
                . '<span class="option-lines__effect">' . ViewEscape::escape($effect) . '</span>'
                . '</span>';
            $index++;
        }
        $html .= '</span>';

        if ($folds) {
            $more = count($lines) - self::SHOWN_WHEN_FOLDED;
            $html .= '<button type="button" class="btn btn--link option-lines__more" data-action="option-lines.open"'
                . ' aria-label="Show ' . $more . ' more options">'
                . $more . ' More<i class="fa-solid fa-chevron-down" aria-hidden="true"></i>'
                . '</button>';
        }

        return $html . '</span>';
    }

    /**
     * A lead that ends in a colon, one line for each item, and the sentences that follow the list.
     * All three take words, never markup, and the list never folds, because its items are one
     * thought that the lead opens.
     *
     * @param string       $lead  The words the items read on from, such as "Needed to:".
     * @param list<string> $items Each item, without a period.
     * @param string       $after What the description says after the list, or '' for nothing.
     */
    public static function listHtml(string $lead, array $items, string $after = ''): string
    {
        $html = '<span class="option-lines"><span class="option-lines__lead">' . ViewEscape::escape($lead) . '</span>'
            . '<span class="option-lines__list" role="list">';
        foreach ($items as $item) {
            $html .= '<span class="option-lines__line" role="listitem">' . ViewEscape::escape($item) . '</span>';
        }
        $html .= '</span>';
        if ($after !== '') {
            $html .= '<span class="option-lines__after">' . ViewEscape::escape($after) . '</span>';
        }

        return $html . '</span>';
    }
}
