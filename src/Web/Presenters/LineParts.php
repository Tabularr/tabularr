<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The parts of one line, such as a size, a date, and a count, as a `<span>` each, for an element
 * that carries the `parts` class, which sets the parts apart by one gap rather than by a dot,
 * because a dot joins the parts it stands between while a space sets them apart.
 *
 * docs/STYLE_GUIDELINES.md "Parts of a line" states the rule, and `partsHtml()` in app/core is
 * its twin in a script. A part that is empty is left out, so no gap stands alone. Each part is a
 * flex item, which the browser lays out as a paragraph of its own, so a right-to-left name in one
 * part never turns the parts beside it around.
 */
final class LineParts
{
    /**
     * Each part as an escaped `<span>`, in order, without the empty ones, with a space between
     * two parts, which the flex line lays out as nothing and which keeps the words apart where
     * the line is read as text, by a screen reader or a copy.
     *
     * @param list<string> $parts
     */
    public static function html(array $parts): string
    {
        return self::htmlOf(array_map(ViewEscape::escape(...), $parts));
    }

    /**
     * Each part, which is already HTML, such as a name written by `ViewEscape::name()`, inside its
     * own `<span>`, in order, without the empty ones.
     *
     * @param list<string> $htmlParts
     */
    public static function htmlOf(array $htmlParts): string
    {
        $spans = [];
        foreach ($htmlParts as $part) {
            if (trim($part) !== '') {
                $spans[] = '<span>' . $part . '</span>';
            }
        }

        return implode(' ', $spans);
    }
}
