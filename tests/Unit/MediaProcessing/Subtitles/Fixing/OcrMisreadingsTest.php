<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\FixPreviewGroup;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixRule;
use App\MediaProcessing\Subtitles\Fixing\OcrMisreadings;
use App\MediaProcessing\Subtitles\Ocr\OcrRepairs;
use App\Tasks\User\Subtitles\FixBuiltInPresets;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\FixPreviewFactory;

/**
 * The repairs of what OCR misreads, which the OCR task and Fix Subtitles' Repair Text Errors make
 * from one list, so a misreading is repaired alike by both and named by its rule, and correct text
 * is left as it is by both.
 *
 * Every line here is written for the test. The misreadings are those a spell check found in what
 * Convert Embedded Picture Subtitles to SRT Files wrote from an English picture subtitle.
 */
#[AllowMockObjectsWithoutExpectations]
final class OcrMisreadingsTest extends TestCase
{
    private ?FixPreview $preview = null;

    /**
     * A misreading, the text the picture shows, and the rule that repairs it.
     *
     * @return iterable<string, array{string, string, FixRule}>
     */
    public static function misreadings(): iterable
    {
        yield 'No read as a backslash and a bracket, its full stop as a brace, and the dialogue dash as an equals sign' => ["= \\[e}\n- Yes, sir.", "- No.\n- Yes, sir.", FixRule::NoReadAsBackslash];
        yield 'No read with two backslashes and its o as an o' => ['= \\\\[o}', '- No.', FixRule::NoReadAsBackslash];
        yield 'No read with the dialogue dash as a 2 or an a' => ["2 \\[e}\na \\[o}", "- No.\n- No.", FixRule::NoReadAsBackslash];
        yield 'No read with its closing bracket before an exclamation mark' => ['Sl \\[o]!', '- No!', FixRule::NoReadAsBackslash];
        yield 'No read without a dash before it' => ["I said \\'[e}", 'I said No.', FixRule::NoReadAsBackslash];
        yield 'No read as a backslash and a bracket before a word in lower case, which takes a comma' => ['= \\[e} sir, I know.', '- No, sir, I know.', FixRule::NoReadAsBackslash];
        yield 'No read as a backslash and a bracket before a word with a capital, which takes a full stop' => ['= \\[o} I know.', '- No. I know.', FixRule::NoReadAsBackslash];
        yield 'No read with a closing bracket at the end of the line, which was a comma' => ["= \\[e]\n- Yes, sir.", "- No,\n- Yes, sir.", FixRule::NoReadAsBackslash];
        yield 'No read with its brace before an exclamation or a question mark, which stays' => ["= \\[e}!\n2 \\[o}?", "- No!\n- No?", FixRule::NoReadAsBackslash];
        yield 'a closing bracket read as I before a colon' => ['ROSEANNE [ON TVI: Hello.', 'ROSEANNE [ON TV]: Hello.', FixRule::BracketReadAsLetter];
        yield "'ll read with a third l" => ["I'lll make sure you are held liable.", "I'll make sure you are held liable.", FixRule::DoubleLMisread];
        yield "'ll read with one l" => ["I'l tell you.", "I'll tell you.", FixRule::DoubleLMisread];
        yield 'exclamation marks read as 1 and l' => ['NELCE!1l', 'NELCE!!!', FixRule::ExclamationMarkReadAsLetter];
        yield 'a second exclamation mark read as l after you' => ['Love youl!', 'Love you!!', FixRule::ExclamationMarkReadAsLetter];
        yield 'a capital O inside you' => ['Are yOu sure?', 'Are you sure?', FixRule::CapitalOInsideAWord];
        yield "a capital O inside your, yours, and you're" => ["yOur car. It's yOurs. yOu're late.", "your car. It's yours. you're late.", FixRule::CapitalOInsideAWord];
        yield 'So read with a zero' => ["S0 I'm afraid", "So I'm afraid", FixRule::ZeroForO];
        yield 'So read with a capital O and a zero' => ['SO0 we excavated', 'So we excavated', FixRule::ZeroForO];
        yield 'I read with a one after it' => ['I1 really think so.', 'I really think so.', FixRule::OneAfterI];
        yield 'I read as l with a one after it' => ['l1 really think so.', 'I really think so.', FixRule::OneAfterI];
        yield "I'm read with an a" => ["I'am here.", "I'm here.", FixRule::ContractionMisread];
        yield 'I am read as one word' => ['Iam here.', 'I am here.', FixRule::WordsReadAsOne];
        yield 'it is read as one word' => ['itis late. Itis now.', 'it is late. It is now.', FixRule::WordsReadAsOne];
        yield "don't read without its apostrophe" => ['Dont go.', "Don't go.", FixRule::ContractionWithoutApostrophe];
        yield "didn't read with a spaced full stop" => ['I didn . t. You shouldn . t.', "I didn't. You shouldn't.", FixRule::ApostropheReadAsFullStop];
        yield 'It read with a one' => ['1t will be fine.', 'It will be fine.', FixRule::OneForI];
        yield 'it read with a one inside a sentence' => ["Do 1t now, 1t's late.", "Do it now, it's late.", FixRule::OneForI];
        yield 'I read as a one after the dash of a stammer' => ['I-1 see.', 'I-I see.', FixRule::OneForI];
        yield 'will read with a third l' => ['you willl use it', 'you will use it', FixRule::DoubleLMisread];
        yield 'a closing bracket read as a pipe at the end of a line' => ['[ Screaming |', '[ Screaming ]', FixRule::BracketReadAsLetter];
        yield 'I read as a pipe standing alone' => ["Well no, it's just that |\nhaven't heard back.", "Well no, it's just that I\nhaven't heard back.", FixRule::PipeForI];
        yield 'I read as a pipe before a full stop' => ['So was |. Well, |, um...', 'So was I. Well, I, um...', FixRule::PipeForI];
        yield 'I read as a pipe joined to a name' => ['|zayoi, come here.', 'Izayoi, come here.', FixRule::PipeForI];
        yield 'I read as a pipe and a space before a contraction' => ["| 'm not the tidiest", "I'm not the tidiest", FixRule::PipeForI];
        yield 'I read as a slash before a contraction' => ["MAN: /'m very much in love.", "MAN: I'm very much in love.", FixRule::SlashForI];
        yield 'I read as a small L after a dialogue dash' => ["-l can't get it.\n-| care.", "-I can't get it.\n-I care.", FixRule::LetterLForI];
        yield 'I read as a small L after the dash of a stammer' => ['I-l was there.', 'I-I was there.', FixRule::LetterLForI];
        yield 'I read as a small L beside an ellipsis' => ['l... Why me?', 'I... Why me?', FixRule::LetterLForI];
        yield 'I read as a small L joined to the word after it' => ["It's no use! lcan't!", "It's no use! I can't!", FixRule::LetterLJoinedToAWord];
        yield 'I read as a small L joined to a word that follows it' => ['lwant to go, so lthink of it.', 'I want to go, so I think of it.', FixRule::LetterLJoinedToAWord];
        yield 'I read as a small L joined to a word after a dialogue dash' => ["-lwill.\n- lhope so.", "-I will.\n- I hope so.", FixRule::LetterLJoinedToAWord];
        yield 'It read with a small L' => ["Come on. lt'll do you good.", "Come on. It'll do you good.", FixRule::LetterLForCapitalI];
        yield 'In, If, and Is read with a small L' => ["(ln French)\n-lf you stop, ls that so?", "(In French)\n-If you stop, Is that so?", FixRule::LetterLForCapitalI];
        yield 'a longer word read with a small L for its I' => ['Thank you, lnspector. lmpossible!', 'Thank you, Inspector. Impossible!', FixRule::LetterLForCapitalI];
        yield 'Isn\'t read with a small L' => ["lsn't it?", "Isn't it?", FixRule::LetterLJoinedToAWord];
        yield 'an exclamation mark read as a small L after no' => ['Nol! It was him.', 'No!! It was him.', FixRule::ExclamationMarkReadAsLetter];
        yield 'an exclamation mark read as a small L at the end of a line' => ['How dare youl', 'How dare you!', FixRule::ExclamationMarkReadAsLetter];
        yield 'an o read as a zero between two letters' => ["everyb0dy's back. D0N'T.", "everybody's back. DON'T.", FixRule::ZeroForO];
        yield 'of joined to the word after it' => ['the palm ofyour hand', 'the palm of your hand', FixRule::WordsReadAsOne];
        yield "it isn't read as one word" => ["No, itisn't.", "No, it isn't.", FixRule::WordsReadAsOne];
    }

