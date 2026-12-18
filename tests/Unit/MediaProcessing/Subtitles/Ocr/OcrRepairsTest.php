<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\MediaProcessing\Subtitles\Ocr\OcrRepairs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The repairs made to what Tesseract read: the music note in every language, Io in Italian, and
 * the English repairs measured on real subtitles after Fix Subtitles' four, each of which leaves
 * text that was already right as it is.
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
        self::assertSame($repaired, OcrRepairs::repair($read, 'eng'));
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
        self::assertSame($text, OcrRepairs::repair($text, 'eng'));
    }

    public function testTheNoteIsRepairedInEveryLanguageAndTheEnglishRepairsOnlyInEnglish(): void
    {
        self::assertSame("♪ Que je t'aime ♪", OcrRepairs::repair("J Que je t'aime J", 'fra'));
        self::assertSame("Je vais fo l'aider.", OcrRepairs::repair("Je vais fo l'aider.", 'fra'));
        self::assertSame('-l est parti.', OcrRepairs::repair('-l est parti.', 'fra'));
    }

    public function testAFrenchLineThatEndsInAQuoteKeepsIt(): void
    {
        self::assertSame('Il a dit « bonjour »', OcrRepairs::repair('Il a dit « bonjour »', 'fra'));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function otherNotes(): iterable
    {
        yield 'a plus at both ends' => ['+ Per favore, venite vestiti bene. +', 'ita', '♪ Per favore, venite vestiti bene. ♪'];
        yield 'a zero and QD' => ['0 Hanno regalato un orologio nuovo a Tom. QD', 'ita', '♪ Hanno regalato un orologio nuovo a Tom. ♪'];
        yield 'N at both ends' => ['N Eles não são mais fortes que a gente. N', 'por', '♪ Eles não são mais fortes que a gente. ♪'];
        yield 'JS and a three' => ['JS Você conseguiu isso depois de tudo. 3', 'por', '♪ Você conseguiu isso depois de tudo. ♪'];
        yield 'a parenthesis and a quote mark' => [') A Groenlândia é a maior ilha do mundo. »', 'por', '♪ A Groenlândia é a maior ilha do mundo. ♪'];
        yield 'after a dialogue dash' => ['-X Mary ha chiesto come poteva aiutare. N', 'ita', '-♪ Mary ha chiesto come poteva aiutare. ♪'];
    }

    #[DataProvider('otherNotes')]
    public function testANoteReadAsAnotherSignAtBothEndsIsRepaired(string $read, string $language, string $repaired): void
    {
        self::assertSame($repaired, OcrRepairs::repair($read, $language));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function rightLinesOfOtherLanguages(): iterable
    {
        yield 'an article at the start and the end of a wrapped line' => ["O João, ele é um cara inteligente. O\nproblema dele é a falta de vontade.", 'por'];
        yield 'a number at the start and a date at the end' => ["18 Tage vor seinem 9.\nGeburtstag stirbt die Mutter.", 'deu'];
        yield 'a line in capitals' => ["MI PIACE IL\nSOLLETICO AI PIEDI.", 'ita'];
        yield 'dashes around a question' => ["– Kto to? –\nTo twoja matka.", 'pol'];
        yield 'letters as names' => ['N Tom e Maria D. Silva', 'por'];
        // Hard of hearing subtitles in German write a sound between asterisks, and lyrics in
        // other languages too, so an asterisk the picture shows is not a note Tesseract misread.
        yield 'a sound between asterisks' => ['* Das Telefon klingelt. *', 'deu'];
        yield 'a sound of one word between asterisks' => ['- * Gelächter *', 'deu'];
        yield 'a lyric a subtitle writes between asterisks' => ['* Howdja like to love me *', 'eng'];
        yield 'a sign in capitals after an asterisk' => ["* PAGARAM COM O\nPRÓPRIO SANGUE", 'por'];
    }

    #[DataProvider('rightLinesOfOtherLanguages')]
    public function testALineThatOnlyLooksLikeALyricStays(string $text, string $language): void
    {
        self::assertSame($text, OcrRepairs::repair($text, $language));
    }

    /**
     * Tesseract's Greek model reads a letter with a tonos as a polytonic letter, so Greek text loses
     * the breathing marks and the iota subscript and keeps one tonos, and a polytonic mark read for
     * an apostrophe becomes one. The letters of another script keep their accents.
     */
    public function testGreekReadInThePolytonicFormIsMadeMonotonic(): void
    {
        self::assertSame('Ο άνθρωπος ήταν εδώ.', OcrRepairs::repair('Ὁ ἄνθρωπος ἦταν ἐδώ.', 'ell'));
        self::assertSame('Άννα, πού είσαι;', OcrRepairs::repair('Ἄννα, ποὺ εἶσαι;', 'ell'));
        self::assertSame("σ' αγαπώ", OcrRepairs::repair('σ᾿ αγαπώ', 'ell'));
        self::assertSame('Ναΐ, café.', OcrRepairs::repair('Ναΐ, café.', 'ell'));
        self::assertSame('Ξέρεις τι ώρα είναι;', OcrRepairs::repair('Ξέρεις τι ώρα είναι;', 'ell'));
        self::assertSame('Ὁ ἄνθρωπος', OcrRepairs::repair('Ὁ ἄνθρωπος', 'rus'), 'Only text read with the Greek model is changed.');
    }

    public function testItalianIoReadAsLoIsRepaired(): void
    {
        self::assertSame('Io ho lezioni molto pesanti.', OcrRepairs::repair('lo ho lezioni molto pesanti.', 'ita'));
        self::assertSame("- Andammo a pescare al lago.\n- Io non riesco neppure a immaginarlo.", OcrRepairs::repair("- Andammo a pescare al lago.\n- lo non riesco neppure a immaginarlo.", 'ita'));
        self::assertSame('Dite a Mary che la voglio vedere. Io ho visto un angelo.', OcrRepairs::repair('Dite a Mary che la voglio vedere. lo ho visto un angelo.', 'ita'));
    }

    public function testItalianLoThatIsTheWordLoStays(): void
    {
        self::assertSame("Non dimentichi\nlo scontrino.", OcrRepairs::repair("Non dimentichi\nlo scontrino.", 'ita'));
        self::assertSame('E poi... lo vidi.', OcrRepairs::repair('E poi... lo vidi.', 'ita'));
        self::assertSame('Lo conosco da sempre.', OcrRepairs::repair('Lo conosco da sempre.', 'ita'));
        self::assertSame('lo ho visto.', OcrRepairs::repair('lo ho visto.', 'spa'));
    }
}
