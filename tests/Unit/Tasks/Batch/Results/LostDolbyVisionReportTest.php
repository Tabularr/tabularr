<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\LostDolbyVisionReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LostDolbyVisionReport::class)]
final class LostDolbyVisionReportTest extends TestCase
{
    public function testAChangedFilesRowSaysThatTheRecordWasLostAfterWhatTheTaskSays(): void
    {
        $annotated = LostDolbyVisionReport::annotate(ProcessOutcome::changed()->withReport(FileReport::summary('Tracks edited')));

        self::assertSame('Tracks edited. ' . LostDolbyVisionReport::SENTENCE, $annotated->report?->summary);
        self::assertSame(LostDolbyVisionReport::SENTENCE, $annotated->reviewReason, 'Staged Files shows this on the row of an output that waits.');
        self::assertSame(LostDolbyVisionReport::SENTENCE, LostDolbyVisionReport::annotate(ProcessOutcome::changed())->report?->summary);
    }

    public function testTheReasonAnOutputWaitsStaysBeforeIt(): void
    {
        $outcome = ProcessOutcome::changed()->withReport(FileReport::summary('Split into 2 parts.'))->needingALook('Look at the cut.');

        $annotated = LostDolbyVisionReport::annotate($outcome);

        self::assertSame('Split into 2 parts. ' . LostDolbyVisionReport::SENTENCE, $annotated->report?->summary);
        self::assertSame('Look at the cut. ' . LostDolbyVisionReport::SENTENCE, $annotated->reviewReason);
    }

    public function testAFileThatWasNotChangedLostNothing(): void
    {
        $failed = ProcessOutcome::failed()->withReport(FileReport::summary('FFmpeg failed'));

        self::assertSame($failed, LostDolbyVisionReport::annotate($failed));
    }
}
