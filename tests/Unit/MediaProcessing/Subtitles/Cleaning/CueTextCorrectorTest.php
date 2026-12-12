<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;

/**
 * Covers {@see CueTextCorrector}. With every correction on, each expected text is what
 * `SrtParsingRule` produced when it made these repairs as it parsed.
 */
final class CueTextCorrectorTest extends TestCase
{
    private CueTextCorrector $corrector;

    protected function setUp(): void
    {
        $this->corrector = new CueTextCorrector(FileTransferFactory::silentLogger());
    }

    /**
     * @param list<CueTextCorrection> $applied
     */
    #[DataProvider('everyCorrectionProvider')]
    public function testEveryCorrectionOnGivesTheTextTheParserGave(string $text, string $expected, array $applied): void
    {
        $corrected = $this->corrector->correctText($text, 10, CueTextCorrection::cases());

        self::assertSame($expected, $corrected['text']);
        self::assertSame($applied, $corrected['applied']);
    }

    /** @return array<string, array{string, string, list<CueTextCorrection>}> */
    public static function everyCorrectionProvider(): array
    {
        return [
            'music note mojibake' => ['Hello â™ª world', 'Hello ♪ world', [CueTextCorrection::BrokenCharacters]],
            'replacement character note' => ['�™? la', '♪ la', [CueTextCorrection::BrokenCharacters]],
            'question mark note' => ['â™? la', '♪ la', [CueTextCorrection::BrokenCharacters]],
            'short note mojibake' => ['â™ la', '♪ la', [CueTextCorrection::BrokenCharacters]],
            'pilcrow' => ['¶ Sing ¶', '♪ Sing ♪', [CueTextCorrection::MusicNotes]],
            'the s m tag' => ['<s m/> tune', '♪ tune', [CueTextCorrection::MusicNotes]],
            'a cue wrapped in hashes' => ['#La la la#', '♪La la la♪', [CueTextCorrection::MusicNotes]],
            'hashes across two rows' => ["# La\nla #", "♪ La\nla ♪", [CueTextCorrection::MusicNotes]],
            'apostrophe mojibake' => ['It\'s â€™ok', 'It\'s \'ok', [CueTextCorrection::BrokenCharacters]],
            'ellipsis mojibake' => ['Wait â€¦ what', 'Wait … what', [CueTextCorrection::BrokenCharacters]],
            'ellipsis mojibake that lost its middle' => ["-Well, I didn't.\n-â¦that's-- Oh, okay.", "-Well, I didn't.\n-…that's-- Oh, okay.", [CueTextCorrection::BrokenCharacters]],
            'ellipsis mojibake with a control character' => ["â\u{80}¦so", '…so', [CueTextCorrection::BrokenCharacters]],
            'e acute mojibake' => ['CafΓ© and CafГ©', 'Café and Café', [CueTextCorrection::BrokenCharacters]],
            'hard spaces' => ['a\\hb\\h', 'a b', [CueTextCorrection::EscapeCodes]],
            'hard spaces in a row between words' => ['ten\\h\\hpast', 'ten past', [CueTextCorrection::EscapeCodes]],
            'a hard space at the edge of a line' => ["\\hHello\\h\nthere", "Hello\nthere", [CueTextCorrection::EscapeCodes]],
            'escaped quotes' => ['say \\"hi\\"', 'say "hi"', [CueTextCorrection::EscapeCodes]],
            'several at once' => ["#¶ mixed â€™ \\h#\n10", "#♪ mixed ' #", [
                CueTextCorrection::MusicNotes,
                CueTextCorrection::BrokenCharacters,
                CueTextCorrection::EscapeCodes,
                CueTextCorrection::StrayCueNumbers,
            ]],
            'plain text' => ['Plain', 'Plain', []],
        ];
    }

    /**
     * A stray cue number is one near the cue's own, give or take two, on the last row.
     *
     * @param non-empty-string $trailing
     */
    #[DataProvider('strayNumberProvider')]
    public function testATrailingNumberNearTheCuesOwnNumberIsRemoved(string $trailing, string $expected): void
    {
        $corrected = $this->corrector->correctText("Hello\n" . $trailing, 10, [CueTextCorrection::StrayCueNumbers]);

        self::assertSame($expected, $corrected['text']);
    }

    /** @return array<string, array{string, string}> */
    public static function strayNumberProvider(): array
    {
        return [
            'two below' => ['8', 'Hello'],
            'one below' => ['9', 'Hello'],
            'the number' => ['10', 'Hello'],
            'one above' => ['11', 'Hello'],
            'two above' => ['12', 'Hello'],
            'three below is kept' => ['7', "Hello\n7"],
            'three above is kept' => ['13', "Hello\n13"],
            'a longer number is kept' => ['101', "Hello\n101"],
        ];
    }