    #[DataProvider('misreadings')]
    public function testTheOcrTaskRepairsTheMisreading(string $read, string $repaired, FixRule $rule): void
    {
        self::assertSame($repaired, OcrRepairs::repair($read, 'eng'));
    }

    #[DataProvider('misreadings')]
    public function testRepairTextErrorsRepairsTheMisreadingAndNamesItsRule(string $read, string $repaired, FixRule $rule): void
    {
        $groups = $this->changedGroups($read);

        self::assertSame([$repaired], $this->fixed($read));
        self::assertCount(1, $groups);
        self::assertContains($rule, $groups[0]->rules);
        self::assertSame([FixReason::TextNormalized], $groups[0]->reasons);
    }

    /** A lyric line the picture opens and closes with a note, whose I Tesseract read as a one. */
    public function testALyricLineWhoseItWasReadWithAOneGetsItsNotes(): void
    {
        self::assertSame('♪ It will be fine ♪', OcrRepairs::repair('J 1t will be fine J', 'eng'));
    }

    /**
     * Correct text that looks like a misreading, which neither the OCR task nor Repair Text Errors
     * changes.
     *
     * @return iterable<string, array{string}>
     */
    public static function correctText(): iterable
    {
        yield 'a bracket that closes later' => ['[ON TV: LIVE]'];
        yield 'a word that ends in l before an exclamation mark' => ['Hell! Well! Kill! Paul! Cool!'];
        yield 'a number before an exclamation mark' => ['Formula 1! We won 3-1!'];
        yield 'a name with a capital O inside' => ['McOwen and DiOrio and iOS.'];
        yield 'a season number' => ['S01E02 and S0 E1'];
        yield 'a name Iam' => ['Iam Tongi sang.'];
        yield 'words that a contraction without its apostrophe would be' => ["I can't, I won't. Ill and Id. We were well. Cant and wont."];
        yield 'a full stop between two words' => ['Mr. T and the a.m. show.'];
        yield 'an apostrophe that is right' => ["I'll, you'll, it's, don't, didn't."];
        yield 'a word that holds itis' => ['Arthritis and bronchitis.'];
        yield "li'l, which writes one l" => ["A li'l sightseeing."];
        yield 'two words joined by a lost space before a capital O' => ['a late modelOldsmobile, type O.'];
        yield 'two pipes and a pipe after a letter' => ['A || B, and C|.'];
        yield 'a word that starts with a small L after a dash' => ['-like this.'];
        yield 'a sound description over two rows' => ["[ cheers and\napplause ]"];
        yield 'a word that ends in l' => ['They call it Nol and gol in Spain.'];
        yield 'a number and a slash' => ['Call 555/1234, and/or w/ him.'];
        yield 'a name that starts with a small L read for I' => ['lwabe'];
        yield 'names that start with a small L read for I and are no word' => ['lnosuke met lrena in lschl.'];
        yield 'words that start with an l of their own' => ['The lonely lad was on the lam, and the lever, the land, and the last lace were left.'];
        yield 'a word typed without one of its letters' => ['The lonly man.'];
        yield 'an abbreviation, a command, a logarithm, an address, and a unit' => ['Yes, lt. Run ls -l. Take ln(x). See www.example.lt and 6 lbs.'];
        yield 'an escape code of a less-than sign in a word' => ['a&lt'];
    }

