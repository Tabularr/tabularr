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

    public function testOnlyEnglishTextIsRepaired(): void
    {
        self::assertSame([], OcrMisreadings::of('fra'));
        self::assertSame('Dont yOu', OcrRepairs::repair('Dont yOu', 'deu'));
    }

    /** @return list<string> */
    private function fixed(string $cue): array
    {
        $result = $this->preview()->fromText(self::srt($cue), 'film.en.srt', FixBuiltInPresets::SAFE_TEXT);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return array_map(static fn($c): string => $c->markup, array_values($result->getValue()['after']->cues));
    }

    /** @return list<FixPreviewGroup> */
    private function changedGroups(string $cue): array
    {
        $result = $this->preview()->fromText(self::srt($cue), 'film.en.srt', FixBuiltInPresets::SAFE_TEXT);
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