    /**
     * The number and the timing of another cue, left inside a cue's text when that cue's block
     * was malformed, are removed, and the text on each side of them stays.
     */
    #[DataProvider('malformedTimingLineProvider')]
    public function testAMalformedTimingLineInsideACueIsRemoved(string $text, string $expected): void
    {
        $corrected = $this->corrector->correctText($text, 40, [CueTextCorrection::MalformedTimingLines]);

        self::assertSame($expected, $corrected['text']);
        self::assertSame([CueTextCorrection::MalformedTimingLines], $corrected['applied']);
    }

    /** @return array<string, array{string, string}> */
    public static function malformedTimingLineProvider(): array
    {
        return [
            'a number, a broken time, and a time inside a line' => ['We waited by the river ? 412 00:31: 00:31:07,250 ?And then the boat came back ?', 'We waited by the river ? ?And then the boat came back ?'],
            'a whole timing line on rows of its own' => ["Where did you go?\n57\n00:04:01,200 --> 00:04:03,900\nI was right here.", "Where did you go?\nI was right here."],
            'a whole timing line inside a line' => ['Wait 57 00:04:01,200 --> 00:04:03,900 for me', 'Wait for me'],
            'a timing line that ends the cue' => ['Hold on 88 00:10:11,000', 'Hold on'],
            'a timing line that starts the cue' => ['88 00:10:11.000 --> 00:10: Hold on', 'Hold on'],
            'a time without its cue number' => ['Hold 00:10:11,000 --> 00:10:13,500 on', 'Hold on'],
            'two times joined by a tilde inside a line' => ['Go somewhere with the "hot" crowd? 00:03:30.800 ~ 00:03:32.580 To a place with a good crowd...', 'Go somewhere with the "hot" crowd? To a place with a good crowd...'],
            'a cue number and a tilde timing on rows of their own' => ["It's lifted more, right?
7
00:00:51,500 ~ 00:00:53,200
It's all about volume", "It's lifted more, right?
It's all about volume"],
            'a tilde and the time after it' => ['~ 00:10:06.200 Congratulations.', 'Congratulations.'],
        ];
    }

    /** A cue that only mentions a time or a number keeps its text, because no timing line holds it. */
    #[DataProvider('timeOrNumberProvider')]
    public function testACueThatOnlyMentionsATimeOrANumberIsKept(string $text): void
    {
        self::assertSame(['text' => $text, 'applied' => []], $this->corrector->correctText($text, 40, CueTextCorrection::cases()));
    }

    /** @return array<string, array{string}> */
    public static function timeOrNumberProvider(): array
    {
        return [
            'a time of day' => ['Meet me at 10:30'],
            'a room number' => ['Room 299'],
            'a room and a time' => ['Room 299 at 10:30.'],
            'a time with seconds' => ['The train leaves at 12:00:00 sharp.'],
            'a race time' => ['He ran it in 1:02:03 flat.'],
            'a score and a count' => ['It was 2:1 after 90 minutes.'],
            'a version number' => ['Version 1.2.3, released in 2011.'],
            'a WebVTT karaoke time tag' => ['Karaoke <00:00:05.500>word'],
            'a karaoke time tag after a number' => ['Count 3 <00:00:05.500>three'],
            'a timestamp read out in dialogue' => ['At 00:00:10,000 we leave.'],
            'a tape timecode read out in dialogue' => ['The cut starts at 01:02:03.456 on the tape.'],
            'a lyric between tildes' => ['~ We will rock you ~'],
        ];
    }

    public function testTheStrayNumberWindowFloorsAtZero(): void
    {
        self::assertSame('Hello', $this->corrector->correctText("Hello\n0", 1, [CueTextCorrection::StrayCueNumbers])['text']);
    }

    /** Each correction runs alone, and leaves what the others repair. */
    public function testACorrectionThatIsOffLeavesItsPatternAlone(): void
    {
        $text = "¶ â€™ \\h\n10";

        self::assertSame("♪ â€™ \\h\n10", $this->corrector->correctText($text, 10, [CueTextCorrection::MusicNotes])['text']);
        self::assertSame("¶ ' \\h\n10", $this->corrector->correctText($text, 10, [CueTextCorrection::BrokenCharacters])['text']);
        self::assertSame("¶ â€™ \n10", $this->corrector->correctText($text, 10, [CueTextCorrection::EscapeCodes])['text']);
        self::assertSame('¶ â€™ \\h', $this->corrector->correctText($text, 10, [CueTextCorrection::StrayCueNumbers])['text']);
        self::assertSame(['text' => $text, 'applied' => []], $this->corrector->correctText($text, 10, []));
    }

    /** PCRE refuses a `/u` pattern on invalid UTF-8, and the cue keeps its text rather than emptying. */
    public function testTextThatIsNotUtf8IsKept(): void
    {
        $text = "Caf\xE9 \\h";

        self::assertSame(['text' => $text, 'applied' => []], $this->corrector->correctText($text, 1, [CueTextCorrection::EscapeCodes]));
    }

    public function testCorrectingAFileRecordsEachLineAndMarksTheFile(): void
    {
        $file = self::file('a.srt', ['¶ Sing ¶', 'Plain']);

        $this->corrector->correctFile($file, CueTextCorrection::cases());

        [$sung, $plain] = $file->getLines();
        self::assertSame('♪ Sing ♪', $sung->getText());
        self::assertSame('¶ Sing ¶', $sung->getCleanerData()->getTextBeforeCorrections());
        self::assertSame([CueTextCorrection::MusicNotes], $sung->getCleanerData()->getCorrections());
        self::assertTrue($plain->getCleanerData()->isCorrected(), 'A line the pass left alone still counts as corrected.');
        self::assertSame([], $plain->getCleanerData()->getCorrections());
        self::assertSame([SubtitleChangeReason::CueTextCorrected], $file->getChangeReasons());
        self::assertTrue($file->hasSubstantiveChange());
    }

    public function testAFileNothingChangedStaysUnmodified(): void
    {
        $file = self::file('a.srt', ['¶ Sing ¶']);

        $this->corrector->correctFile($file, [CueTextCorrection::EscapeCodes]);

        self::assertSame('¶ Sing ¶', $file->getLines()[0]->getText());
        self::assertFalse($file->isModified());
    }

    /** A converted subtitle that is then cleaned keeps the converter's pass. */
    public function testALineIsCorrectedOnce(): void
    {
        $file = self::file('a.srt', ["Hello\n2\n3", "There\n3\n4"]);

        $this->corrector->correctFile($file, CueTextCorrection::cases());
        $this->corrector->correctFile($file, CueTextCorrection::cases());

        self::assertSame("Hello\n2", $file->getLines()[0]->getText(), 'A second pass would remove the 2 as well.');
        self::assertSame("Hello\n2\n3", $file->getLines()[0]->getCleanerData()->getTextBeforeCorrections());
    }

    /**
     * A number below the text of one cue among many is one a player shows, as a count or a score
     * near the cue's own number is, so Remove Stray Cue Numbers keeps it. It took such a number
     * away, so cue 4 reading Ça over 4 lost the 4.
     */
    public function testANumberBelowOneCueAmongManyStays(): void
    {
        $file = self::file('a.srt', ['Hello', 'There', 'The count is', "Ça\n4", 'Now', 'Go']);

        $this->corrector->correctFile($file, [CueTextCorrection::StrayCueNumbers]);

        self::assertSame("Ça\n4", $file->getLines()[3]->getText());
        self::assertFalse($file->isModified());
    }

    /** A subtitle that carries its cue numbers below the text of most cues loses every one of them. */
    public function testTheCueNumbersBelowMostCuesAreRemoved(): void
    {
        $file = self::file('a.srt', ["Hello\n1", "There\n2", 'Now', "Go\n4"]);

        $this->corrector->correctFile($file, [CueTextCorrection::StrayCueNumbers]);

        self::assertSame(['Hello', 'There', 'Now', 'Go'], array_map(static fn($line): string => $line->getText(), $file->getLines()));
    }

    /** `\h` is the hard space of an ASS file, whose text the corrections never touched. */
    public function testAnAssFileIsRecordedWithNothingApplied(): void
    {
        $file = self::file('a.ass', ['Hello\\hworld ¶']);

        $this->corrector->correctFile($file, CueTextCorrection::cases());

        self::assertSame('Hello\\hworld ¶', $file->getLines()[0]->getText());
        self::assertTrue($file->getLines()[0]->getCleanerData()->isCorrected());
        self::assertFalse($file->isModified());
    }

    public function testTheSentenceNamesEachCorrection(): void
    {
        self::assertSame('', CueTextCorrection::sentence([]));
        self::assertSame('Corrects music notes.', CueTextCorrection::sentence([CueTextCorrection::MusicNotes]));
        self::assertSame(
            'Corrects broken characters, escape codes, and a stray cue number.',
            CueTextCorrection::sentence([CueTextCorrection::BrokenCharacters, CueTextCorrection::EscapeCodes, CueTextCorrection::StrayCueNumbers]),
        );
    }

    /** @param list<string> $texts */
    private static function file(string $name, array $texts): SubtitleFile
    {
        $file = new SubtitleFile('/subs/' . $name, new SubtitleCleanerFileData());
        $factory = new SubtitleLineFactory();
        $lines = [];
        foreach ($texts as $index => $text) {
            $line = $factory->create();
            $line->setIndex($index + 1);
            $line->setText($text);
            $lines[] = $line;
        }
        $file->setLines($lines);

        return $file;
    }
}
