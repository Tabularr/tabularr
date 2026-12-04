<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Core\Models\LogLevel;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use PHPUnit\Framework\TestCase;

final class ItemResultTest extends TestCase
{
    /** The report is what the monitor shows, and the log message keeps its own voice and level. */
    public function testAnUnchangedFileKeepsItsLogLineApartFromItsReport(): void
    {
        $result = ItemResult::unchanged('No English ASS subtitle', 'Skipping. No English ASS subtitles found.');

        self::assertTrue($result->isSuccess());
        self::assertSame('Skipping. No English ASS subtitles found.', $result->getMessage());
        self::assertSame(LogLevel::Verbose, $result->getLogLevel());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isEvaluated());
        self::assertFalse($outcome->hasEffect());
        self::assertSame('No English ASS subtitle', $outcome->report?->summary);
    }

    /** With no log message, the per-file log records the report's line. */
    public function testAnEmptyLogMessageLogsTheReport(): void
    {
        $report = FileReport::summary('2 ASS subtitles are styled')
            ->withDetail(FileReportDetail::tags('Styled', [['text' => 'Track 2'], ['text' => 'Track 3']], FileReportTagTone::Kept));

        self::assertSame('2 ASS subtitles are styled (Styled: Track 2, Track 3)', ItemResult::unchanged($report)->getMessage());
        self::assertSame('Skipped: The target subtitle already exists.', ItemResult::skipped('The target subtitle already exists')->getMessage());
    }

    /** A skip resolves skipped with its reason as the report, logged at Info for the per-file log. */
    public function testASkipCarriesItsReason(): void
    {
        $result = ItemResult::skipped('The target subtitle already exists');

        self::assertTrue($result->isSuccess());
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The target subtitle already exists', $outcome->report?->summary);
    }

    public function testAnExplicitSkipLogKeepsTheReportAndLevel(): void
    {
        $report = FileReport::summary('Already extracted')->withDetail(FileReportDetail::text('Audio 1 left unchanged'));
        $result = ItemResult::skipped($report, 'The outputs already exist.', LogLevel::Verbose);

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertFalse($result->getValue()->hasEffect());
        self::assertSame($report, $result->getValue()->report);
        self::assertSame('The outputs already exist.', $result->getMessage());
        self::assertSame(LogLevel::Verbose, $result->getLogLevel());
        self::assertNull($result->getCategory());
    }

    public function testANullSkipLogKeepsTheMessageEmpty(): void
    {
        $report = FileReport::summary('Already extracted')->withDetail(FileReportDetail::text('Audio 1 left unchanged'));
        foreach ([LogLevel::Info, LogLevel::Verbose] as $level) {
            $result = ItemResult::skipped($report, null, $level);

            self::assertTrue($result->isSuccess());
            self::assertTrue($result->getValue()->isSkipped());
            self::assertFalse($result->getValue()->hasEffect());
            self::assertSame($report, $result->getValue()->report);
            self::assertSame('', $result->getMessage());
            self::assertSame($level, $result->getLogLevel());
            self::assertNull($result->getCategory());
        }
    }

    public function testAReasonNormalizesOnlyTheReport(): void
    {
        foreach (['already there', 'already there.', 'already there...'] as $reason) {
            $result = ItemResult::skippedReason($reason);

            self::assertTrue($result->isSuccess());
            self::assertTrue($result->getValue()->isSkipped());
            self::assertFalse($result->getValue()->hasEffect());
            self::assertSame('Already there', $result->getValue()->report?->summary);
            self::assertSame('Skipped: ' . $reason . '.', $result->getMessage());
            self::assertSame(LogLevel::Info, $result->getLogLevel());
            self::assertNull($result->getCategory());
        }
    }

    public function testAFileSkipKeepsTheReasonAndNamesOnlyTheBasenameInTheLog(): void
    {
        $result = ItemResult::skippedFile('Changed after its preview.', '/library/Show/Episode.mkv')->withCategory('SubtitleAdmission');

        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->isSkipped());
        self::assertFalse($result->getValue()->hasEffect());
        self::assertSame('Changed after its preview.', $result->getValue()->report?->summary);
        self::assertSame('Skipped Episode.mkv: Changed after its preview..', $result->getMessage());
        self::assertSame(LogLevel::Info, $result->getLogLevel());
        self::assertSame('SubtitleAdmission', $result->getCategory());
    }
}
