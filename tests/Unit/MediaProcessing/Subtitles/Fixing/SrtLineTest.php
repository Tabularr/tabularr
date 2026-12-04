<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter;
use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;
use App\MediaProcessing\Subtitles\Fixing\CueTextTransformer;
use App\MediaProcessing\Subtitles\Fixing\FixReason;
use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use App\MediaProcessing\Subtitles\Fixing\FixStep;
use App\MediaProcessing\Subtitles\Fixing\SrtFile;
use App\MediaProcessing\Subtitles\Fixing\SrtLine;
use App\MediaProcessing\Subtitles\Fixing\SubFixerOptions;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTextTools;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Covers the timing arithmetic {@see SrtLine} owns directly. The part that is NOT
 * delegated to CueAnalyzer/CueTextTransformer and that every plugin test skips by
 * mocking the cue wholesale.
 *
 * A setter is not a plain assignment: setStart/setEnd/setDuration recompute the derived
 * timing fields. The load-bearing pieces are duration = end - start, setDuration steering
 * END off START (end = start + duration), idealEnd = start + idealDuration, and the
 * three-way charPerSec branch (positive duration. Analyzer; zero. The configured
 * target; negative. Left untouched).
 *
 * The analyzer is mocked so its result reflects the duration actually handed to it
 * (dur/100), which pins that the *right* duration reaches it; the transformer is built
 * real only to satisfy the constructor. The text path is never entered here.
 */
final class SrtLineTest extends TestCase
{
    private SubFixerOptions $config;
    private ConsoleReportPrinter&Stub $printer;
    private SrtFile&Stub $srtFile;
    private CueAnalyzer&Stub $analyzer;

    protected function setUp(): void
    {
        $this->config = new SubFixerOptions();     // real: TARGET_CHAR_PER_SEC = 15
        $this->printer = self::createStub(ConsoleReportPrinter::class);
        $this->srtFile = self::createStub(SrtFile::class);
        // No siblings. UpdateIsOverlapping()/updateIsCrowded() short-circuit cleanly.
        $this->srtFile->method('getLines')->willReturn([]);

        $this->analyzer = self::createStub(CueAnalyzer::class);
        // Result tracks the duration passed in, so an arg-swap/wrong-value mutation shows.
        $this->analyzer->method('charPerSec')
            ->willReturnCallback(static fn(int $charCount, int $duration): float => $duration / 100.0);
        // A fixed ideal so idealEnd = start + 4000 is exact.
        $this->analyzer->method('idealDuration')
            ->willReturnCallback(static fn(int $charCount, bool $pad, SubFixerOptions $opts): int => 4000);
    }

    private function makeLine(int $start, int $end, int $index = 1): SrtLine
    {
        $utils = self::createStub(SubFixerTextTools::class);
        $transformer = new CueTextTransformer($utils, $this->printer, new FixReportCollector());

        return new SrtLine(
            $this->config,
            $this->printer,
            $this->srtFile,
            $utils,
            $this->analyzer,
            $transformer,
            0,          // key
            $index,
            '00:00:01,000',
            '00:00:03,000',
            $start,
            $end,
            'Hello.',
        );
    }

    // duration = end - start

    // one speaker per row

