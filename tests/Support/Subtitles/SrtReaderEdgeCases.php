<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

/**
 * Hand-written SRT files that SubFixer's reader once misread, with the cues it reads now.
 *
 * Each file holds a plain first and last cue around the variant, so a cue the variant breaks
 * shows up as a count, a time or a text difference.
 */
final class SrtReaderEdgeCases
{
    private const string FIRST = "1\n00:00:01,000 --> 00:00:02,000\nFirst line.\n\n";
    private const string LAST = "3\n00:00:05,000 --> 00:00:06,000\nLast line.\n";

    /** @return array<string, array{string, list<array{int, int, string}>}> Source text and each cue's start, end and text. */
    public static function cases(): array
    {
        $middle = "2\n00:00:03,000 --> 00:00:04,000\nMiddle line.\n\n";
        $read = self::read('Middle line.');

        return [
            'a last cue with no line feed' => [self::FIRST . $middle . rtrim(self::LAST), $read],
            'UTF-16LE with a byte order mark' => ["\xFF\xFE" . mb_convert_encoding(self::FIRST . $middle . self::LAST, 'UTF-16LE', 'UTF-8'), $read],
            'UTF-16LE with no byte order mark' => [mb_convert_encoding(self::FIRST . $middle . self::LAST, 'UTF-16LE', 'UTF-8'), $read],
            'UTF-16BE with no byte order mark' => [mb_convert_encoding(self::FIRST . $middle . self::LAST, 'UTF-16BE', 'UTF-8'), $read],
            'UTF-32BE with a byte order mark' => ["\x00\x00\xFE\xFF" . mb_convert_encoding(self::FIRST . $middle . self::LAST, 'UTF-32BE', 'UTF-8'), $read],
            'a cue with no text and one blank line' => [self::FIRST . "2\n00:00:03,000 --> 00:00:04,000\n\n" . self::LAST, self::read('')],
            'coordinates after the end time' => [self::FIRST . "2\n00:00:03,000 --> 00:00:04,000 X1:100 X2:500 Y1:10 Y2:40\nMiddle line.\n\n" . self::LAST, $read],
            'an hourless time' => [self::FIRST . "2\n00:03,000 --> 00:04,000\nMiddle line.\n\n" . self::LAST, $read],
            'a one-digit hour' => [self::FIRST . "2\n0:00:03,000 --> 0:00:04,000\nMiddle line.\n\n" . self::LAST, $read],
            'two-digit milliseconds' => [self::FIRST . "2\n00:00:03,50 --> 00:00:04,00\nMiddle line.\n\n" . self::LAST, self::read('Middle line.', 3500)],
            'a one-digit fraction' => [self::FIRST . "2\n00:00:03.5 --> 00:00:04.0\nMiddle line.\n\n" . self::LAST, self::read('Middle line.', 3500)],
            'one-digit minutes and seconds' => [self::FIRST . "2\n0:0:3,000 --> 0:0:4,000\nMiddle line.\n\n" . self::LAST, $read],
            'a three-digit hour' => [self::FIRST . "2\n000:00:03,000 --> 000:00:04,000\nMiddle line.\n\n" . self::LAST, $read],
            'an arrow with no spaces' => [self::FIRST . "2\n00:00:03,000-->00:00:04,000\nMiddle line.\n\n" . self::LAST, $read],
            'a time inside the text' => [self::FIRST . "2\n00:00:03,000 --> 00:00:04,000\nAt 00:00:10,000 we leave.\n\n" . self::LAST, self::read('At 00:00:10,000 we leave.')],
            'a tilde in place of the arrow' => [self::FIRST . "2\n00:00:03,000 ~ 00:00:04,000\nMiddle line.\n\n" . self::LAST, $read],
            'a tilde with no spaces' => [self::FIRST . "2\n00:00:03,000~00:00:04,000\nMiddle line.\n\n" . self::LAST, $read],
            'a time and a tilde inside the text' => [self::FIRST . "2\n00:00:03,000 --> 00:00:04,000\nAt 00:00:10,000 ~ or later.\n\n" . self::LAST, self::read('At 00:00:10,000 ~ or later.')],
            'two times joined by a tilde inside the text' => [self::FIRST . "2\n00:00:03,000 --> 00:00:04,000\nGo? 00:00:03.500 ~ 00:00:04.000 Now.\n\n" . self::LAST, self::read('Go? 00:00:03.500 ~ 00:00:04.000 Now.')],
            'two times joined by a tilde that end the text' => [self::FIRST . "2\n00:00:03,000 --> 00:00:04,000\nFrom 00:00:03,500 ~ 00:00:04,000\n\n" . self::LAST, self::read('From 00:00:03,500 ~ 00:00:04,000')],
        ];
    }

    /** @return list<array{int, int, string}> */
    private static function read(string $middle, int $middleStart = 3000): array
    {
        return [[1000, 2000, 'First line.'], [$middleStart, 4000, $middle], [5000, 6000, 'Last line.']];
    }
}
