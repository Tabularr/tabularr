<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Editing;

use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Editing\SubtitleCueEditor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleCleanerFactory;

#[CoversClass(SubtitleCueEditor::class)]
final class SubtitleCueEditorTest extends TestCase
{
    private const string SRT = "1\r\n00:00:01,000 --> 00:00:02,000\r\nHello there.\r\n\r\n"
        . "2\r\n00:00:03,000 --> 00:00:04,500\r\nVisit ads.example for more.\r\nI'll be right back.\r\n\r\n"
        . "3\r\n00:00:05,000 --> 00:00:06,000\r\nGoodbye.\r\n";

    private const string ASS = "[Script Info]\nScriptType: v4.00+\n\n[V4+ Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
        . "Style: Sign,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,1,1,8,10,10,10,1\n\n"
        . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: 0,0:00:01.00,0:00:02.00,Sign,,0,0,0,,First line\\NSecond line\n"
        . "Dialogue: 0,0:00:03.00,0:00:04.00,Sign,,0,0,0,,Later\n";

    private const string VTT = "WEBVTT - lab file\r\nKind: captions\r\n\r\nSTYLE\r\n::cue(.y) { color: yellow }\r\n\r\nREGION\r\nid:r1\r\n\r\nNOTE first note\r\n\r\n"
        . "intro\r\n00:00:01.000 --> 00:00:03.000 line:85% align:start\r\n<v Ann>The kettle &amp; the <i>cat</i></v>\r\n\r\n"
        . "NOTE\r\nbetween two\r\n\r\n"
        . "00:00:02.500 --> 00:00:05.000\r\nOne <00:00:03.500>two\r\n\r\n"
        . "3\r\n00:07.000 --> 00:09.000 region:r1\r\nTea,\r\n&nbsp;\r\nthen.\r\n\r\n"
        . 'NOTE last';

    private const string SSA = "[Script Info]\n; a note\nScriptType: v4.00\n\n[V4 Styles]\n"
        . "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, TertiaryColour, BackColour, Bold, Italic, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, AlphaLevel, Encoding\n"
        . "Style: Default,Arial,18,16777215,65535,65535,-2147483640,-1,0,1,3,0,2,30,30,10,0,0\n\n"
        . "[Events]\nFormat: Marked, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
        . "Dialogue: Marked=0,0:00:01.00,0:00:03.00,Default,Ann,0000,0000,0000,, The kettle, it sings.\n"
        . "Dialogue: Marked=0,0:00:02.00,0:00:05.00,Sign,,0000,0000,0000,!Effect,{\\i1}Harbor{\\i0}\\NGate 4\n"
        . 'Comment: Marked=0,0:00:06.00,0:00:07.00,Default,,0000,0000,0000,,a comment';

    public function testTheCuesComeWithTheirKeysTimesAndText(): void
    {
        $cues = $this->editor()->cues(self::SRT, 'Show.en.srt')->getValue();

        self::assertCount(3, $cues);
        self::assertSame(3000, $cues[1]['start']);
        self::assertSame(4500, $cues[1]['end']);
        self::assertSame("Visit ads.example for more.\nI'll be right back.", $cues[1]['text']);
        self::assertStringStartsWith('3000:', $cues[1]['key']);
    }