    #[DataProvider('correctText')]
    public function testCorrectTextStays(string $text): void
    {
        self::assertSame($text, OcrMisreadings::repair($text, 'eng'));
        self::assertSame([$text], $this->fixed($text));
    }

    /**
     * An override code that turns a style off ends in a zero, such as \u0 or \s0, and a tag left
     * open puts a word right after it, so the zero is the code's and never an o.
     */
    public function testAZeroThatEndsAnOverrideCodeStays(): void
    {
        foreach (['Wait,{\u0go now', 'Wait,{\s0 go now', 'Wait {\b0}{\s0}go now', '{\fs0go}', '{\BE0x}'] as $text) {
            self::assertSame($text, OcrMisreadings::repair($text, 'eng'), $text);
        }
    }

    /**
     * Shapes the 400,000 typed OPUS lines hold where a repair would make a line worse: a Roman
     * numeral that OCR read with three l, a MicroDVD style code such as {y:i}, and a slash between
     * two sound descriptions in parentheses, which the OCR task leaves too.
     */
    public function testWhatTheTypedLinesHoldThatNoRepairChanges(): void
    {
        foreach (['I, Nicolas Vlll, king', '{y:i}There twixt heaven and earth'] as $text) {
            self::assertSame($text, OcrMisreadings::repair($text, 'eng'), $text);
        }
        self::assertSame('(shouting / gasping)', OcrRepairs::repair('(shouting / gasping)', 'eng'));
        self::assertSame('[ crying / sobbing ]', OcrRepairs::repair('[ crying / sobbing ]', 'eng'));
        self::assertSame('Why should I slave for them?', OcrRepairs::repair('Why should / slave for them?', 'eng'));
    }

