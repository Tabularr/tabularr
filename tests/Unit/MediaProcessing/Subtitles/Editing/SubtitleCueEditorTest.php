<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Editing;

use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Editing\SubtitleCueEditor;
use PHPUnit\Framework\Attributes\CoversClass;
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

    public function testTheCuesComeWithTheirKeysTimesAndText(): void
    {
        $cues = $this->editor()->cues(self::SRT, 'Show.en.srt')->getValue();

        self::assertCount(3, $cues);
        self::assertSame(3000, $cues[1]['start']);
        self::assertSame(4500, $cues[1]['end']);
        self::assertSame("Visit ads.example for more.\nI'll be right back.", $cues[1]['text']);
        self::assertStringStartsWith('3000:', $cues[1]['key']);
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

    public function testAWebVttFileCannotBeEdited(): void
    {
        self::assertFalse(SubtitleCueEditor::canEdit('vtt'));
        self::assertTrue(SubtitleCueEditor::canEdit('ASS'));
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
