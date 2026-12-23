<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\LostDolbyVisionReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LostDolbyVisionReport::class)]
final class LostDolbyVisionReportTest extends TestCase
{
    public function testAChangedFilesRowSaysThatTheRecordWasLostAfterWhatTheTaskSays(): void
    {
        $annotated = LostDolbyVisionReport::annotate(ProcessOutcome::changed()->withReport(FileReport::summary('Tracks edited')));

        self::assertSame('Tracks edited. ' . LostDolbyVisionReport::SENTENCE, $annotated->report?->summary);
        self::assertSame(
            'Split into 2 parts. ' . LostDolbyVisionReport::SENTENCE,
            LostDolbyVisionReport::annotate(ProcessOutcome::changed()->withReport(FileReport::summary('Split into 2 parts.')))->report?->summary,
        );
        self::assertSame(LostDolbyVisionReport::SENTENCE, LostDolbyVisionReport::annotate(ProcessOutcome::changed())->report?->summary);
    }

    /** Staged Files shows the summary as a short label and the reason beside it, so the reason alone says it there. */
    public function testAnOutputThatWaitsSaysItAsItsReasonAndKeepsItsShortSummary(): void
    {
        $staged = ProcessOutcome::staged(new StagedFile('/media/.tmp/a.mov', '/media/a.mov', StagedFileRole::Replacement))->withReport(FileReport::summary('Remuxed MOV'));

        $annotated = LostDolbyVisionReport::annotate($staged);

        self::assertSame('Remuxed MOV', $annotated->report?->summary);
        self::assertEquals([FileReportDetail::text(LostDolbyVisionReport::SENTENCE)], $annotated->report->details);
        self::assertSame(LostDolbyVisionReport::SENTENCE, $annotated->reviewReason);
        self::assertSame('Look at the cut. ' . LostDolbyVisionReport::SENTENCE, LostDolbyVisionReport::annotate($staged->needingALook('Look at the cut.'))->reviewReason);
    }

    public function testAFileThatWasNotChangedLostNothing(): void
    {
        $failed = ProcessOutcome::failed()->withReport(FileReport::summary('FFmpeg failed'));

        self::assertSame($failed, LostDolbyVisionReport::annotate($failed));
    }
}