    /** A zero before a capital is a capital O, as in a word OCR read in capitals with an l for its I. */
    public function testAZeroBeforeACapitalIsACapitalO(): void
    {
        self::assertSame('ACTlON', OcrMisreadings::repair('ACTl0N', 'eng'));
        self::assertSame('London', OcrMisreadings::repair('L0ndon', 'eng'));
    }

    /**
     * The misreadings of French, Swedish, and Spanish that a spell check of OCR output found again
     * and again, each with what it is repaired to and the rule that repairs it.
     *
     * @return iterable<string, array{string, string, string, FixRule}>
     */
    public static function otherLanguages(): iterable
    {
        yield 'French No read as a backslash and a bracket' => ['fra', "= \\[e}\n- Oui, monsieur.", "- No.\n- Oui, monsieur.", FixRule::NoReadAsBackslash];
        yield 'Swedish No read as a backslash and a bracket' => ['swe', '= \\\\[e}', '- No.', FixRule::NoReadAsBackslash];
        yield 'Spanish No read as a backslash and a bracket' => ['spa', "a \\[o}\n- Lo sé.", "- No.\n- Lo sé.", FixRule::NoReadAsBackslash];
        yield 'Spanish No before a word in lower case' => ['spa', 'a \\[e} señor.', '- No, señor.', FixRule::NoReadAsBackslash];
        yield 'French No before a word in lower case' => ['fra', '= \\[e} monsieur.', '- No, monsieur.', FixRule::NoReadAsBackslash];
        yield 'French Il read as two small L' => ['fra', 'll est là.', 'Il est là.', FixRule::FrenchIlMisread];
        yield 'French Il read as a capital I and a one' => ['fra', 'I1 fait froid.', 'Il fait froid.', FixRule::FrenchIlMisread];
        yield 'French Il read as a pipe and an exclamation mark' => ['fra', '|! fait froid.', 'Il fait froid.', FixRule::FrenchIlMisread];
        yield 'French Ils read as lls' => ['fra', '- lls sont partis.', '- Ils sont partis.', FixRule::FrenchIlMisread];
        yield 'French il read as two small L inside a sentence' => ['fra', 'Mais ll faut partir.', 'Mais il faut partir.', FixRule::FrenchIlMisread];
        yield 'French il read as two small L after a comma' => ['fra', 'En attendant, ll a menti.', 'En attendant, il a menti.', FixRule::FrenchIlMisread];
        yield 'French il read as two small L after the hyphen of a question' => ['fra', 'Que fait-ll ici ?', 'Que fait-il ici ?', FixRule::FrenchIlMisread];
        yield 'French ils read as lls inside a sentence' => ['fra', 'Je sais où lls sont.', 'Je sais où ils sont.', FixRule::FrenchIlMisread];
        yield 'French Il read as two small L after the end of a sentence' => ['fra', 'Oui. ll est là.', 'Oui. Il est là.', FixRule::FrenchIlMisread];
        yield 'French l of an elided le read as a capital I on the second line of a sentence' => ['fra', "Il a vu\nI'homme.", "Il a vu\nl'homme.", FixRule::CapitalIForLetterL];
        yield 'French l of an elided le read as a capital I after a comma and a quotation mark' => ['fra', 'Voilà, "I\'ennemi".', 'Voilà, "l\'ennemi".', FixRule::CapitalIForLetterL];
        yield 'French Il y read as one word' => ['fra', 'Ily a un problème.', 'Il y a un problème.', FixRule::FrenchIlYReadAsOne];
        yield 'French il y read as one word after an s and an apostrophe' => ['fra', "Viens s'ily a un souci.", "Viens s'il y a un souci.", FixRule::FrenchIlYReadAsOne];
        yield 'French I read as a small L at the start of a word' => ['fra', "lci, c'est chez moi.", "Ici, c'est chez moi.", FixRule::LetterLForCapitalI];
        yield 'French ici read as lvl inside a sentence' => ['fra', "On est assis lvl.\nQui est\nlvl ?", "On est assis ici.\nQui est\nici ?", FixRule::FrenchIciMisread];
        yield 'French ici read as lvl after an apostrophe' => ['fra', "On peut sortir d'lvl vite fait.", "On peut sortir d'ici vite fait.", FixRule::FrenchIciMisread];
        yield 'French ici read as lvl after quelqu\'un' => ['fra', "Quelqu'un lvl a compris.", "Quelqu'un ici a compris.", FixRule::FrenchIciMisread];
        yield 'French Ici read as lvl where it opens a sentence' => ['fra', "- lvl, tout va bien.\nOui. lvl.", "- Ici, tout va bien.\nOui. Ici.", FixRule::FrenchIciMisread];
        yield 'French l of an elided le read as a capital I' => ['fra', "Je I'ai vu.", "Je l'ai vu.", FixRule::CapitalIForLetterL];
        yield 'French ça without its cedilla' => ['fra', 'Ca va? Oui, ca va.', 'Ça va? Oui, ça va.', FixRule::LostCedilla];
        yield 'French Et read as Ft' => ['fra', 'Ft alors?', 'Et alors?', FixRule::FtReadForEt];
        yield 'Swedish o read as a capital after a capital' => ['swe', 'SOm du vill.', 'Som du vill.', FixRule::CapitalOAfterACapital];
        yield 'Swedish o read as a zero' => ['swe', 'Det är g0tt.', 'Det är gott.', FixRule::ZeroForO];
        yield 'Spanish o read as a zero' => ['spa', 'Yo s0y tu padre.', 'Yo soy tu padre.', FixRule::ZeroForO];
        yield 'Spanish inverted exclamation mark read as a small i' => ['spa', 'iVamos!', '¡Vamos!', FixRule::InvertedExclamationMarkReadAsI];
        yield 'Spanish inverted exclamation mark read as a small i after a dialogue dash' => ['spa', '-iNo, que es para el viaje!', '-¡No, que es para el viaje!', FixRule::InvertedExclamationMarkReadAsI];
        yield 'Spanish inverted exclamation mark read as a small i on a cue of two lines' => ['spa', "iHola, Juan,\nqué bien te veo!", "¡Hola, Juan,\nqué bien te veo!", FixRule::InvertedExclamationMarkReadAsI];
    }

