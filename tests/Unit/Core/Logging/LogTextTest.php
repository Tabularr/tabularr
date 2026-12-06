<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LogText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Text from outside stays one record: its newlines are marked and its control characters escaped. */
final class LogTextTest extends TestCase
{
    public function testALineAfterTheFirstIsMarked(): void
    {
        self::assertSame(['one'], LogText::lines('one'));
        self::assertSame(['one', '| two', '|', '| three'], LogText::lines("one\ntwo\n\nthree"));
        self::assertSame(['one', '| two'], LogText::lines("one\r\ntwo\r"), 'A Windows line ending leaves nothing behind.');
    }

    public function testALineThatCopiesTheLogsOwnFormatStaysAContinuation(): void
    {
        $forged = '[WARNING] 2026-01-01 00:00:00.000 +00:00 [index:1]: [Auth] Sign-in failed from 198.51.100.9 for "x".';

        self::assertSame(['name', '| ' . $forged], LogText::lines("name\n" . $forged));
    }

    #[DataProvider('unprintable')]
    public function testAnUnprintableCharacterIsWrittenAsItsEscape(string $text, string $expected): void
    {
        self::assertSame($expected, LogText::printable($text));
        self::assertSame([$expected], LogText::lines($text));
    }

    /** @return array<string, array{string, string}> */
    public static function unprintable(): array
    {
        return [
            'a carriage return inside a line'   => ["real\rforged", 'real\rforged'],
            'a null byte'                       => ["a\0b", 'a\x00b'],
            'a backspace'                       => ["a\x08b", 'a\x08b'],
            'a form feed and a vertical tab'    => ["a\x0c\x0bb", 'a\x0c\x0bb'],
            'a delete'                          => ["a\x7fb", 'a\x7fb'],
            'a terminal title sequence'         => ["\x1b]0;owned\x07", '\x1b]0;owned\x07'],
            'a cursor movement'                 => ["\x1b[2J\x1b[1A", '\x1b[2J\x1b[1A'],
            'a C1 control'                      => ["a\u{9b}2Jb", 'a\u{009b}2Jb'],
            'a next line character'             => ["a\u{85}b", 'a\u{0085}b'],
            'a line and a paragraph separator'  => ["a\u{2028}b\u{2029}c", 'a\u{2028}b\u{2029}c'],
            'a right-to-left override'          => ["a\u{202e}gpj.exe", 'a\u{202e}gpj.exe'],
            'a direction isolate'               => ["a\u{2066}b\u{2069}", 'a\u{2066}b\u{2069}'],
        ];
    }

    #[DataProvider('printable')]
    public function testWhatPeopleWriteIsLeftAlone(string $text): void
    {
        self::assertSame($text, LogText::printable($text));
    }

    /** @return array<string, array{string}> */
    public static function printable(): array
    {
        return [
            'a tab'                    => ["a\tb"],
            'a color sequence'         => ["\x1b[31mred\x1b[0m"],
            'accents and CJK'          => ['Amélie 千と千尋 Ночь'],
            'an emoji with a joiner'   => ["\u{1f468}\u{200d}\u{1f469}"],
            'a dash and quotes'        => ["\u{2014} \u{201c}x\u{201d}"],
            'a non-breaking space'     => ["a\u{a0}b"],
        ];
    }

    public function testAnEventsRowHoldsTheWholeMessageWithoutTheMark(): void
    {
        self::assertSame("a\nb\nc", LogText::joined(['a', '| b', 'c']));
    }

    /** A file name on Linux can hold any bytes, and the line still says which file it names. */
    public function testAByteThatIsNotUtf8IsWrittenAsItsEscape(): void
    {
        self::assertSame('a\xff\xe2b', LogText::printable("a\xff\xe2b"));
        self::assertSame(['Moved Amé\xe9.mkv', '| to x'], LogText::lines("Moved Amé\xe9.mkv\nto x"));
    }

    /**
     * A name that holds a right-to-left override, an embedding, or an isolate shows the mark as
     * its escape, so the words after the name keep their direction, and a line break and every
     * other character stay as they were.
     */
    public function testEveryDirectionMarkThatReordersTextIsWrittenAsItsEscape(): void
    {
        $marks = "\u{202a}\u{202b}\u{202c}\u{202d}\u{202e}\u{2066}\u{2067}\u{2068}\u{2069}";

        self::assertSame(
            'A "\u{202e}RTL שלום" B \u{202a}\u{202b}\u{202c}\u{202d}\u{202e}\u{2066}\u{2067}\u{2068}\u{2069}' . "\nC \u{200f}",
            LogText::directionSafe("A \"\u{202e}RTL שלום\" B " . $marks . "\nC \u{200f}"),
        );
    }
}
