<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The mark of a name of a control, an option, a page, or a task inside a text that is stored or
 * passed as plain text, such as a task's reason for a file, a tool's line on
 * Settings → Media Tools, or an Events message, so the page draws the name in semibold as
 * `OptionName::html()` draws it in a view.
 *
 * A text is written with each name between asterisks, as a guide or a manual page writes it, and
 * {@see fromStars()} turns each such name into a mark of two invisible characters, U+2061 and
 * U+2062, which a font draws as nothing, so a reader that shows the text as it is still shows the
 * right words. A value filled into the text afterwards is never read for asterisks, so a file name
 * that holds one stays as it is. The page draws the marks through `OptionName::marked()` in a view
 * and `markedHtml()` in a script, and every other reader takes the words alone through
 * {@see plain()}: `ViewEscape::escape()` and `escapeHtml()` drop the marks, so an attribute, a
 * tooltip, or a toast shows plain words, and so does a log line.
 */
final class NameMark
{
    /** Opens a marked name. */
    public const string OPEN = "\u{2061}";

    /** Closes a marked name. */
    public const string CLOSE = "\u{2062}";

    /**
     * A name between asterisks: it starts with a capital letter or a digit, ends with a character
     * that is no space, and stands apart from the word or the asterisk on either side of it.
     */
    private const string STARRED = '/(?<![\p{L}\p{N}*])\*([\p{Lu}\p{N}](?:[^*\n]*[^\s*])?)\*(?![\p{L}\p{N}*])/u';

    /**
     * The name with its mark.
     *
     * @return non-empty-string
     */
    public static function of(string $name): string
    {
        return self::OPEN . $name . self::CLOSE;
    }

    /**
     * The text with each name written between asterisks carried in its mark instead. A mark takes
     * the place of the two asterisks around a name, so a text that holds words still does.
     *
     * @return ($text is non-empty-string ? non-empty-string : string)
     */
    public static function fromStars(string $text): string
    {
        if (!str_contains($text, '*')) {
            return $text;
        }

        // A pattern that fails on the text leaves it as it is.
        return preg_replace(self::STARRED, self::OPEN . '$1' . self::CLOSE, $text) ?? $text;
    }

    /** The words of the text as a reader of plain text reads them, without the marks. */
    public static function plain(string $text): string
    {
        return str_replace([self::OPEN, self::CLOSE], '', $text);
    }

    /**
     * The value with every string in it as plain words, at any depth of a list or a map, for a
     * value that leaves Tabularr as JSON, such as a notification's body or an answer of the API,
     * whose reader draws each text as it is. A key is left as it is, because no key holds a mark.
     */
    public static function plainIn(mixed $value): mixed
    {
        if (is_string($value)) {
            return str_contains($value, self::OPEN) || str_contains($value, self::CLOSE) ? self::plain($value) : $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            if (is_string($item) || is_array($item)) {
                $value[$key] = self::plainIn($item);
            }
        }

        return $value;
    }

    /** The text with each marked name written between asterisks again, as a guide or a manual page writes it. */
    public static function stars(string $text): string
    {
        return str_replace([self::OPEN, self::CLOSE], '*', $text);
    }

    /**
     * The text in its pieces, in order, each with whether it is a marked name, so a page draws each
     * name in its mark and escapes the rest. A mark that is not closed reads as plain words.
     *
     * @return list<array{0: string, 1: bool}>
     */
    public static function parts(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $parts = [];
        $rest = $text;
        while (($open = strpos($rest, self::OPEN)) !== false && ($close = strpos($rest, self::CLOSE, $open)) !== false) {
            if ($open > 0) {
                $parts[] = [self::plain(substr($rest, 0, $open)), false];
            }
            $parts[] = [self::plain(substr($rest, $open + strlen(self::OPEN), $close - $open - strlen(self::OPEN))), true];
            $rest = substr($rest, $close + strlen(self::CLOSE));
        }
        if ($rest !== '') {
            $parts[] = [self::plain($rest), false];
        }

        return $parts;
    }
}
