<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Ocr\OcrRepairs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The repairs made to what Tesseract read: the music note in every language, and the English
 * repairs measured on real subtitles after Fix Subtitles' four, each of which leaves text that was
 * already right as it is.
 */
final class OcrRepairsTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string}> */
    public static function englishRepairs(): iterable
    {
        yield 'a note read as J at both ends' => ["J Show 'em how we do it now J", "♪ Show 'em how we do it now ♪"];
        yield 'a note read as > and »' => ['> But if you had to choose »', '♪ But if you had to choose ♪'];
        yield 'a note after a dialogue dash' => ["-> Ay-yo, it's time »\n-» Whoa, whoa >", "-♪ Ay-yo, it's time ♪\n-♪ Whoa, whoa ♪"];
        yield 'a note read as D>' => ["D> If they don't reach a peace", "♪ If they don't reach a peace"];
        yield 'an I after a dialogue dash' => ["-l can't get it.\n-| care.", "-I can't get it.\n-I care."];
        yield 'a pipe and a space before a contraction' => ["| 'm not the tidiest", "I'm not the tidiest"];
        yield 'a slash for I' => ['/ may not live', 'I may not live'];
        yield 'a one for I' => ["Where am 1?\n1 think so.", "Where am I?\nI think so."];
        yield 'to read as fo' => ['I want fo go.', 'I want to go.'];
        yield 'a pipe before a full stop or a comma' => ['So was |. Well, |, um...', 'So was I. Well, I, um...'];
    }

    #[DataProvider('englishRepairs')]
    public function testEnglishTextIsRepaired(string $read, string $repaired): void
    {
        self::assertSame($repaired, OcrRepairs::repair($read, true));
    }

    /** @return iterable<string, array{0: string}> */
    public static function rightText(): iterable
    {
        yield 'a note already read' => ['♪ Away with you ♪'];
        yield 'a name that starts with J' => ['J. Edgar Hoover'];
        yield 'an arrow between words' => ['Go left -> right.'];
        yield 'a French quote at the end of a line' => ['Il a dit « bonjour »'];
        yield 'a date or an amount with a slash' => ['Call 555/1234 today.'];
        yield 'a one in a number' => ['Room 101, then 1 more.'];
        yield 'fo in a word' => ['Fold the form for me.'];
        yield 'a pipe between two words or in a table' => ['A || B, and C|.'];
        yield 'a dash before a small L word' => ['-like this.'];
    }

    #[DataProvider('rightText')]
    public function testTextThatIsRightStays(string $text): void
    {
        self::assertSame($text, OcrRepairs::repair($text, true));
    }

    public function testTheNoteIsRepairedInEveryLanguageAndTheEnglishRepairsOnlyInEnglish(): void
    {
        self::assertSame("♪ Que je t'aime ♪", OcrRepairs::repair("J Que je t'aime J", false));
        self::assertSame("Je vais fo l'aider.", OcrRepairs::repair("Je vais fo l'aider.", false));
        self::assertSame('-l est parti.', OcrRepairs::repair('-l est parti.', false));
    }

    public function testAFrenchLineThatEndsInAQuoteKeepsIt(): void
    {
        self::assertSame('Il a dit « bonjour »', OcrRepairs::repair('Il a dit « bonjour »', false));
    }
}