    public function testADashDialogueWithTheSecondSpeakerOnItsOwnRowIsOneSpeakerPerRow(): void
    {
        $this->analyzer->method('isDashDialog')->willReturn(true);
        $line = $this->makeLine(1000, 3000);

        $line->setText("- Hi.
- Hello.");
        self::assertTrue($line->isSpeakerPerRow());

        $line->setText('- Hi. - Hello.');
        self::assertFalse($line->isSpeakerPerRow());
    }

    public function testRowsThatStartWithADashAreNotOneSpeakerPerRowOutsideADashDialogue(): void
    {
        $this->analyzer->method('isDashDialog')->willReturn(false);
        $line = $this->makeLine(1000, 3000);

        $line->setText("[Door slams]
- Hello.");
        self::assertFalse($line->isSpeakerPerRow());
    }

    public function testSetEndRecomputesDuration(): void
    {
        $line = $this->makeLine(1000, 3000);
        $line->setEnd(3500);

        self::assertSame(2500, $line->getDuration());
        self::assertSame(3500, $line->getEnd());
    }

    public function testSetStartRecomputesDuration(): void
    {
        $line = $this->makeLine(1000, 3000);
        $line->setStart(500);

        self::assertSame(2500, $line->getDuration());
        self::assertSame(500, $line->getStart());
    }

    // setDuration steers END off START

    public function testSetDurationMovesEndRelativeToStart(): void
    {
        $line = $this->makeLine(1000, 3000);
        $line->setDuration(2500);

        self::assertSame(3500, $line->getEnd());     // start(1000) + 2500
        self::assertSame(2500, $line->getDuration());
    }

    // idealEnd = start + idealDuration

    public function testIdealEndIsStartPlusIdealDuration(): void
    {
        $line = $this->makeLine(1000, 3000);
        $line->setEnd(3000);   // triggers updateTimes. UpdateIdealDuration

        self::assertSame(4000, $line->getIdealDuration());
        self::assertSame(5000, $line->getIdealEnd());   // start(1000) + ideal(4000)
    }

    public function testIdealEndTracksAChangedStart(): void
    {
        $line = $this->makeLine(1000, 3000);
        $line->setStart(2000);

        self::assertSame(6000, $line->getIdealEnd());   // start(2000) + ideal(4000)
    }

    // charPerSec: three-way branch on duration sign

    public function testCharPerSecUsesTheAnalyzerForAPositiveDuration(): void
    {
        $line = $this->makeLine(1000, 3000);
        $line->setEnd(3000);   // duration 2000. Analyzer returns 2000/100

        self::assertSame(20.0, $line->getCharPerSec());
    }

    public function testCharPerSecFallsBackToTheConfiguredTargetOnZeroDuration(): void
    {
        $line = $this->makeLine(1000, 3000);
        $line->setEnd(1000);   // duration 0. Not analyzer; use TARGET_CHAR_PER_SEC (15)

        self::assertSame(15.0, $line->getCharPerSec());
    }

    public function testCharPerSecIsLeftUntouchedOnNegativeDuration(): void
    {
        $line = $this->makeLine(1000, 3000);
        $line->setEnd(3000);   // duration 2000. CharPerSec 20.0
        self::assertSame(20.0, $line->getCharPerSec());

        $line->setEnd(500);    // duration -500. CharPerSec must stay 20.0, not reset
        self::assertSame(20.0, $line->getCharPerSec());
        self::assertSame(-500, $line->getDuration());
    }

    // Provenance for the Fix preview

    public function testALineIsBornFromItsOwnSourceCueWithNoStep(): void
    {
        $line = $this->makeLine(1000, 3000, 7);

        self::assertSame([7], $line->getSourceIndexes());
        self::assertSame([], $line->getFixSteps());
    }

    public function testATimingChangeRecordsTheRunningStep(): void
    {
        $this->srtFile->method('currentFixReason')->willReturn(FixReason::ShortCuesExtended);
        $line = $this->makeLine(1000, 3000);

        $line->setEnd(3500);
        $line->setStart(1200);

        self::assertEquals([new FixStep(FixReason::ShortCuesExtended, FixStep::TIMING)], $line->getFixSteps());
    }

    public function testASetterThatKeepsTheValueRecordsNothing(): void
    {
        $this->srtFile->method('currentFixReason')->willReturn(FixReason::ShortCuesExtended);
        $line = $this->makeLine(1000, 3000);

        $line->setEnd(3000);
        $line->setStart(1000);
        $line->setDuration(2000);

        self::assertSame([], $line->getFixSteps());
    }

    public function testAChangeOutsideAnyStepRecordsNothing(): void
    {
        $line = $this->makeLine(1000, 3000);

        $line->setEnd(3500);

        self::assertSame([], $line->getFixSteps());
    }

    public function testAReasonRecordedTwiceUnitesItsAspects(): void
    {
        $line = $this->makeLine(1000, 3000);

        $line->addFixReason(FixReason::LongLinesSplit, FixStep::TEXT);
        $line->addFixReason(FixReason::TextNormalized, FixStep::TEXT);
        $line->addFixReason(FixReason::LongLinesSplit, FixStep::TIMING);

        self::assertEquals([
            new FixStep(FixReason::LongLinesSplit, FixStep::TEXT | FixStep::TIMING),
            new FixStep(FixReason::TextNormalized, FixStep::TEXT),
        ], $line->getFixSteps());
    }

    public function testAbsorbTakesTheMergedSourcesAndStepsAndRecordsTheMerge(): void
    {
        $this->srtFile->method('currentFixReason')->willReturn(FixReason::FastLinesMerged);
        $kept = $this->makeLine(1000, 3000, 4);
        $merged = $this->makeLine(3100, 4000, 2);
        $merged->addFixReason(FixReason::TextNormalized, FixStep::TEXT);

        $kept->absorb($merged);

        self::assertSame([2, 4], $kept->getSourceIndexes());
        self::assertEquals([
            new FixStep(FixReason::TextNormalized, FixStep::TEXT),
            new FixStep(FixReason::FastLinesMerged, FixStep::STRUCTURE),
        ], $kept->getFixSteps());
    }

    public function testACloneKeepsItsProvenanceApart(): void
    {
        $line = $this->makeLine(1000, 3000, 5);
        $line->addFixReason(FixReason::TextNormalized, FixStep::TEXT);

        $copy = clone $line;
        $copy->addFixReason(FixReason::LongLinesSplit, FixStep::TEXT);

        self::assertSame([5], $copy->getSourceIndexes());
        self::assertCount(2, $copy->getFixSteps());
        self::assertCount(1, $line->getFixSteps());
    }
}
