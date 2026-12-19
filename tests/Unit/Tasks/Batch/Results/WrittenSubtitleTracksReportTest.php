<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\MediaProcessing\Subtitles\Embedding\WrittenSubtitleTrack;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SubtitleOutput;
use App\Tasks\Batch\Results\WrittenSubtitleTracksReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WrittenSubtitleTracksReport::class)]
final class WrittenSubtitleTracksReportTest extends TestCase
{
    /** A run that rewrote a track and one that added a track both list what they wrote, with the text before. */
    public function testAChangedOutcomeListsEveryTrackTheVideoRecorded(): void
    {
        $outcome = ProcessOutcome::changed()->withReport(FileReport::summary('Cleaned 1 subtitle track'));

        $annotated = WrittenSubtitleTracksReport::annotate($outcome, [
            new WrittenSubtitleTrack(0, 'English', 'srt', 0, 'ass', true),
            new WrittenSubtitleTrack(2, 'English (Converted from PGS)', 'srt'),
        ]);

        self::assertSame('Cleaned 1 subtitle track', $annotated->report?->summary);
        self::assertEquals([
            new SubtitleOutput(0, 'Subtitle 1, English', 0, 'ass', 'srt', true),
            new SubtitleOutput(2, 'Subtitle 3, English (Converted from PGS)', null, '', 'srt'),
        ], $annotated->report->subtitleOutputs);
    }

    /** A file the run left, or failed, lists nothing, because the video does not hold what a mux wrote. */
    public function testAnOutcomeThatChangedNothingListsNoTrack(): void
    {
        $tracks = [new WrittenSubtitleTrack(0, 'English', 'srt', 0, 'srt', true)];

        self::assertSame([], WrittenSubtitleTracksReport::annotate(ProcessOutcome::evaluated()->withReport(FileReport::summary('Left')), $tracks)->report?->subtitleOutputs);
        self::assertSame([], WrittenSubtitleTracksReport::annotate(ProcessOutcome::failed()->withReport(FileReport::summary('Failed')), $tracks)->report?->subtitleOutputs);
    }

    public function testNoRecordedTrackLeavesTheOutcomeAsItWas(): void
    {
        $outcome = ProcessOutcome::changed()->withReport(FileReport::summary('Fixed'));

        self::assertSame($outcome, WrittenSubtitleTracksReport::annotate($outcome, []));
    }

    /** The stored report keeps the format of the track and where its text before is. */
    public function testTheStoredReportKeepsTheFormatAndTheVideoOfTheTextBefore(): void
    {
        $report = FileReport::summary('Fixed')->withSubtitleOutputs([new SubtitleOutput(1, 'Subtitle 2, Signs', 1, 'ass', 'ass', true)]);

        self::assertEquals($report->subtitleOutputs, FileReport::fromJson($report->toJson(), $problem)?->subtitleOutputs);
    }
}