    #[DataProvider('otherLanguages')]
    public function testTheOcrTaskRepairsTheMisreadingOfItsLanguage(string $language, string $read, string $repaired, FixRule $rule): void
    {
        self::assertSame($repaired, OcrRepairs::repair($read, $language));
    }

    #[DataProvider('otherLanguages')]
    public function testRepairTextErrorsRepairsTheMisreadingOfTheSubtitlesLanguage(string $language, string $read, string $repaired, FixRule $rule): void
    {
        $name = 'film.' . ['fra' => 'fr', 'swe' => 'sv', 'spa' => 'es'][$language] . '.srt';
        $groups = $this->changedGroups($read, $name);

        self::assertSame([$repaired], $this->fixed($read, $name));
        self::assertCount(1, $groups);
        self::assertContains($rule, $groups[0]->rules);
        self::assertSame([FixReason::TextNormalized], $groups[0]->reasons);
    }

    /**
     * Correct text of each language that looks like one of its misreadings.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function correctTextOfOtherLanguages(): iterable
    {
        yield 'French elided le and Il' => ['fra', "Il l'a dit. C'est l'homme."];
        yield 'a Roman numeral II' => ['fra', 'Louis II est roi.'];
        yield 'a French abbreviation in capitals' => ['fra', 'Le CA a augmenté.'];
        yield 'pounds after a number' => ['fra', 'Il pèse 5 lbs.'];
        yield 'a level of a game written lvl' => ['fra', "Je suis lvl 20, et toi ?\nMon lvl est haut. Le lvl max, lvl. 5 et 12 lvl."];
        yield 'French words misread in more than their I' => ['fra', 'lvvan, ma tunique.'];
        yield 'French abbreviations that start with an l' => ['fra', 'Un écran lcd, du lsd, la société Martin ltd et la communauté lgbt.'];
        yield 'an English contraction inside French' => ['fra', "Il chante I'm alive."];
        yield 'a Swedish word in capitals' => ['swe', 'SOS! OK.'];
        yield 'an emoticon of small and capital o' => ['fra', '--ooO--(_)--Ooo--'];
        yield 'a Spanish capital O after an inverted exclamation mark' => ['spa', '¡Oye! ¡Otra vez!'];
        yield 'a Spanish word that starts with a small i before a capital' => ['spa', '¡Tengo un iPhone! ¡Y un iPad, un iPod, un iMac, y iTunes en iCloud con iOS!'];
        yield 'a Spanish small i before a capital in a line with no exclamation mark' => ['spa', 'Lo vi en iBooks.'];
    }

    #[DataProvider('correctTextOfOtherLanguages')]
    public function testCorrectTextOfOtherLanguagesStays(string $language, string $text): void
    {
        self::assertSame($text, OcrRepairs::repair($text, $language));
        self::assertSame([$text], $this->fixed($text, 'film.' . ['fra' => 'fr', 'swe' => 'sv', 'spa' => 'es'][$language] . '.srt'));
    }

    public function testALanguageWithNoListIsNotRepaired(): void
    {
        self::assertSame([], OcrMisreadings::of('ita'));
        self::assertSame('Dont yOu', OcrRepairs::repair('Dont yOu', 'deu'));
    }

    /** @return list<string> */
    private function fixed(string $cue, string $name = 'film.en.srt'): array
    {
        $result = $this->preview()->fromText(self::srt($cue), $name, FixBuiltInPresets::SAFE_TEXT);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_map(static fn($c): string => $c->markup, array_values($result->getValue()['after']->cues));
    }

    /** @return list<FixPreviewGroup> */
    private function changedGroups(string $cue, string $name = 'film.en.srt'): array
    {
        $result = $this->preview()->fromText(self::srt($cue), $name, FixBuiltInPresets::SAFE_TEXT);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_values(array_filter($result->getValue()['groups'], static fn(FixPreviewGroup $group): bool => $group->changed));
    }

    private static function srt(string $cue): string
    {
        return "1\n00:00:01,000 --> 00:00:04,000\n" . $cue . "\n\n";
    }

    private function preview(): FixPreview
    {
        if ($this->preview === null) {
            $config = self::createStub(Config::class);
            $config->method('getAppDir')->willReturn(dirname(__DIR__, 5));
            $this->preview = (new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview;
        }

        return $this->preview;
    }
}
