<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\User\Subtitles\SubtitleFixReport;
use PHPUnit\Framework\TestCase;

/**
 * What Fix Embedded Subtitles did to a video, in the words the task monitor shows.
 */
final class SubtitleFixReportTest extends TestCase
{
    public function testAFixCountsTheTracksAndTagsEachOne(): void
    {
        $report = SubtitleFixReport::of(EmbeddedFixOutcome::embedded(
            [new SubtitleTrackSummary(2, 'eng', 'srt', 'English [CC]'), new SubtitleTrackSummary(3, '', 'srt')],
            [['track' => new SubtitleTrackSummary(5, 'spa', 'srt'), 'reason' => 'Nothing to fix.']],
            '/tv/Show/.tmp/ep.1a2b3c4d.mkv',
        ));

        self::assertSame('Fixed 2 subtitles', $report->summary);
        self::assertCount(2, $report->details);
        self::assertSame('No fix needed', $report->details[1]->label);
        self::assertSame(\App\Tasks\Batch\Results\FileReportTagTone::Kept, $report->details[1]->tone);
        self::assertSame([['text' => 'Track 5 · spa · SRT', 'title' => 'Nothing to fix.']], $report->details[1]->items);
        self::assertSame(FileReportDetail::TAGS, $report->details[0]->kind);
        self::assertSame('Fixed', $report->details[0]->label);
        self::assertSame([
            ['text' => 'Track 2 · eng · SRT', 'title' => 'English [CC]'],
            ['text' => 'Track 3 · SRT', 'title' => ''],
        ], $report->details[0]->items);
    }

    public function testADryRunSaysWhatARealRunWouldDo(): void
    {
        $report = SubtitleFixReport::of(EmbeddedFixOutcome::dryRun([new SubtitleTrackSummary(2, 'eng', 'srt')], []));

        self::assertSame('Would fix 1 subtitle', $report->summary);
        self::assertSame('Would fix', $report->details[0]->label);
    }

    /**
     * An empty track is listed under a line of its own, Empty, so the row says why it was left
     * without a person pointing at the tag, as the conversion tasks' rows do.
     */
    public function testAnEmptyTrackIsListedUnderEmptyRatherThanNoFixNeeded(): void
    {
        $outcome = EmbeddedFixOutcome::embedded(
            [new SubtitleTrackSummary(3, 'eng', 'srt')],
            [
                ['track' => new SubtitleTrackSummary(2, 'eng', 'srt'), 'reason' => SubtitlesWorkflow::TRACK_IS_EMPTY],
                ['track' => new SubtitleTrackSummary(5, 'spa', 'srt'), 'reason' => 'Nothing to fix.'],
            ],
            '/tv/Show/.tmp/ep.1a2b3c4d.mkv',
        );
        $report = SubtitleFixReport::of($outcome);

        self::assertSame(['Fixed', 'No fix needed', 'Empty'], array_map(static fn(FileReportDetail $detail): string => $detail->label, $report->details));
        self::assertSame([['text' => 'Track 2 · eng · SRT', 'title' => SubtitlesWorkflow::TRACK_IS_EMPTY]], $report->details[2]->items);
        self::assertSame(['No fix needed', 'Empty'], array_map(static fn(FileReportDetail $detail): string => $detail->label, SubtitleFixReport::kept($outcome)));
    }
}
