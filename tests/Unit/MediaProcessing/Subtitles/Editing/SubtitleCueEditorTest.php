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
