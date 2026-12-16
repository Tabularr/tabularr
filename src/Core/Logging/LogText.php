<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\ScriptTaskApi;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RightToLeft;

/**
 * Turns a message into the lines a log holds, so text from outside cannot pass for a line of its own.
 *
 * A file name, a title, a tool's output and a request can hold a newline or a control character.
 * A line after the first of its message starts with {@see CONTINUATION}, so a reader and a
 * blocklist's filter can tell it from a record's first line. Every other control character, and
 * every character that reorders or breaks a line on a screen, is written as its escape.
 *
 * A file name on Linux can hold bytes that are not UTF-8, and each is written as its escape too, so
 * the line still says which file it names and every reader of a log gets text.
 *
 * Invariant: a returned line is valid UTF-8 and holds no newline and no control character except a
 * tab and the color sequences {@see \App\Core\Utils\DisplayUtils} writes.
 */
#[ScriptTaskApi('A line writes a file or folder name through it, so a right-to-left name keeps the words around it in their order.')]
final class LogText
{
    /** Starts each line of a message after its first. */
    public const string CONTINUATION = '| ';

    /**
     * What a line never holds: a control character, an escape that is not a color sequence, a
     * C1 control, a line or paragraph separator, and a character that overrides text direction.
     * The multi-byte ones are matched by their UTF-8 bytes. A name that {@see name()} isolated
     * comes first in the pattern and is kept, see {@see ISOLATED_NAME}.
     */
    private const string UNPRINTABLE = '/' . self::ISOLATED_NAME . '|\x1b(?!\[[0-9;]*m)|[\x00-\x08\x0a-\x1a\x1c-\x1f\x7f]|\xc2[\x80-\x9f]|\xe2\x80[\xa8-\xae]|\xe2\x81[\xa6-\xa9]/';

    /**
     * A name between a first-strong isolate and the mark that closes it, with no other isolate
     * mark and no line break inside, as {@see name()} writes it. Its marks open and close inside
     * the name, so they turn nothing around them, and a line keeps them.
     */
    private const string ISOLATED_NAME = '\xe2\x81\xa8(?:(?!\xe2\x81[\xa6-\xa9])[^\n])+\xe2\x81\xa9';

    /** A direction mark that overrides, embeds, or isolates a run of text, by its UTF-8 bytes. */
    private const string DIRECTION_MARK = '\xe2\x80[\xaa-\xae]|\xe2\x81[\xa6-\xa9]';


    /** The first-strong isolate {@see name()} opens a name with. */
    private const string FIRST_STRONG_ISOLATE = "\u{2068}";

    /** The mark that closes an isolate. */
    private const string POP_ISOLATE = "\u{2069}";

    private function __construct() {}

    /**
     * The lines of one message.
     *
     * @return non-empty-list<string>
     */
    public static function lines(string $message): array
    {
        if (!str_contains($message, "\n")) {
            return [self::printable($message)];
        }
        $lines = [];
        foreach (explode("\n", $message) as $index => $line) {
            $line = self::printable(str_ends_with($line, "\r") ? substr($line, 0, -1) : $line);
            $lines[] = $index === 0 ? $line : rtrim(self::CONTINUATION . $line);
        }

        return $lines;
    }

    /**
     * The lines as one Events row, without the mark that tells them apart in a file.
     *
     * @param list<string> $lines
     */
    public static function joined(array $lines): string
    {
        return str_replace("\n" . self::CONTINUATION, "\n", implode("\n", $lines));
    }

    /**
     * The text with every character that overrides or embeds a text direction, or isolates a
     * run of text, written as its escape, such as `\u{202e}`, and every other character as it
     * was, line breaks included. A task run's sentence names files and folders, and a name that
     * holds a right-to-left override without its closing mark would turn the words after it
     * backwards wherever the sentence is shown, so the sentence shows the mark as the Events page
     * and a log do. A name that {@see name()} isolated keeps its two marks, because they open and
     * close inside the name, and a mark inside it is still written as its escape.
     */
    public static function directionSafe(string $text): string
    {
        return preg_replace_callback(
            '/' . self::ISOLATED_NAME . '|' . self::DIRECTION_MARK . '/',
            static fn(array $match): string => str_starts_with($match[0], self::FIRST_STRONG_ISOLATE) && strlen($match[0]) > 3
                ? self::FIRST_STRONG_ISOLATE . self::directionSafe(substr($match[0], 3, -3)) . self::POP_ISOLATE
                : sprintf('\u{%04x}', mb_ord($match[0], 'UTF-8')),
            $text,
        ) ?? $text;
    }

    /**
     * A name as a line or a run's sentence carries it: a right-to-left name, or one that holds a
     * direction mark, between a first-strong isolate and the mark that closes it, so a number
     * after it, as in "סדרות 4K", stays with it and the words around it keep their order. A
     * direction mark inside the name is written as its escape first, so the isolate closes where
     * the name ends. A name in a left-to-right script reads right without the marks, so it is
     * returned as it is and a log stays plain.
     */
    public static function name(string $name): string
    {
        if (!RightToLeft::in($name)) {
            return $name;
        }

        return self::FIRST_STRONG_ISOLATE . self::directionSafe($name) . self::POP_ISOLATE;
    }

    /**
     * A path with each of its names written by {@see name()}, between its separators. A Windows
     * path is written with backslashes through {@see PathNormalizer::forDisplay()}, as Settings
     * shows it, because Tabularr stores it with forward slashes. Any other path keeps its
     * separators, because a backslash is a character a name on Linux or a Mac may hold.
     */
    public static function path(string $path): string
    {
        $path = PathNormalizer::forDisplay($path);
        $parts = preg_split('#([/\\\\])#', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return self::name($path);
        }

        return implode('', array_map(static fn(string $part): string => $part === '/' || $part === '\\' ? $part : self::name($part), $parts));
    }

    /**
     * Whether a message names the path, written plainly or through {@see path()}, so code that
     * asks which path a failure named still finds one whose names a message isolated.
     */
    public static function names(string $message, string $path): bool
    {
        return str_contains($message, $path) || str_contains($message, self::path($path));
    }

    /**
     * The text without the marks {@see name()} isolates a name with, as a person reads it, so a
     * search compares what the person typed or pasted with the text they see.
     */
    public static function withoutIsolates(string $text): string
    {
        return str_replace([self::FIRST_STRONG_ISOLATE, self::POP_ISOLATE], '', $text);
    }

    /** The text with every character a line may not hold written as its escape, such as `\r`. */
    public static function printable(string $text): string
    {
        return preg_replace_callback(
            self::UNPRINTABLE,
            static fn(array $match): string => match (true) {
                strlen($match[0]) > 3 && str_starts_with($match[0], self::FIRST_STRONG_ISOLATE)
                        => self::FIRST_STRONG_ISOLATE . self::printable(substr($match[0], 3, -3)) . self::POP_ISOLATE,
                $match[0] === "\n"    => '\n',
                $match[0] === "\r"    => '\r',
                default => strlen($match[0]) === 1
                    ? sprintf('\x%02x', ord($match[0]))
                    : sprintf('\u{%04x}', mb_ord($match[0], 'UTF-8')),
            },
            InvalidUtf8::replace($text, static fn(int $byte): string => sprintf('\x%02x', $byte)),
        ) ?? $text;
    }
}
