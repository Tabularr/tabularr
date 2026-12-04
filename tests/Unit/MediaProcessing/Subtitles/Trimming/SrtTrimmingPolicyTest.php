<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Trimming;

use App\Core\Logging\LoggerInterface;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\MediaProcessing\Subtitles\Trimming\SrtTrimmingPolicy;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class SrtTrimmingPolicyTest extends TestCase
{
    /** @var LoggerInterface&Stub */
    private LoggerInterface $logger;

    private SrtTrimmingPolicy $policy;

    protected function setUp(): void
    {
        $this->logger = self::createStub(LoggerInterface::class);
        $this->policy = new SrtTrimmingPolicy($this->logger);
    }

    // Empty lines

    public function testTrimReturnsFailureForEmptyLines(): void
    {
        $file = $this->createFileMock([]);

        $result = $this->policy->trimToDuration($file, 60.0);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isParsingFailure());
    }

    // All lines before trim point

    public function testTrimKeepsAllLinesBeforeTrimPoint(): void
    {
        $line1 = $this->createLine('Hello', 1.0, 2.0);
        $line2 = $this->createLine('World', 3.0, 4.0);
        $file = $this->createFileMock([$line1, $line2]);

        $result = $this->policy->trimToDuration($file, 10.0);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(2, $file->getLines());
        $this->assertFalse($file->isModified());
    }

    // Line after trim point. Dropped

    public function testTrimDropsLineStartingAfterTrimPoint(): void
    {
        $line1 = $this->createLine('Keep', 1.0, 2.0);
        $line2 = $this->createLine('Drop', 61.0, 62.0);
        $file = $this->createFileMock([$line1, $line2]);

        $result = $this->policy->trimToDuration($file, 60.0);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(1, $file->getLines());
        $this->assertSame('Keep', $file->getLines()[0]->getText());
    }

    // Line spanning trim point. End altered

    public function testTrimTruncatesEndOfLineSpanningTrimPoint(): void
    {
        $line = $this->createLine('Spanning', 55.0, 65.0);
        $file = $this->createFileMock([$line]);

        $result = $this->policy->trimToDuration($file, 60.0);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(60.0, $file->getLines()[0]->getEndTime());
    }

    // Exact boundary

    public function testTrimDoesNotAlterLineEndingAtExactTrimPoint(): void
    {
        $line = $this->createLine('Exact', 1.0, 60.0);
        $file = $this->createFileMock([$line]);

        $result = $this->policy->trimToDuration($file, 60.0);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(60.0, $file->getLines()[0]->getEndTime());
    }

    // Helps

    private function createLine(string $text, float $startTime, float $endTime): SubtitleLine
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setText($text);
        $line->setStartTime($startTime);
        $line->setEndTime($endTime);
        return $line;
    }

    /**
     * @param SubtitleLine[] $lines
     * @return SubtitleFile&MockObject
     */
    private function createFileMock(array $lines): SubtitleFile
    {
        $trackedLines = $lines;
        $modified = false;

        /** @var SubtitleFile&MockObject $file */
        $file = self::createStub(SubtitleFile::class);

        $file->method('getLines')->willReturnCallback(function () use (&$trackedLines) {
            return $trackedLines;
        });
        $file->method('setLines')->willReturnCallback(function (array $l) use (&$trackedLines) {
            $trackedLines = $l;
        });
        $file->method('isModified')->willReturnCallback(function () use (&$modified) {
            return $modified;
        });
        $file->method('markModified')->willReturnCallback(function (SubtitleChangeReason $reason) use (&$modified) {
            $modified = true;
        });

        return $file;
    }
}