    /**
     * A staged output waits under a name that ends in `.tabularr-part` and a trash copy under one that
     * ends in `.trashed`, and Edit Cues opens either as the subtitle file it is, an ASS file read with
     * its own events rather than as an SRT file.
     */
    #[DataProvider('waitingAndTrashedNames')]
    public function testAStagedOrTrashedSubtitleOpensAsItsOwnFormat(string $name, string $text, int $count): void
    {
        $cues = $this->editor()->cues($text, $name);

        self::assertTrue($cues->isSuccess(), $cues->getMessage());
        self::assertCount($count, $cues->getValue());
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function waitingAndTrashedNames(): iterable
    {
        yield 'a staged SRT file' => ['/media/Movies/211 (2018)/.tmp/.211 (2018) {tmdb-500919} [Bluray-1080p] -iFT.a1b2c3d4.en.srt.tabularr-part', self::SRT, 3];
        yield 'a staged ASS file' => ['/media/Movies/211 (2018)/.tmp/.211 (2018).a1b2c3d4.en.ass.tabularr-part', self::ASS, 2];
        yield 'a trashed SRT file' => ['/media/.trash/Movies/211 (2018)/211 (2018).en.srt.trashed', self::SRT, 3];
        yield 'a trashed ASS file' => ['/media/.trash/Movies/211 (2018)/211 (2018).en.ass.trashed', self::ASS, 2];
    }

    /**
     * The Edit step reads a subtitle of up to 100,000 cues in a web request, whose memory is 256 MB by
     * default, so a cue takes little more than its own values.
     */
    /** @param \Closure(int): string $cue */
    #[DataProvider('longSubtitles')]
    public function testTheCuesOfALongSubtitleTakeLittleMemory(string $name, string $head, \Closure $cue): void
    {
        $text = $head;
        for ($at = 0; $at < 20_000; $at++) {
            $text .= $cue($at);
        }
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $cues = $this->editor()->cues($text, $name)->getValue();

        self::assertCount(20_000, $cues);
        self::assertLessThan(40, (memory_get_peak_usage() - $before) / 1_000_000, 'in megabytes');
    }

    /** @return iterable<string, array{string, string, callable(int): string}> */
    public static function longSubtitles(): iterable
    {
        $time = static fn(int $at, string $point): string => gmdate('H:i:s', $at) . $point . '000';
        $text = 'The harbor lamp was lit long before the boats came home to the quay';
        yield 'SRT' => ['a.srt', '', static fn(int $at): string => ($at + 1) . "\n" . $time($at, ',') . ' --> ' . $time($at + 1, ',') . "\n{$text} {$at}\n\n"];
        yield 'WebVTT' => ['a.vtt', "WEBVTT\n\n", static fn(int $at): string => $time($at, '.') . ' --> ' . $time($at + 1, '.') . "\n{$text} {$at}\n\n"];
        yield 'ASS' => ['a.ass', "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n", static fn(int $at): string => 'Dialogue: 0,' . substr($time($at, '.'), 1, 10) . ',' . substr($time($at + 1, '.'), 1, 10) . ",Default,,0,0,0,,{$text} {$at}\n"];
    }

    public function testTheListAsItWasChangesNothing(): void
    {
        $written = $this->editor()->write(self::SRT, 'Show.en.srt', $this->asRead(self::SRT, 'Show.en.srt'))->getValue();

        self::assertFalse($written['changed']);
        self::assertSame(self::SRT, $written['bytes']);
    }

    public function testAnEditedSplitDeletedAndInsertedCueAreWrittenWithTheFilesLineEndings(): void
    {
        $cues = $this->asRead(self::SRT, 'Show.en.srt');
        // The ad is cut out of the second cue, which is then split in two, and the last is deleted.
        $edited = [
            $cues[0],
            new EditedCue(3000, 3700, "I'll be", $cues[1]->from),
            new EditedCue(3700, 4500, 'right back.', $cues[1]->from),
            new EditedCue(7000, 8000, 'A new cue.'),
        ];

        $written = $this->editor()->write(self::SRT, 'Show.en.srt', $edited)->getValue();

        self::assertTrue($written['changed']);
        self::assertSame(
            "1\r\n00:00:01,000 --> 00:00:02,000\r\nHello there.\r\n\r\n"
            . "2\r\n00:00:03,000 --> 00:00:03,700\r\nI'll be\r\n\r\n"
            . "3\r\n00:00:03,700 --> 00:00:04,500\r\nright back.\r\n\r\n"
            . "4\r\n00:00:07,000 --> 00:00:08,000\r\nA new cue.\r\n",
            $written['bytes'],
        );
    }

    public function testACueWithNoTextIsLeftOut(): void
    {
        $cues = $this->asRead(self::SRT, 'Show.en.srt');
        $cues[2] = new EditedCue($cues[2]->startMs, $cues[2]->endMs, '  ', $cues[2]->from);

        $bytes = $this->editor()->write(self::SRT, 'Show.en.srt', array_values($cues))->getValue()['bytes'];

        self::assertStringNotContainsString('00:00:05,000', $bytes);
    }

    public function testAnAssCueKeepsItsStyleAndTakesItsLineBreaksBack(): void
    {
        $cues = $this->asRead(self::ASS, 'Show.en.ass');
        self::assertSame("First line\nSecond line", $cues[0]->text);
        $cues[0] = new EditedCue(1000, 2500, "First line\nEdited line", $cues[0]->from);

        $bytes = $this->editor()->write(self::ASS, 'Show.en.ass', $cues)->getValue()['bytes'];

        self::assertStringContainsString('Dialogue: 0,0:00:01.00,0:00:02.50,Sign,,0,0,0,,First line\NEdited line', $bytes);
        self::assertStringContainsString('Dialogue: 0,0:00:03.00,0:00:04.00,Sign,,0,0,0,,Later', $bytes);
    }

    public function testACueFromAnotherVersionOfTheFileIsRefused(): void
    {
        $result = $this->editor()->write(self::SRT, 'Show.en.srt', [new EditedCue(1000, 2000, 'Hi', '1000:not-a-cue')]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no longer match', $result->getMessage());
    }

    public function testEveryTextFormatCanBeEditedAndNoPictureFormat(): void
    {
        foreach (['srt', 'ASS', 'ssa', 'vtt'] as $extension) {
            self::assertTrue(SubtitleCueEditor::canEdit($extension), $extension);
        }
        foreach (['sup', 'idx', 'sub', 'smi'] as $extension) {
            self::assertFalse(SubtitleCueEditor::canEdit($extension), $extension);
        }
    }

    public function testAWebVttFileShowsItsTagsAndItsSignsAndNotItsSettings(): void
    {
        $cues = $this->editor()->cues(self::VTT, 'Show.en.vtt')->getValue();

        self::assertSame([
            [1000, 3000, '<v Ann>The kettle & the <i>cat</i></v>'],
            [2500, 5000, 'One <00:00:03.500>two'],
            [7000, 9000, "Tea,\n\nthen."],
        ], array_map(static fn(array $cue): array => [$cue['start'], $cue['end'], $cue['text']], $cues));
    }

    public function testAWebVttFileNobodyChangedIsTheSameByteForByte(): void
    {
        self::assertSame(
            ['bytes' => self::VTT, 'changed' => false],
            $this->editor()->write(self::VTT, 'Show.en.vtt', $this->asRead(self::VTT, 'Show.en.vtt'))->getValue(),
        );
    }

    public function testAChangedWebVttFileKeepsEverythingThePersonDidNotChange(): void
    {
        $cues = $this->asRead(self::VTT, 'Show.en.vtt');
        self::assertCount(3, $cues);
        $edited = [$cues[0], new EditedCue(2500, 5500, 'One <00:00:03.500>two & <three>', $cues[1]->from), $cues[2]];

        self::assertSame(
            str_replace(
                "00:00:02.500 --> 00:00:05.000\r\nOne <00:00:03.500>two\r\n",
                "00:00:02.500 --> 00:00:05.500\r\nOne <00:00:03.500>two &amp; &lt;three>\r\n",
                self::VTT,
            ),
            $this->bytes(self::VTT, 'Show.en.vtt', $edited),
        );
    }

    public function testASplitAnInsertedAndAMovedWebVttCueTakeTheSettingsAndOnlyTheFirstHalfTheIdentifier(): void
    {
        $cues = $this->asRead(self::VTT, 'Show.en.vtt');
        $edited = [
            new EditedCue(1000, 2000, '<v Ann>The kettle', $cues[0]->from),
            new EditedCue(2000, 3000, 'the cat</v>', $cues[0]->from),
            $cues[2],
            new EditedCue(3500, 4000, "00:00:01.000 --> 00:00:02.000\n\nnew"),
            // The second cue moves past the last one.
            new EditedCue(10000, 12500, $cues[1]->text, $cues[1]->from),
        ];

        self::assertSame(
            "WEBVTT - lab file\r\nKind: captions\r\n\r\nSTYLE\r\n::cue(.y) { color: yellow }\r\n\r\nREGION\r\nid:r1\r\n\r\nNOTE first note\r\n\r\n"
            . "intro\r\n00:00:01.000 --> 00:00:02.000 line:85% align:start\r\n<v Ann>The kettle\r\n\r\n"
            . "00:00:02.000 --> 00:00:03.000 line:85% align:start\r\nthe cat</v>\r\n\r\n"
            . "00:00:03.500 --> 00:00:04.000 line:85% align:start\r\n00:00:01.000 --&gt; 00:00:02.000\r\n&nbsp;\r\nnew\r\n\r\n"
            . "NOTE\r\nbetween two\r\n\r\n"
            . "3\r\n00:07.000 --> 00:09.000 region:r1\r\nTea,\r\n&nbsp;\r\nthen.\r\n\r\n"
            . "00:00:10.000 --> 00:00:12.500\r\nOne <00:00:03.500>two\r\n\r\n"
            . 'NOTE last',
            $this->bytes(self::VTT, 'Show.en.vtt', $edited),
        );
    }

    public function testAMergedWebVttCueKeepsTheIdentifierAndTheSettingsOfTheFirst(): void
    {
        $cues = $this->asRead(self::VTT, 'Show.en.vtt');

        $bytes = $this->bytes(self::VTT, 'Show.en.vtt', [new EditedCue(1000, 5000, "Both\nlines", $cues[0]->from), $cues[2]]);

        self::assertStringContainsString("intro\r\n00:00:01.000 --> 00:00:05.000 line:85% align:start\r\nBoth\r\nlines\r\n\r\nNOTE\r\nbetween two\r\n\r\n3\r\n", $bytes);
    }

    public function testAWebVttFileWithCuesAndNoBlankLinesOrNoHeaderStaysReadable(): void
    {
        $text = "00:01.000 --> 00:02.000\nOne\n00:03.000 --> 00:04.000\nTwo";
        $cues = $this->asRead($text, 'a.vtt');
        self::assertCount(2, $cues);

        self::assertSame(
            "WEBVTT\n\n00:01.000 --> 00:02.000\nOne\n\n00:02.100 --> 00:02.500\nNew\n\n00:03.000 --> 00:04.000\nTwo\n\n00:05.000 --> 00:06.000\nEnd",
            $this->bytes($text, 'a.vtt', [...$cues, new EditedCue(2100, 2500, 'New'), new EditedCue(5000, 6000, 'End')]),
        );
    }

    public function testAWebVttFileInUtf16KeepsItsEncoding(): void
    {
        $text = "\xFF\xFE" . mb_convert_encoding("WEBVTT\n\n00:01.000 --> 00:02.000\nOne\n", 'UTF-16LE', 'UTF-8');
        $cues = $this->asRead($text, 'a.vtt');

        self::assertSame(
            "\xFF\xFE" . mb_convert_encoding("WEBVTT\n\n00:01.000 --> 00:02.000\nשלום\n", 'UTF-16LE', 'UTF-8'),
            $this->bytes($text, 'a.vtt', [new EditedCue(1000, 2000, 'שלום', $cues[0]->from)]),
        );
    }

    public function testAnSsaFileStaysSsaWithItsOwnFieldsAndStyles(): void
    {
        $cues = $this->asRead(self::SSA, 'Show.en.ssa');
        self::assertSame("{\\i1}Harbor{\\i0}\nGate 4", $cues[1]->text);
        self::assertSame(self::SSA, $this->bytes(self::SSA, 'Show.en.ssa', $cues));

        $edited = [
            $cues[0],
            new EditedCue(2000, 3000, "{\\i1}Harbor{\\i0}\nGate 5", $cues[1]->from),
            new EditedCue(3000, 5000, 'Second half', $cues[1]->from),
            $cues[2],
            new EditedCue(6500, 6900, 'After the comment'),
        ];
        self::assertSame(
            str_replace(
                "Dialogue: Marked=0,0:00:02.00,0:00:05.00,Sign,,0000,0000,0000,!Effect,{\\i1}Harbor{\\i0}\\NGate 4\n",
                "Dialogue: Marked=0,0:00:02.00,0:00:03.00,Sign,,0000,0000,0000,!Effect,{\\i1}Harbor{\\i0}\\NGate 5\n"
                . "Dialogue: Marked=0,0:00:03.00,0:00:05.00,Sign,,0000,0000,0000,!Effect,Second half\n",
                self::SSA,
            ) . "\nDialogue: Marked=0,0:00:06.50,0:00:06.90,Sign,,0000,0000,0000,!Effect,After the comment",
            $this->bytes(self::SSA, 'Show.en.ssa', $edited),
            'The new cue takes the style of the last cue a player shows, not of the comment before it.',
        );
    }

    /**
     * A track of an MKV whose clock starts far from 0 is shown on the clock the player shows,
     * 599.979 seconds earlier here, and written back on the file's own clock. A cue whose time
     * the person left keeps the time the file holds, though the ASS format rounds the time shown
     * to a hundredth, and a cue they moved or inserted takes the time they gave it on the file's
     * clock, so a save moves no cue the person did not move.
     */
    public function testCuesEditedOnThePlayersClockAreWrittenBackOnTheFilesOwnClock(): void
    {
        $file = str_replace(['0:00:01.00,0:00:02.00', '0:00:03.00,0:00:04.00'], ['0:10:01.00,0:10:02.00', '0:10:03.00,0:10:04.00'], self::ASS);
        $shown = str_replace(['0:00:01.00,0:00:02.00', '0:00:03.00,0:00:04.00'], ['0:00:01.02,0:00:02.02', '0:00:03.02,0:00:04.02'], self::ASS);
        $cues = $this->asRead($shown, 'track.ass');
        $edited = [
            new EditedCue($cues[0]->startMs, $cues[0]->endMs, "First line\nSecond one", $cues[0]->from),
            new EditedCue(3500, $cues[1]->endMs, 'Later', $cues[1]->from),
            new EditedCue(5000, 6000, 'Inserted'),
        ];

        $onFileClock = $this->editor()->onFileClock($shown, $file, 'track.ass', $edited, 599_979);
        self::assertTrue($onFileClock->isSuccess(), $onFileClock->getMessage());
        $written = $this->editor()->write($file, 'track.ass', $onFileClock->getValue())->getValue();

        self::assertStringContainsString("Dialogue: 0,0:10:01.00,0:10:02.00,Sign,,0,0,0,,First line\\NSecond one\n", $written['bytes']);
        self::assertMatchesRegularExpression('/^Dialogue: 0,0:10:03\.4[78],0:10:04\.00,Sign,,0,0,0,,Later$/m', $written['bytes'], 'A moved cue takes the time the person gave it, on the file\'s clock, to the hundredth ASS keeps.');
        self::assertMatchesRegularExpression('/^Dialogue: 0,0:10:04\.9[78],0:10:05\.9[78],Sign,,0,0,0,,Inserted$/m', $written['bytes']);
        self::assertSame(
            ['bytes' => $file, 'changed' => false],
            $this->editor()->write($file, 'track.ass', $this->editor()->onFileClock($shown, $file, 'track.ass', $this->asRead($shown, 'track.ass'), 599_979)->getValue())->getValue(),
            'The cues as they were shown write the track as it was.',
        );
    }

    /**
     * A cue that ends before the video starts is on no clock the player shows, so the step never
     * listed it, and a save keeps it. A time inside a WebVTT cue's text goes back on the file's
     * clock with the cue.
     */
    public function testAWebVttTrackOnAnotherClockKeepsTheCuesBeforeItsStartAndTheTimesInsideItsText(): void
    {
        $file = "WEBVTT\n\n00:09:00.000 --> 00:09:01.000\nBefore\n\n00:10:01.000 --> 00:10:04.000\nOne <00:10:02.500>two\n\n00:10:05.000 --> 00:10:06.000\nLast <00:10:05.500>one\n";
        $shown = "WEBVTT\n\n00:00:01.000 --> 00:00:04.000\nOne <00:00:02.500>two\n\n00:00:05.000 --> 00:00:06.000\nLast <00:00:05.500>one\n";
        $cues = $this->asRead($shown, 'track.vtt');
        $edited = [new EditedCue(1000, 4000, 'A <00:00:02.700>two', $cues[0]->from), $cues[1]];

        $onFileClock = $this->editor()->onFileClock($shown, $file, 'track.vtt', $edited, 600_000)->getValue();

        self::assertSame(str_replace('One <00:10:02.500>', 'A <00:10:02.700>', $file), $this->bytes($file, 'track.vtt', $onFileClock));
    }

    public function testAnSrtCueNobodyChangedKeepsEveryByte(): void
    {
        $srt = "Made by hand\n\n0\n00:00:01,0 --> 00:00:02,000 X1:1 X2:2 Y1:3 Y2:4\n   - Indented,\n \n  in two parts \n\n\n"
            . "7\n00:00:03,000 --> 00:00:04,000\nChange me\n\n"
            . "9\n00:00:02,500 --> 00:00:06,000\n\n"
            . "4\n00:00:05,000 --> 00:00:06,000\nThe last \t";
        $edited = array_map(
            static fn(EditedCue $cue): EditedCue => $cue->text === 'Change me' ? new EditedCue($cue->startMs, $cue->endMs, 'Changed', $cue->from) : $cue,
            $this->asRead($srt, 'Show.en.srt'),
        );

        self::assertSame(str_replace('Change me', 'Changed', $srt), $this->bytes($srt, 'Show.en.srt', $edited));
    }

    public function testAnSrtFileIsNumberedAgainOnlyWhenItsCuesAreNotTheSameOnes(): void
    {
        $srt = "3\n00:00:01,000 --> 00:00:02,000\nOne \n\n5\n00:00:03,000 --> 00:00:04,000\nTwo\n\n9\n00:00:05,000 --> 00:00:06,000\nThree\n";
        $cues = $this->asRead($srt, 'Show.en.srt');

        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nOne \n\n2\n00:00:05,000 --> 00:00:06,000\nThree\n",
            $this->bytes($srt, 'Show.en.srt', [$cues[0], $cues[2]]),
        );
        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nOne \n\n2\n00:00:02,200 --> 00:00:02,800\nNew\n\n3\n00:00:03,000 --> 00:00:04,000\nTwo\n\n4\n00:00:05,000 --> 00:00:06,000\nThree\n",
            $this->bytes($srt, 'Show.en.srt', [$cues[0], new EditedCue(2200, 2800, 'New'), $cues[1], $cues[2]]),
        );
    }

