<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Utils\InvalidUtf8;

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
final class LogText
{
    /** Starts each line of a message after its first. */
    public const string CONTINUATION = '| ';

    /**
     * What a line never holds: a control character, an escape that is not a color sequence, a
     * C1 control, a line or paragraph separator, and a character that overrides text direction.
     * The multi-byte ones are matched by their UTF-8 bytes.
     */
    private const string UNPRINTABLE = '/\x1b(?!\[[0-9;]*m)|[\x00-\x08\x0a-\x1a\x1c-\x1f\x7f]|\xc2[\x80-\x9f]|\xe2\x80[\xa8-\xae]|\xe2\x81[\xa6-\xa9]/';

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

    /** The text with every character a line may not hold written as its escape, such as `\r`. */
    public static function printable(string $text): string
    {
        return preg_replace_callback(
            self::UNPRINTABLE,
            static fn(array $match): string => match ($match[0]) {
                "\n"    => '\n',
                "\r"    => '\r',
                default => strlen($match[0]) === 1
                    ? sprintf('\x%02x', ord($match[0]))
                    : sprintf('\u{%04x}', mb_ord($match[0], 'UTF-8')),
            },
            InvalidUtf8::replace($text, static fn(int $byte): string => sprintf('\x%02x', $byte)),
        ) ?? $text;
    }
}
