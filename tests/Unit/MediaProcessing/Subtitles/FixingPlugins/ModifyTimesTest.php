<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\FixingPlugins;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SrtLineFactory;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use App\MediaProcessing\Subtitles\FixingPlugins\ModifyTimes;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * ModifyTimes stretches a short cue's END time toward its ideal end, stopping short of
 * the next cue of the same {\an8} alignment. Intent is asserted on the resulting END
 * value and the SubFixerStats counters (totalShort / totalModified).
 *
 * GAP_BETWEEN_LINES = 25, MAX_LINE_LOOKAHEAD = 5 (real, readonly).
 */
final class ModifyTimesTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter $printer;

    /** @var SrtFile&Stub */
    private SrtFile $srtFile;

    private SubFixerStats $stats;
    private ModifyTimes $plugin;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();
        $this->printer = self::createStub(ConsoleReportPrinter::class);

        /** @var SubFixerTextTools&MockObject $utils */
        $utils = self::createStub(SubFixerTextTools::class);
        /** @var SrtLineFactory&MockObject $srtLineFactory */
        $srtLineFactory = self::createStub(SrtLineFactory::class);

        $this->plugin = new ModifyTimes($this->config, $this->printer, new FixReportCollector(), $utils, $srtLineFactory);

        $this->srtFile = self::createStub(SrtFile::class);
        $this->stats = new SubFixerStats();
        $this->plugin->newFileInit($this->srtFile, $this->stats);
    }

    // Last cue is stretched to its ideal end

    public function testRunExtendsLastShortCueToIdealEnd(): void
    {
        // duration 2000 < idealDuration 5000. Short; last cue. Snap to idealEnd 6000
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame(6000, $line->getEnd());
        $this->assertSame(1, $this->stats->totalShort);
        $this->assertSame(1, $this->stats->totalModified); // 3000 was outside [5999,6001]
    }

    // A cue already longer than ideal is left alone

    public function testRunSkipsCueAlreadyLongerThanIdeal(): void
    {
        // duration 9000 > idealDuration 5000. Not short, untouched
        $line = $this->createLine(start: 1000, end: 10000, idealDuration: 5000, idealEnd: 6000, duration: 9000);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame(10000, $line->getEnd());
        $this->assertSame(0, $this->stats->totalShort);
        $this->assertSame(0, $this->stats->totalModified);
    }

    // Next cue leaves no room. END is left as-is

    public function testRunDoesNotExtendWhenNextCueLeavesNoRoom(): void
    {
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        // next starts only 10ms later to 10 <= GAP_BETWEEN_LINES(25). Abort
        $next = $this->createNeighbor(start: 3010, isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertSame(3000, $line->getEnd());     // unchanged
        $this->assertSame(1, $this->stats->totalShort); // still counted as short
        $this->assertSame(0, $this->stats->totalModified);
    }

    // Next cue is far. Ideal end fits and is used

    public function testRunUsesIdealEndWhenNextCueIsFarEnough(): void
    {
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        // idealEnd(6000)+GAP(25)=6025 < next.start(10000). Ideal fits
        $next = $this->createNeighbor(start: 10000, isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertSame(6000, $line->getEnd());
        $this->assertSame(1, $this->stats->totalModified);
    }

    // The arithmetic, at its boundaries

    // Every branch of this plugin ends in one of two end times. `idealEnd`, or
    // `next.start - GAP`, and each is guarded by a comparison whose bound is one
    // millisecond wide. A bound off by one either leaves a cue short or overlaps it
    // onto the next one, and neither shows up in a Result.

    public function testACueThatEndsExactlyAtItsIdealEndIsNotCountedAsModified(): void
    {
        // The ±1 window around idealEnd is what keeps a re-run from reporting the same
        // file as changed forever. Landing dead center is not a change.
        $line = $this->createLine(start: 1000, end: 6000, idealDuration: 5000, idealEnd: 6000, duration: 2000);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame(6000, $line->getEnd());
        $this->assertSame(1, $this->stats->totalShort);
        $this->assertSame(0, $this->stats->totalModified);
    }

    public function testACueOneMillisecondInsideTheWindowIsNotCountedAsModifiedEither(): void
    {
        // The window is inclusive: 5999 and 6001 both count as "already there".
        foreach ([5999, 6001] as $end) {
            $stats = new SubFixerStats();
            $srtFile = self::createStub(SrtFile::class);
            $line = $this->createLine(start: 1000, end: $end, idealDuration: 5000, idealEnd: 6000, duration: 2000);
            $srtFile->method('getLines')->willReturn([$line]);
            $this->plugin->newFileInit($srtFile, $stats);

            $this->plugin->run();

            $this->assertSame(6000, $line->getEnd());
            $this->assertSame(0, $stats->totalModified, 'end ' . $end . ' is inside the window');
        }
    }

    public function testACueTwoMillisecondsOutsideTheWindowIsCountedAsModified(): void
    {
        $line = $this->createLine(start: 1000, end: 5998, idealDuration: 5000, idealEnd: 6000, duration: 2000);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame(1, $this->stats->totalModified);
    }

    public function testACueExactlyAtItsIdealDurationIsStillTreatedAsShort(): void
    {
        // The guard is `duration > ideal. Skip`, so equal is NOT skipped. That is what
        // lets a cue sitting exactly on its ideal duration still be re-anchored to its
        // ideal END, which is a different number.
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 2000, idealEnd: 6000, duration: 2000);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame(1, $this->stats->totalShort);
        $this->assertSame(6000, $line->getEnd());
    }

    public function testACueOneMillisecondOverItsIdealDurationIsSkipped(): void
    {
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 2000, idealEnd: 6000, duration: 2001);
        $this->srtFile->method('getLines')->willReturn([$line]);

        $this->plugin->run();

        $this->assertSame(0, $this->stats->totalShort);
        $this->assertSame(3000, $line->getEnd());
    }

    public function testAGapExactlyEqualToTheMinimumIsStillTooTight(): void
    {
        // `next.start - end <= GAP. Abort`: exactly GAP is not room.
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        $next = $this->createNeighbor(start: 3000 + $this->config->GAP_BETWEEN_LINES, isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertSame(3000, $line->getEnd());
        $this->assertSame(0, $this->stats->totalModified);
    }

    public function testOneMillisecondMoreThanTheMinimumGapIsEnoughToStretchInto(): void
    {
        // Not enough for the ideal end, but enough to move up to the gap boundary.
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        $nextStart = 3000 + $this->config->GAP_BETWEEN_LINES + 1;
        $next = $this->createNeighbor(start: $nextStart, isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        // Butted up against the next cue, one gap short of it. Never overlapping it.
        $this->assertSame($nextStart - $this->config->GAP_BETWEEN_LINES, $line->getEnd());
        $this->assertSame(1, $this->stats->totalMaxGapReached);
    }

    public function testTheIdealEndIsUsedOnlyWhenItPlusAGapStillFitsBeforeTheNextCue(): void
    {
        // Exactly `idealEnd + GAP === next.start` does NOT fit. The comparison is
        // strict, so the cue is clamped to the gap boundary instead.
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        $nextStart = 6000 + $this->config->GAP_BETWEEN_LINES;
        $next = $this->createNeighbor(start: $nextStart, isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertSame($nextStart - $this->config->GAP_BETWEEN_LINES, $line->getEnd());
        $this->assertSame(1, $this->stats->totalMaxGapReached);
    }

    public function testOneMillisecondMoreRoomLetsTheIdealEndBeUsed(): void
    {
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        $next = $this->createNeighbor(start: 6000 + $this->config->GAP_BETWEEN_LINES + 1, isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        $this->assertSame(6000, $line->getEnd());
        // The ideal-end branch does not count as "max gap reached", that counter names
        // the clamp, not the fit.
        $this->assertSame(0, $this->stats->totalMaxGapReached);
    }

    public function testAMangledPairThatWouldProduceANegativeDurationIsLeftAlone(): void
    {
        // `next.start - start - GAP < 0`. The next cue begins before this one does, so
        // clamping to it would give the cue a negative length.
        $line = $this->createLine(start: 5000, end: 5100, idealDuration: 9000, idealEnd: 14000, duration: 100);
        $next = $this->createNeighbor(start: 5010, isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line, $next]);

        $this->plugin->run();

        // Untouched: neither stretched nor clamped.
        $this->assertSame(5100, $line->getEnd());
        $this->assertSame(0, $this->stats->totalModified);
        $this->assertSame(0, $this->stats->totalMaxGapReached);
    }

    public function testACueOfADifferentAlignmentIsLookedPastRatherThanStoppedAt(): void
    {
        // {\an8} cues are drawn at the top of the frame, so a bottom cue may overlap
        // one freely. The lookahead is for the next cue in the SAME position.
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        $an8 = $this->createNeighbor(start: 3010, isAn8: true);   // close, but different row
        $sameRow = $this->createNeighbor(start: 10000, isAn8: false);
        $this->srtFile->method('getLines')->willReturn([$line, $an8, $sameRow]);

        $this->plugin->run();

        $this->assertSame(6000, $line->getEnd());
    }

    public function testTheLookaheadStopsAtItsLimitAndSnapsToTheIdealEnd(): void
    {
        // MAX_LINE_LOOKAHEAD cues of the other alignment ahead of it: the loop gives up
        // scanning and applies the ideal end rather than searching the whole file.
        $lines = [$this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000)];
        for ($i = 1; $i <= $this->config->MAX_LINE_LOOKAHEAD + 2; $i++) {
            $lines[] = $this->createNeighbor(start: 3000 + $i, isAn8: true);
        }
        $this->srtFile->method('getLines')->willReturn($lines);

        $this->plugin->run();

        $this->assertSame(6000, $lines[0]->getEnd());
    }

    public function testTheModifiedLinesAreHandedBackToTheFile(): void
    {
        // The plugin mutates a local copy of the list; without the write-back the whole
        // pass is discarded.
        $line = $this->createLine(start: 1000, end: 3000, idealDuration: 5000, idealEnd: 6000);
        /** @var SrtFile&MockObject $srtFile */
        $srtFile = $this->createMock(SrtFile::class);
        $srtFile->method('getLines')->willReturn([$line]);
        $srtFile->expects($this->once())->method('setLines')->with([$line]);
        $this->plugin->newFileInit($srtFile, new SubFixerStats());

        $this->plugin->run();
    }

    // Helpers

    /**
     * The current cue: END is tracked so a setEnd() is observable.
     *
     * @return SrtLine&MockObject
     */
    private function createLine(int $start, int $end, int $idealDuration, int $idealEnd, ?int $duration = null): SrtLine
    {
        $duration ??= $end - $start;
        $trackedEnd = $end;

        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);
        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getStart')->willReturn($start);
        $line->method('getEnd')->willReturnCallback(function () use (&$trackedEnd): int {
            return $trackedEnd;
        });
        $line->method('setEnd')->willReturnCallback(function (int $e) use (&$trackedEnd): void {
            $trackedEnd = $e;
        });
        $line->method('getDuration')->willReturn($duration);
        $line->method('getIdealDuration')->willReturn($idealDuration);
        $line->method('getIdealEnd')->willReturn($idealEnd);
        $line->method('isAn8')->willReturn(false);

        return $line;
    }

    /**
     * A neighbor cue: the plugin clones it and only reads getStart()/isAn8(), so
     * fixed return values (not tracking callbacks) survive the clone cleanly.
     *
     * @return SrtLine&MockObject
     */
    private function createNeighbor(int $start, bool $isAn8): SrtLine
    {
        /** @var SrtLine&MockObject $line */
        $line = self::createStub(SrtLine::class);
        $line->method('setKey')->willReturnCallback(function (int $k): void {});
        $line->method('getStart')->willReturn($start);
        $line->method('getEnd')->willReturn($start + 5000);
        // Already longer than its ideal. This neighbor is skipped on its own
        // iteration, so it never contributes to totalShort/totalModified.
        $line->method('getDuration')->willReturn(5000);
        $line->method('getIdealDuration')->willReturn(2000);
        $line->method('getIdealEnd')->willReturn($start + 2000);
        $line->method('isAn8')->willReturn($isAn8);

        return $line;
    }
}
