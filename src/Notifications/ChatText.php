<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * Escapes user text for a chat service's Markdown and cuts it to the service's limit.
 *
 * Text is held as pieces, each one character and its escape, so a cut never leaves a lone
 * backslash that would escape the ellipsis after it.
 */
final class ChatText
{
    /** The mark a cut text ends with. */
    public const string ELLIPSIS = '…';

    /**
     * The text's characters, each prefixed with a backslash when the service reads it as
     * formatting. Given `$lineMarks`, the text spans lines, so the first of those marks on a
     * line, and the period or parenthesis after a number that starts a line and is followed by
     * a space, are escaped too, which keeps a line from becoming a list, a heading or a rule.
     *
     * @param list<string> $markdown The characters escaped wherever they stand.
     * @param list<string>|null $lineMarks The characters escaped where they start a line, or null for text that starts no line.
     * @return list<string>
     */
    public static function pieces(string $text, array $markdown, ?array $lineMarks = null): array
    {
        $characters = mb_str_split($text);
        $pieces = array_map(
            static fn(string $character): string => in_array($character, $markdown, true) ? '\\' . $character : $character,
            $characters,
        );
        if ($lineMarks === null) {
            return $pieces;
        }
        $count = count($characters);
        foreach ($characters as $start => $character) {
            if ($start > 0 && $characters[$start - 1] !== "\n") {
                continue;
            }
            $at = $start;
            while ($at < $count && ($characters[$at] === ' ' || $characters[$at] === "\t")) {
                $at++;
            }
            $after = $at;
            while ($after < $count && ctype_digit($characters[$after])) {
                $after++;
            }
            $mark = match (true) {
                $after > $at && $after < $count && in_array($characters[$after], ['.', ')'], true)
                    && in_array($characters[$after + 1] ?? "\n", [' ', "\t", "\n"], true) => $after,
                $at < $count && in_array($characters[$at], $lineMarks, true) => $at,
                default => null,
            };
            if ($mark !== null && $pieces[$mark] === $characters[$mark]) {
                $pieces[$mark] = '\\' . $characters[$mark];
            }
        }

        return $pieces;
    }

    /**
     * The pieces joined, cut with an ellipsis when they measure more than `$room`.
     *
     * @param list<string> $pieces
     * @param \Closure(string): int $measure The service's length of a text.
     */
    public static function fit(array $pieces, int $room, \Closure $measure): string
    {
        $whole = implode('', $pieces);
        if ($measure($whole) <= $room) {
            return $whole;
        }
        $kept = '';
        $used = 0;
        $budget = $room - $measure(self::ELLIPSIS);
        foreach ($pieces as $piece) {
            $size = $measure($piece);
            if ($used + $size > $budget) {
                break;
            }
            $kept .= $piece;
            $used += $size;
        }

        return $kept . self::ELLIPSIS;
    }

    /** A string's length in UTF-16 code units, as Discord counts it, so a character past U+FFFF counts twice. */
    public static function utf16Length(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