    public function testALastLineOfDigitsIsNotTakenForTheNumberOfTheNextCue(): void
    {
        $srt = "00:00:01,000 --> 00:00:02,000\nOne\n\n00:00:03,000 --> 00:00:04,000\nTwo\n";
        $cues = $this->asRead($srt, 'Show.en.srt');

        self::assertSame(
            "1\n00:00:01,000 --> 00:00:02,000\nRoom\n42\n\n2\n00:00:03,000 --> 00:00:04,000\nTwo\n",
            $this->bytes($srt, 'Show.en.srt', [new EditedCue(1000, 2000, "Room\n42", $cues[0]->from), $cues[1]]),
        );
    }

    public function testATimingLineTypedInAnSrtCueStaysTextOfThatCue(): void
    {
        $cues = $this->asRead(self::SRT, 'Show.en.srt');
        $typed = "He wrote\n00:00:09,000 --> 00:00:10,000\n00:00:09,000 ~ 00:00:10,000\nand left.";

        $again = $this->asRead($this->bytes(self::SRT, 'Show.en.srt', [new EditedCue(1000, 2000, $typed, $cues[0]->from), $cues[1], $cues[2]]), 'Show.en.srt');

        self::assertSame([$typed, $cues[1]->text, $cues[2]->text], array_map(static fn(EditedCue $cue): string => $cue->text, $again));
    }

