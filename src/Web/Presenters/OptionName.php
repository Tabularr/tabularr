<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;

/**
 * The name of a control, an option, a page, a task, or a dialog inside a text, set in
 * semibold, because it is a name and not emphasis.
 *
 * Every text writes the mark through this helper, and a script through `optionNameHtml()` in
 * `app/core`, so the mark reads the same everywhere. `UiNamesAreMarkedTest` holds every text
 * that can show markup to marking each name of the list that `UiNameList` builds from the code.
 * The `option-name` class keeps the name on one line.
 */
final readonly class OptionName
{
    /** The name, escaped, inside the `option-name` span. */
    public static function html(string $name): string
    {
        return '<span class="option-name">' . ViewEscape::escape($name) . '</span>';
    }

    /**
     * Names a sentence lists, such as the names of connections a person gave, each marked as
     * {@see html()} marks one and isolated as {@see ViewEscape::name()} isolates one, so a
     * right-to-left name turns no other name around, joined as "A, B, and C".
     *
     * @param list<string> $names
     */
    public static function names(array $names): string
    {
        return ListWords::joined(array_map(static fn(string $name): string => '<span class="option-name">' . ViewEscape::name($name) . '</span>', $names));
    }

    /**
     * The words of a text that `html()` marked, as a person reads them, for a reader that shows
     * plain text, such as a tooltip or the settings search, so a sentence is written once, with its
     * marks, and its plain words come from it.
     */
    public static function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * A text that carries its names in {@see NameMark}s, such as a task's reason for a file or a
     * tool's line on Settings → Media Tools, escaped, with each name drawn in its mark as
     * {@see html()} draws one, for a sentence of the page. An attribute takes the text through
     * `ViewEscape::escape()`, which reads the names as plain words.
     */
    public static function marked(string $text): string
    {
        $html = '';
        foreach (NameMark::parts($text) as [$words, $isName]) {
            $html .= $isName ? self::html($words) : ViewEscape::escape($words);
        }

        return $html;
    }

    /**
     * The text escaped, except each mark that `html()` wrote into it, so a text a view joins from
     * literals and marks, such as a Settings section's description, shows its names in semibold
     * and shows any other tag as text.
     */
    public static function keepMarks(string $text): string
    {
        $parts = preg_split('~<span class="option-name">(.*?)</span>~s', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return ViewEscape::escape($text);
        }
        $html = '';
        foreach ($parts as $index => $part) {
            // A mark's name arrives escaped once by html(), so it is read back before it is
            // escaped again inside its span.
            $html .= $index % 2 === 1
                ? self::html(html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : ViewEscape::escape($part);
        }

        return $html;
    }
}
