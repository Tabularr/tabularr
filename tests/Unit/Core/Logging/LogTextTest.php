<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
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
            'a first-strong isolate left open'  => ["a\u{2068}b", 'a\u{2068}b'],
            'a pair with an isolate inside'     => ["\u{2068}a\u{2067}b\u{2069}", '\u{2068}a\u{2067}b\u{2069}'],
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

    /**
     * A name that {@see LogText::name()} isolates is closed in the text, so its first-strong
     * isolate and the mark that closes it stay as they are in a line and in a run's sentence, and
     * an override inside the name is still written as its escape.
     */
    public function testAClosedFirstStrongIsolateAroundANameStays(): void
    {
        $line = "Checking the \u{2068}סדרות 4K\u{2069} library and \u{2068}a\u{202e}b\u{2069}.";
        $expected = "Checking the \u{2068}סדרות 4K\u{2069} library and \u{2068}a\\u{202e}b\u{2069}.";

        self::assertSame($expected, LogText::directionSafe($line));
        self::assertSame($expected, LogText::printable($line));
    }

    /**
     * A right-to-left name, or one that holds a direction mark, is isolated, so a number after
     * it stays with it and the words around it keep their order, and a name in a left-to-right
     * script is written as it is, so a log stays plain to read.
     */
    public function testANameIsIsolatedWhenItHoldsARightToLeftCharacterOrADirectionMark(): void
    {
        self::assertSame("\u{2068}סדרות 4K\u{2069}", LogText::name('סדרות 4K'));
        self::assertSame("\u{2068}مكتبة\u{2069}", LogText::name('مكتبة'));
        self::assertSame("\u{2068}a\\u{202e}b\u{2069}", LogText::name("a\u{202e}b"));
        self::assertSame("\u{2068}a\\u{2068}b\u{2069}", LogText::name("a\u{2068}b"));
        self::assertSame("\u{2068}a\u{200f}\u{2069}", LogText::name("a\u{200f}"));
        self::assertSame('Movies 4K', LogText::name('Movies 4K'));
        self::assertSame('千と千尋', LogText::name('千と千尋'));
        self::assertSame('', LogText::name(''));
    }

    /** A path isolates each of its names that needs it, between separators that stay where they are. */
    public function testAPathIsolatesEachNameBetweenItsSeparators(): void
    {
        self::assertSame("/media/\u{2068}סדרות 4K\u{2069}/Show/\u{2068}פרק 1.mkv\u{2069}", LogText::path('/media/סדרות 4K/Show/פרק 1.mkv'));
        self::assertSame("T:\\TV\\\u{2068}סדרות\u{2069}", LogText::path('T:\TV\סדרות'));
        self::assertSame('/media/Movies/a.mkv', LogText::path('/media/Movies/a.mkv'));
    }

    /**
     * A message names a path whether it wrote the path plainly or through {@see LogText::path()},
     * so code that asks which file a failure named, as a copy asks whether its destination's share
     * stopped answering, finds a folder with a right-to-left name too.
     */
    public function testAMessageNamesAPathItWroteIsolatedOrPlain(): void
    {
        $staging = '/media/סדרות/Show/.tmp';

        self::assertTrue(LogText::names('could not open ' . LogText::path($staging . '/a.mkv') . ' for writing (Host is down)', $staging));
        self::assertTrue(LogText::names('write failed at offset 0 of ' . $staging . '/a.mkv (Host is down)', $staging));
        self::assertTrue(LogText::names('could not open /media/Movies/.tmp/a.mkv for writing', '/media/Movies/.tmp'));
        self::assertFalse(LogText::names('could not open ' . LogText::path('/media/source/a.mkv') . ' for reading', $staging));
    }

    /**
     * A Windows path is named with backslashes, as Settings shows it, also where Tabularr stores it
     * with forward slashes, and a path on Linux or a Mac keeps every separator, because a backslash
     * is a character a name there may hold. A share stored as `//nas/media` is named `\\nas\media` on
     * Windows alone.
     */
    public function testAWindowsPathIsNamedWithBackslashes(): void
    {
        self::assertSame('C:\\media\\Videos\\Movies', LogText::path('C:/media/Videos/Movies'));
        self::assertSame('C:\\TV\\Show', LogText::path('C:\\TV/Show'));
        self::assertSame("D:\\\u{2068}סדרות\u{2069}\\Show", LogText::path('D:/סדרות/Show'));
        self::assertSame('/media/TV/a\\b', LogText::path('/media/TV/a\\b'));
        // A `//` path is a share where Tabularr runs on Windows and a path of its own elsewhere.
        self::assertSame(HostPlatform::current()->isWindows() ? '\\\\nas\\media\\TV' : '//nas/media/TV', LogText::path('//nas/media/TV'));
        self::assertTrue(LogText::names('the titles in ' . LogText::path('C:/media/TV') . ' were kept', 'C:/media/TV'));
    }
}