    public function testAWebVttCueGivenItsFirstTextKeepsTheBlankLineAfterIt(): void
    {
        $vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n\nsecond\n00:00:03.000 --> 00:00:04.000\nTwo\n\nNOTE end\n";
        $cues = $this->asRead($vtt, 'a.vtt');

        self::assertSame(
            str_replace("02.000\n\n", "02.000\nOne\n\n", $vtt),
            $this->bytes($vtt, 'a.vtt', [new EditedCue(1000, 2000, 'One', $cues[0]->from), $cues[1]]),
        );
    }

    /** A player ends a cue at an empty line alone, so a line of spaces is a line of its text. */
    public function testALineOfSpacesIsALineOfAWebVttCue(): void
    {
        $vtt = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nOne\n \nafter it\n\n00:00:03.000 --> 00:00:04.000\nTwo\n";
        $cues = $this->asRead($vtt, 'a.vtt');

        self::assertSame("One\n \nafter it", $cues[0]->text);
        self::assertSame("WEBVTT\n\n00:00:03.000 --> 00:00:04.000\nTwo\n", $this->bytes($vtt, 'a.vtt', [$cues[1]]));
    }

    /** A player shows the soft break as a space unless the file's wrap style says otherwise, and `\N` always as a break. */
    public function testAnEditedAssCueKeepsItsSoftBreaks(): void
    {
        $ass = str_replace('First line\\NSecond line', '{\\an8}One\\nsoft\\Nhard\\hline\\N', self::ASS);
        $cues = $this->asRead($ass, 'a.ass');
        self::assertSame("{\\an8}One\nsoft\nhard\\hline\n", $cues[0]->text);
        $with = fn(string $text): string => $this->bytes($ass, 'a.ass', [new EditedCue(1000, 2000, $text, $cues[0]->from), $cues[1]]);

        self::assertSame(str_replace('hard', 'firm', $ass), $with("{\\an8}One\nsoft\nfirm\\hline\n"));
        self::assertSame(str_replace('One\\nsoft\\Nhard', 'Zero\\NOne\\nsoft\\Nhard', $ass), $with("{\\an8}Zero\nOne\nsoft\nhard\\hline\n"));
        self::assertSame(str_replace('\\Nhard\\hline\\N', '\\Nhard\\hline\\Nmore\\N', $ass), $with("{\\an8}One\nsoft\nhard\\hline\nmore\n"));
    }

