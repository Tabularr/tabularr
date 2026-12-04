<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Cover\CoverEvent;
use App\MediaProcessing\Subtitles\Cover\CoverText;
use App\MediaProcessing\Subtitles\Cover\CoverTextOptions;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;
use PHPUnit\Framework\TestCase;

/** The padding and break rows of the cover plan's Findings table. */
final class CoverTextTest extends TestCase
{
    private const string NBSP = "\u{00A0}";

    public function testAOneRowCueStartsAndEndsWithANoBreakSpace(): void
    {
        self::assertSame(self::NBSP . 'Come.' . self::NBSP, $this->text('Come.'));
    }

    public function testEveryRowIsPaddedOnBothSidesOfTheBreak(): void
    {
        self::assertSame(
            self::NBSP . 'Have you done it?' . self::NBSP . '\N' . self::NBSP . "It's so beautiful." . self::NBSP,
            $this->text("Have you done it?\nIt's so beautiful."),
        );
    }

    public function testRowsAreHardBreaksWithoutPadding(): void
    {
        self::assertSame('First\NSecond\NThird', $this->text("First\r\nSecond\nThird", new CoverTextOptions(linePadding: false)));
    }

    public function testPaddingWidthRepeatsTheSpace(): void
    {
        $two = self::NBSP . self::NBSP;

        self::assertSame($two . 'Hi' . $two . '\N' . $two . 'There' . $two, $this->text("Hi\nThere", new CoverTextOptions(paddingWidth: 2)));
    }

    public function testThePaddingIsTheEdgeOfTheRow(): void
    {
        self::assertSame(self::NBSP . 'Spaced' . self::NBSP, $this->text("  Spaced \t"));
    }

    public function testTagsBecomeOverridesInsideThePadding(): void
    {
        self::assertSame(
            self::NBSP . "\u{266A} {\\i1}Take a guess{\\i0} \u{266A}" . self::NBSP,
            $this->text("\u{266A} <i>Take a guess</i> \u{266A}"),
        );
    }

    public function testATopCueKeepsItsTagAheadOfThePadding(): void
    {
        self::assertSame('{\an8}' . self::NBSP . 'SIGN' . self::NBSP, $this->text('{\an8}SIGN'));
    }

    public function testEventsCarryTheCueTimesAndSkipACueWithNoText(): void
    {
        $cues = new CueList([
            new Cue(1, 1_000, 2_000, 'One', 'One', false, false, false),
            new Cue(2, 3_000, 4_000, ' ', '<i> </i>', false, false, false),
            new Cue(3, 5_000, 6_000, 'Three', 'Three', false, false, false),
        ]);

        $events = (new CoverText())->events($cues, new CoverTextOptions(linePadding: false));

        self::assertEquals([new CoverEvent(1_000, 2_000, 'One'), new CoverEvent(5_000, 6_000, 'Three')], $events);
    }

    private function text(string $markup, CoverTextOptions $options = new CoverTextOptions()): string
    {
        return (new CoverText())->text($markup, $options);
    }
}
