<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Trimming;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\MediaProcessing\Subtitles\Trimming\AssTrimmingPolicy;
use App\MediaProcessing\Subtitles\Trimming\SrtTrimmingPolicy;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmingPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the shared trimming logic both `AssTrimmingPolicy` and `SrtTrimmingPolicy` inherit
 * from {@see \App\MediaProcessing\Subtitles\Trimming\SubtitleLineTrimmer}.
 *
 * They used to be two byte-identical copies and every scenario here was written twice over,
 * once per copy; the provider stays because the two remain distinct container entries and a
 * subclass that overrode something would have to answer these too.
 */
final class SubtitleTrimmingPolicyTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makePolicy(string $type): SubtitleTrimmingPolicy
    {
        $logger = self::createStub(LoggerInterface::class);
        return $type === 'ass'
            ? new AssTrimmingPolicy($logger)
            : new SrtTrimmingPolicy($logger);
    }

    private function getResultHandler(): ResultHandler
    {
        return new ResultHandler(self::createStub(LoggerInterface::class));
    }

    private function makeFile(string $path = '/tmp/sub.srt'): SubtitleFile
    {
        return new SubtitleFile($path, new SubtitleCleanerFileData());
    }

    private function makeLine(float $start, float $end, string $text = 'Line'): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setStartTime($start);
        $line->setEndTime($end);
        $line->setText($text);
        return $line;
    }

    // -------------------------------------------------------------------------
    // Empty lines. ParsingFailure (tested for both ASS and SRT)
    // -------------------------------------------------------------------------

    #[DataProvider('policyTypeProvider')]
    public function testEmptyLinesReturnsParsingFailure(string $type): void
    {
        $result = $this->makePolicy($type)->trimToDuration($this->makeFile(), 60.0);
        $this->assertTrue($result->isParsingFailure());
    }

    // -------------------------------------------------------------------------
    // Lines entirely within duration. Kept, file NOT modified
    // -------------------------------------------------------------------------

    #[DataProvider('policyTypeProvider')]
    public function testLinesWithinDurationAreKeptUnchanged(string $type): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine(0.0, 5.0, 'Line 1'),
            $this->makeLine(10.0, 20.0, 'Line 2'),
        ]);

        $result = $this->makePolicy($type)->trimToDuration($file, 60.0);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(2, $file->getLines());
        $this->assertFalse($file->isModified());
    }

    // -------------------------------------------------------------------------
    // Lines starting AT or AFTER duration. Dropped
    // -------------------------------------------------------------------------

    #[DataProvider('policyTypeProvider')]
    public function testLineStartingAtTrimPointIsDropped(string $type): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine(0.0, 5.0, 'Keep'),
            $this->makeLine(60.0, 65.0, 'Drop'), // start == trimSeconds
        ]);

        $this->makePolicy($type)->trimToDuration($file, 60.0)->log($this->getResultHandler(), __METHOD__);

        $lines = $file->getLines();
        $this->assertCount(1, $lines);
        $this->assertSame('Keep', $lines[0]->getText());
        $this->assertTrue($file->isModified());
    }

    #[DataProvider('policyTypeProvider')]
    public function testLineStartingAfterTrimPointIsDropped(string $type): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine(70.0, 75.0, 'Drop'),
        ]);

        $this->makePolicy($type)->trimToDuration($file, 60.0)->log($this->getResultHandler(), __METHOD__);

        $this->assertCount(0, $file->getLines());
        $this->assertTrue($file->isModified());
    }

    // -------------------------------------------------------------------------
    // Line end time exceeding duration. End is clamped to trimSeconds
    // -------------------------------------------------------------------------

    #[DataProvider('policyTypeProvider')]
    public function testLineEndExceedingDurationIsClamped(string $type): void
    {
        $file = $this->makeFile();
        $line = $this->makeLine(55.0, 70.0, 'Clamp me');
        $file->setLines([$line]);

        $this->makePolicy($type)->trimToDuration($file, 60.0)->log($this->getResultHandler(), __METHOD__);

        $this->assertCount(1, $file->getLines());
        $this->assertEqualsWithDelta(60.0, $line->getEndTime(), 0.001);
        $this->assertTrue($file->isModified());
    }

    #[DataProvider('policyTypeProvider')]
    public function testLineEndExactlyAtDurationIsNotClamped(string $type): void
    {
        $file = $this->makeFile();
        $line = $this->makeLine(55.0, 60.0, 'Exact');
        $file->setLines([$line]);

        $this->makePolicy($type)->trimToDuration($file, 60.0)->log($this->getResultHandler(), __METHOD__);

        $this->assertEqualsWithDelta(60.0, $line->getEndTime(), 0.001);
        $this->assertFalse($file->isModified()); // not altered
    }

    // -------------------------------------------------------------------------
    // Mixed scenario: some lines kept, some dropped, some clamped
    // -------------------------------------------------------------------------

    #[DataProvider('policyTypeProvider')]
    public function testMixedScenario(string $type): void
    {
        $file = $this->makeFile();
        $lineA = $this->makeLine(0.0, 10.0, 'A keep');        // keep unchanged
        $lineB = $this->makeLine(50.0, 65.0, 'B clamp');       // clamp end
        $lineC = $this->makeLine(60.0, 70.0, 'C drop');        // start at trim. Drop
        $lineD = $this->makeLine(80.0, 90.0, 'D drop after');  // after trim. Drop
        $file->setLines([$lineA, $lineB, $lineC, $lineD]);

        $result = $this->makePolicy($type)->trimToDuration($file, 60.0);

        $this->assertTrue($result->isSuccess());
        $kept = $file->getLines();
        $this->assertCount(2, $kept);
        $this->assertSame('A keep', $kept[0]->getText());
        $this->assertSame('B clamp', $kept[1]->getText());
        $this->assertEqualsWithDelta(60.0, $kept[1]->getEndTime(), 0.001);
        $this->assertTrue($file->isModified());
    }

    // -------------------------------------------------------------------------
    // A dropped line is skipped, not the end of the file
    // -------------------------------------------------------------------------

    /**
     * The drop arm `continue`s, and `break` is a mutant that survived every scenario above
     * because all of them list their late cues last. Nothing sorts the lines before this
     * runs. The trimmer takes them in the order the parser produced, and an SRT file whose
     * cue numbering disagrees with its timings is exactly what this app spends its time
     * repairing. So a `break` here deletes every remaining cue, in silence.
     */
    #[DataProvider('policyTypeProvider')]
    public function testALateLineDoesNotEndTheScan(string $type): void
    {
        $file = $this->makeFile();
        $late = $this->makeLine(80.0, 90.0, 'late');
        $early = $this->makeLine(1.0, 5.0, 'early');
        $file->setLines([$late, $early]);

        $result = $this->makePolicy($type)->trimToDuration($file, 60.0);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(1, $file->getLines());
        $this->assertSame('early', $file->getLines()[0]->getText());
    }

    /** The same for a clamped line: it is kept AND the scan goes on. */
    #[DataProvider('policyTypeProvider')]
    public function testAClampedLineDoesNotEndTheScan(string $type): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine(50.0, 65.0, 'clamped'),
            $this->makeLine(10.0, 20.0, 'after it'),
        ]);

        $result = $this->makePolicy($type)->trimToDuration($file, 60.0);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(2, $file->getLines());
        $this->assertEqualsWithDelta(60.0, $file->getLines()[0]->getEndTime(), 0.001);
        $this->assertSame('after it', $file->getLines()[1]->getText());
    }

    /**
     * The kept lines are renumbered from zero. `setLines()` is handed a fresh list, and a
     * caller reading `getLines()[0]` after a drop at position 0 would otherwise miss it.
     */
    #[DataProvider('policyTypeProvider')]
    public function testTheKeptLinesAreAList(string $type): void
    {
        $file = $this->makeFile();
        $file->setLines([
            $this->makeLine(90.0, 95.0, 'dropped'),
            $this->makeLine(1.0, 2.0, 'kept one'),
            $this->makeLine(3.0, 4.0, 'kept two'),
        ]);

        $this->assertTrue($this->makePolicy($type)->trimToDuration($file, 60.0)->isSuccess());

        $this->assertSame([0, 1], array_keys($file->getLines()));
    }

    // -------------------------------------------------------------------------
    // Data provider
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public static function policyTypeProvider(): array
    {
        return [
            'ASS policy' => ['ass'],
            'SRT policy' => ['srt'],
        ];
    }
}