    /** @param list<EditedCue> $edited */
    private function bytes(string $text, string $name, array $edited): string
    {
        $written = $this->editor()->write($text, $name, $edited);
        self::assertTrue($written->isSuccess(), $written->getMessage());

        return $written->getValue()['bytes'];
    }

    /**
     * What a save writes for an ASS or SSA file. The video of the Edit step shows an unsaved list through
     * the same rules in the browser, which tests/js/subtitle-ass-file.test.js holds to these examples.
     */
    public function testAnEditedEventFileIsTheOneTheBrowserShows(): void
    {
        $examples = Json::decodeArrayOrEmpty((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/edited-event-files.json'));
        self::assertNotSame([], $examples);
        /** @var array{name: string, extension: string, file: string, cues: list<array{start: int, end: int, text: string, from: int|null}>, written: string} $example */
        foreach ($examples as $example) {
            $name = 'a.' . $example['extension'];
            $keys = array_column($this->editor()->cues($example['file'], $name)->getValue(), 'key');
            $edited = array_map(
                static fn(array $cue): EditedCue => new EditedCue($cue['start'], $cue['end'], $cue['text'], $cue['from'] === null ? '' : $keys[$cue['from']]),
                $example['cues'],
            );

            self::assertSame($example['written'], $this->editor()->write($example['file'], $name, $edited)->getValue()['bytes'], $example['name']);
        }
    }

    /** @return list<EditedCue> */
    private function asRead(string $text, string $name): array
    {
        return array_map(
            static fn(array $cue): EditedCue => new EditedCue($cue['start'], $cue['end'], $cue['text'], $cue['key']),
            $this->editor()->cues($text, $name)->getValue(),
        );
    }

    private function editor(): SubtitleCueEditor
    {
        return SubtitleCleanerFactory::cueEditor();
    }
}
