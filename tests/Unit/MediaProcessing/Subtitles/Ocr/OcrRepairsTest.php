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

    /**
     * No, which Tesseract reads in a dialogue line as a backslash, a bracket, an e or an o, and a
     * brace for its full stop, is written No in every language the OCR task reads, with the dash
     * before it, and an equals sign that opens a line before a word is the dialogue dash, while an
     * equals sign that pairs with another, as a lyric between two signs, stays.
     *
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function noAndTheDialogueDash(): iterable
    {
        foreach (['eng', 'spa', 'fra', 'deu', 'ita', 'por', 'nld', 'swe', 'pol', 'rus', 'ell', 'kor'] as $language) {
            yield "No in {$language}" => [$language, "= \\[e}\n- Ja.", "- No.\n- Ja."];
            yield "No with two backslashes in {$language}" => [$language, '2 \\\\[o}', '- No.'];
            yield "No before a word in lower case in {$language}" => [$language, '= \\[e} sir.', '- No, sir.'];
            yield "No before a word with a capital in {$language}" => [$language, '= \\[e} Ja.', '- No. Ja.'];
            yield "No with a closing bracket at the end of the line in {$language}" => [$language, "a \\[o]\n- Ja.", "- No,\n- Ja."];
            yield "No before an exclamation mark in {$language}" => [$language, '= \\[o}!', '- No!'];
            yield "an equals sign for the dialogue dash in {$language}" => [$language, "= Ja.\n= Nee.", "- Ja.\n- Nee."];
            yield "a lyric between two equals signs in {$language}" => [$language, '= La la la =', '= La la la ='];
            yield "a lyric between equals signs over two lines in {$language}" => [$language, "= La la la\nla la = la", "= La la la\nla la = la"];
        }
    }

    #[DataProvider('noAndTheDialogueDash')]
    public function testNoAndTheDialogueDashAreRepairedInEveryLanguage(string $language, string $read, string $repaired): void
    {
        self::assertSame($repaired, OcrRepairs::repair($read, $language));
        self::assertSame($repaired, OcrRepairs::repair($read, $language, true));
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

    /**
     * Outside English, a J that starts a line is a note only when the line also ends with a note
     * sign, because a line of French, Italian, or Portuguese starts with a J that is a word or part
     * of one.
     */
    public function testALeadingJIsANoteOnlyWhenTheLineEndsWithOneOutsideEnglish(): void
    {
        self::assertSame("J n'aime pas ça.", OcrRepairs::repair("J n'aime pas ça.", 'fra'));
        self::assertSame("J aime le café.", OcrRepairs::repair("J aime le café.", 'fra'));
        self::assertSame("-J sono qui.", OcrRepairs::repair("-J sono qui.", 'ita'));
        self::assertSame("J Que je t'aime", OcrRepairs::repair("J Que je t'aime", 'fra'));
        self::assertSame("♪ Que je t'aime ♪", OcrRepairs::repair("J Que je t'aime ♪", 'fra'));
    }

    /**
     * In English a J that starts a line before a letter is a note whether or not the line ends
     * with one, because Tesseract misreads or drops the closing note of real lyric lines, and no
     * line of 400,000 typed English lines starts with a J standing alone before a word.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function englishLeadingJ(): iterable
    {
        yield 'no closing note' => ["J Go back\nyou're a hard act to follow", "♪ Go back\nyou're a hard act to follow"];
        yield 'a closing note read as two signs' => ['J Mind over matter J;', '♪ Mind over matter J;'];
        yield 'a closing note read as an equals sign' => ['J Messin’ with a tough guy =', '♪ Messin’ with a tough guy ='];
        yield 'a closing J' => ["J show 'em how we do it J", "♪ show 'em how we do it ♪"];
        yield 'after a dialogue dash, a closing >' => ['-J we do it now >', '-♪ we do it now ♪'];
        yield 'before an I read as a pipe' => ['J | was battle-torn and worn J', '♪ I was battle-torn and worn ♪'];
        yield 'before an I read as a one' => ["J 1 don't know what\nyou want", "♪ I don't know what\nyou want"];
    }

    #[DataProvider('englishLeadingJ')]
    public function testALeadingJIsANoteInEnglish(string $read, string $repaired): void
    {
        self::assertSame($repaired, OcrRepairs::repair($read, 'eng'));
    }

    /** The other signs a note is read as at the start of a line stay notes, as 736 measured them. */
    public function testALeadingSignOtherThanJStaysANote(): void
    {
        self::assertSame('♪ But if you had to choose', OcrRepairs::repair('> But if you had to choose', 'eng'));
        self::assertSame("♪ If they don't reach a peace", OcrRepairs::repair("D> If they don't reach a peace", 'eng'));
    }

    /**
     * A hyphen a DVB picture draws wide is read as an em dash, which is repaired in the languages
     * whose subtitles write a hyphen for dialogue, and kept in Russian and Greek, whose subtitles
     * write a real dash between words.
     */
    public function testTheDvbDashIsRepairedOnlyWhereSubtitlesWriteAHyphen(): void
    {
        self::assertSame('It was re-voiced.', OcrRepairs::repair('It was re—voiced.', 'eng', true));
        self::assertSame('Un arc-en-ciel.', OcrRepairs::repair('Un arc—en—ciel.', 'fra', true));
        self::assertSame('Ein Fernseh-Krimi.', OcrRepairs::repair('Ein Fernseh—Krimi.', 'deu', true));
        self::assertSame('Он сказал—нет.', OcrRepairs::repair('Он сказал—нет.', 'rus', true));
        self::assertSame('Όχι—ποτέ.', OcrRepairs::repair('Όχι—ποτέ.', 'ell', true));
        self::assertSame('It was re—voiced.', OcrRepairs::repair('It was re—voiced.', 'eng'), 'Only text read from a DVB track is changed.');
    }

    /** Ian, whose capital I Tesseract reads as a small L in a broadcast's font, is repaired in English. */
    public function testIanReadAsLanIsRepaired(): void
    {
        self::assertSame("Ian, it's me.", OcrRepairs::repair("lan, it's me.", 'eng', true));
        self::assertSame("Thanks, Ian.\nIan's car.", OcrRepairs::repair("Thanks, lan.\nlan's car.", 'eng', true));
        self::assertSame("Thanks, Ian.", OcrRepairs::repair("Thanks, lan.", 'eng'));
    }

    public function testLanThatIsAnotherWordStays(): void
    {
        self::assertSame('The LAN is down.', OcrRepairs::repair('The LAN is down.', 'eng', true));
        self::assertSame('Alan and Lana planned it.', OcrRepairs::repair('Alan and Lana planned it.', 'eng', true));
        self::assertSame('Il lan', OcrRepairs::repair('Il lan', 'fra', true), 'Only English text is changed.');
    }

    /**
     * A French broadcaster marks a speaker with a star at the start of a line, which Tesseract
     * reads as x or *x before the letter or the dialogue dash that follows, and the sign is written
     * as the star. No line of the 400,000 typed French lines starts with x before a letter, so a
     * small letter after the x is the sign too.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function frenchSpeakerSigns(): iterable
    {
        yield 'x before a capital' => ["x D'accord ?", "* D'accord ?"];
        yield 'x before a dash' => ["x- C'est bon, c'est parti.", "*- C'est bon, c'est parti."];
        yield 'a star and x before a dash' => ["*x- Pardon, j'ai compris.\n*x- J'y suis presque.", "*- Pardon, j'ai compris.\n*- J'y suis presque."];
        yield 'a second line' => ["*- Merde !\nx- Vous cramez de l'oxygène.", "*- Merde !\n*- Vous cramez de l'oxygène."];
        yield 'a star and x before a capital' => ['*x Houston ?', '* Houston ?'];
        yield 'x before a small letter' => ['x la vitesse de la lumière.', '* la vitesse de la lumière.'];
        yield 'a star and x before a small letter' => ["*x et toi ?", "* et toi ?"];
    }

    #[DataProvider('frenchSpeakerSigns')]
    public function testAFrenchSpeakerSignReadAsXIsTheStar(string $read, string $repaired): void
    {
        self::assertSame($repaired, OcrRepairs::repair($read, 'fra', true));
        self::assertSame($repaired, OcrRepairs::repair($read, 'fra'));
    }

    public function testAFrenchLineThatStartsWithXOtherwiseStays(): void
    {
        self::assertSame('X Men, le retour.', OcrRepairs::repair('X Men, le retour.', 'fra'));
        self::assertSame('x-Men, le film.', OcrRepairs::repair('x-Men, le film.', 'fra'));
        self::assertSame('*- Faites vite.', OcrRepairs::repair('*- Faites vite.', 'fra'));
        self::assertSame("x D'accord ?", OcrRepairs::repair("x D'accord ?", 'eng'), 'Only French text is changed.');
    }

    /**
     * Tesseract reads the capital I and the small L of the French word Il as two bars. No line of
     * the 400,000 typed French lines holds a bar, so two bars standing alone as a word are Il.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function frenchIlReadAsTwoBars(): iterable
    {
        yield 'at the start of a line' => ['|| faut y aller.', 'Il faut y aller.'];
        yield 'after the speaker sign read as x' => ['x || faut y aller.', '* Il faut y aller.'];
        yield 'after a dialogue dash' => ["- Oui.\n- || est parti.", "- Oui.\n- Il est parti."];
        yield 'inside a line' => ['Je sais. || arrive.', 'Je sais. Il arrive.'];
    }

    #[DataProvider('frenchIlReadAsTwoBars')]
    public function testFrenchIlReadAsTwoBarsIsRepaired(string $read, string $repaired): void
    {
        self::assertSame($repaired, OcrRepairs::repair($read, 'fra', true));
        self::assertSame($repaired, OcrRepairs::repair($read, 'fra'));
    }

    public function testTwoBarsThatAreNotAWordStay(): void
    {
        self::assertSame('|| geht.', OcrRepairs::repair('|| geht.', 'deu'), 'Only French text is changed.');
        self::assertSame('||s sont là.', OcrRepairs::repair('||s sont là.', 'fra'));
        self::assertSame('x |||', OcrRepairs::repair('x |||', 'fra'));
    }
}
