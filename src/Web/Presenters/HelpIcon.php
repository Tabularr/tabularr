<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The thin ring beside a control whose help is longer than a hover holds.
 *
 * app/tooltip.js opens its popover after a short delay on a hover, at once on a keyboard focus,
 * and pinned open by a click. Help a hover holds is a `data-tooltip` on the control itself, and
 * {@see ControlHelp} picks between the two for text the app assembles.
 *
 * It renders no `title`. A native title arrives after the browser's own delay, in the
 * browser's font, on one unstyled line, and a keyboard never reaches it.
 */
final readonly class HelpIcon
{
    /**
     * The longest help a hover may carry, in characters.
     *
     * Past this it is not a tooltip, it is a paragraph someone has to read while holding a
     * pointer still, so it becomes a help icon or the row's own description line.
     * UiOptionLabelsAreNamesTest enforces it across the views and the JavaScript modules.
     */
    public const int MAX_HOVER_LENGTH = 100;

    /**
     * A button, and the hidden element holding the body it opens.
     *
     * The body stays in the markup rather than in the script, so the copy is read where
     * every other string in this tree is read, and app/tooltip.js clones it into the panel.
     * It is the button's next sibling and carries no id, because an id would have to be
     * unique across a page that assembles itself from partials HTMX fetches out of either
     * worker process. `data-help` on the button is a bare marker for the click delegation.
     *
     * It takes words, never markup, and escapes every one of them. A caller with a list
     * passes an array, and each entry goes on a line of its own. The wrapper is a `<span>`
     * rather than a `<p>` or a `<li>`, because an icon may sit inside a `<label>`, whose
     * content model is phrasing, and a block element there is lifted out of the label by the
     * parser. The icon is a button, because a click on anything that is not interactive
     * content in a label activates the label's own control.
     *
     * @param string               $heading The popover's own title, a noun phrase.
     * @param string|list<string>  $body    One paragraph, or one entry per line.
     */
    public static function popover(string $heading, string|array $body): string
    {
        $lines = is_string($body) ? [$body] : $body;
        $bodyHtml = count($lines) === 1
            ? ViewEscape::escape(trim($lines[0]))
            : implode('', array_map(
                static fn(string $line): string
                    => '<span class="help-popover-line">' . ViewEscape::escape(trim($line)) . '</span>',
                $lines,
            ));

        return '<button type="button" class="help-icon" data-help'
            . ' data-help-title="' . ViewEscape::escape($heading) . '"'
            . ' aria-expanded="false" aria-label="' . ViewEscape::escape($heading) . '">'
            . Icon::ControlHelp->html()
            . '</button>'
            . '<span data-help-body hidden>' . $bodyHtml . '</span>';
    }

    /**
     * A short form of a name, such as a tag group's letters, that opens the whole name on a hover,
     * a focus and a tap, where nobody can hover. It takes words and escapes them.
     *
     * @param string $class The feature's own class, which draws the button.
     * @param string $name  What the letters stand for, the popover's title.
     * @param string $label What a screen reader says.
     */
    public static function shortName(string $letters, string $name, string $label, string $body, string $class): string
    {
        return '<button type="button" class="' . ViewEscape::escape($class) . '" data-help'
            . ' data-help-title="' . ViewEscape::escape($name) . '"'
            . ' aria-expanded="false" aria-label="' . ViewEscape::escape($label) . '">' . ViewEscape::escape($letters) . '</button>'
            . '<span data-help-body hidden>' . ViewEscape::escape($body) . '</span>';
    }
}
