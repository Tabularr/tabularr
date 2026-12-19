<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Logging\BootError;
use App\Core\Logging\LogText;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;

/** Escapes text and JSON values for HTML text and quoted attributes. */
final class ViewEscape
{
    /**
     * Text for the page, with each byte that is not UTF-8 as U+FFFD. A path the page sends back takes
     * {@see path()}. A name the text carries in a {@see NameMark} reads as plain words, because the
     * text may stand in an attribute, and `OptionName::marked()` draws the marks where the text is a
     * sentence of the page.
     */
    public static function escape(string|int|float|bool|null $value): string
    {
        $text = (string) $value;
        if (str_contains($text, NameMark::OPEN)) {
            $text = NameMark::plain($text);
        }

        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A name the page shows, such as the name of a library, title, folder, file, tag, or
     * connection, in a sentence or alone, as text for the page inside an isolating `<bdi>`
     * element. A name in a right-to-left script, or one that holds a direction override, then
     * keeps its own direction and leaves the words and numbers around it in theirs, so "סדרות 4K"
     * never reads "4 סדרותK", and the page still copies the name as it is.
     * NamesAndPathsAreIsolatedTest keeps a view from showing one without it, and `nameHtml()` in
     * app/core is its twin in a script.
     */
    public static function name(string|int|float|null $value): string
    {
        return self::isolated(self::escape($value));
    }

    /**
     * Names that a sentence lists, such as "A, B, and C", with each name written by {@see name()},
     * so a direction override in one name turns no other name and no word of the list around.
     *
     * @param list<string> $names
     */
    public static function nameList(array $names, string $conjunction = 'and'): string
    {
        return ListWords::joined(array_map(self::name(...), $names), $conjunction);
    }

    /**
     * A file or folder path shown as the disk has it, as text for the page with each name
     * between two separators inside an isolating `<bdi>` element. A direction override in one
     * folder's name then turns only that name around, the separators and the other names still
     * read from left to right, and the page copies the path exactly as it is on disk.
     * NamesAndPathsAreIsolatedTest keeps a view from showing a path without it, and `pathHtml()`
     * in app/core is its twin in a script.
     */
    public static function shownPath(string $path): string
    {
        $html = '';
        foreach (preg_split('#([/\\\\])#', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $html .= $part === '/' || $part === '\\' ? $part : self::isolated(self::escape($part));
        }

        return $html;
    }

    /**
     * A name the page shows inside an element whose content is text alone, such as an option of
     * a select, where a `<bdi>` element cannot go. A right-to-left name is written between a
     * first-strong isolate and the mark that closes it, as {@see LogText::name()} writes it, so
     * "סרטים בעברית 4K" still reads whole in the closed select, and a name in a left-to-right
     * script is written as it is.
     */
    public static function textName(string|int|float|null $value): string
    {
        return self::escape(LogText::name((string) $value));
    }

    /**
     * A name already made into markup for the page, such as a file name that {@see FileNameText}
     * lets break, inside the isolating `<bdi>` element that {@see name()} writes, for a place
     * that needs both.
     */
    public static function nameHtml(string $html): string
    {
        return self::isolated($html);
    }

    /**
     * Escaped text inside an isolating `<bdi>` element that holds every direction mark of the text.
     *
     * A text that opens an isolate, with U+2066, U+2067, or U+2068, and never closes it takes the
     * element's own close, so an override before it, such as U+202E, runs on past the element and
     * turns the rest of the line around. The element then closes each such isolate itself, with a
     * U+2069 in `data-bidi-close` that base.css draws after the text, and opens an isolate in
     * `data-bidi-open` for each U+2069 in the text that closes none, which base.css draws before
     * it. A browser draws generated content and leaves it out of what a person copies, so the
     * page still copies the text exactly as it is.
     */
    private static function isolated(string $html): string
    {
        $open = 0;
        $stray = 0;
        foreach (mb_str_split($html) as $character) {
            if ($character === "\u{2066}" || $character === "\u{2067}" || $character === "\u{2068}") {
                $open++;
            } elseif ($character === "\u{2069}") {
                $open > 0 ? $open-- : $stray++;
            }
        }
        $marks = ($stray > 0 ? ' data-bidi-open="' . str_repeat("\u{2068}", $stray) . '"' : '')
            . ($open > 0 ? ' data-bidi-close="' . str_repeat("\u{2069}", $open) . '"' : '');

        return '<bdi' . $marks . '>' . $html . '</bdi>';
    }

    /**
     * A path the page sends back, or an empty string for one that is not UTF-8.
     *
     * A page is UTF-8 and cannot hold such a path, and its {@see escape()} form names another file.
     */
    public static function path(string $path): string
    {
        return htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
    }

    /** The script whose log a failed encode is written to, which is the web server's. */
    private const string LOG_SCRIPT = 'web';

    /** The flags that keep a JSON string from closing the element, script or attribute around it. */
    private const int HEX_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    /**
     * Encodes a value for a double-quoted attribute through Json, with invalid UTF-8 replaced by U+FFFD.
     *
     * A value JSON cannot hold, such as INF or a recursive array, writes an error through
     * BootError, because a view has no injected logger, and the attribute holds `null`.
     */
    public static function jsonAttribute(
        mixed $value,
        int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ): string {
        $encoded = Json::encodeValue($value, ($flags | JSON_INVALID_UTF8_SUBSTITUTE) & ~JSON_THROW_ON_ERROR);
        if ($encoded === null) {
            BootError::log('A view attribute could not be encoded as JSON: ' . json_last_error_msg() . '.', self::LOG_SCRIPT);
            $encoded = 'null';
        }

        return self::escape($encoded);
    }

    /**
     * Encode an object for a non-executable JSON element embedded in HTML.
     * Hex escaping prevents user-controlled strings from closing the element.
     * A failed encode logs an error and returns JSON null.
     */
    public static function jsonElement(mixed $value, int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        return self::hexEncoded($value, $flags, 'element');
    }

    /**
     * Encodes a JSON value inside an executable inline script.
     * Hex flags prevent strings from closing the script or introducing HTML markup and quotes.
     * A failed encode logs an error and writes JSON null to keep the script value valid.
     */
    public static function jsonScript(mixed $value, int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        return self::hexEncoded($value, $flags, 'script value');
    }

    /** Encodes with the hex flags a raw element or script needs, and logs a failure under the given noun. */
    private static function hexEncoded(mixed $value, int $flags, string $context): string
    {
        $encoded = Json::encodeValue($value, ($flags | self::HEX_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE) & ~JSON_THROW_ON_ERROR);
        if ($encoded === null) {
            BootError::log('A view ' . $context . ' could not be encoded as JSON: ' . json_last_error_msg() . '.', self::LOG_SCRIPT);
            return 'null';
        }

        return $encoded;
    }
}
