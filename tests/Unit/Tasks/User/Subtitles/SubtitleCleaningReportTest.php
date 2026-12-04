<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\User\Subtitles\SubtitleCleaningReport;
use PHPUnit\Framework\TestCase;

/**
 * What cleaning did to a subtitle, in the words the task monitor shows.
 */
final class SubtitleCleaningReportTest extends TestCase
{
    public function testItCountsTheRemovedBlocksAndQuotesThem(): void
    {
        $file = self::file(
            [['00:00:01,000', "Subtitles by\nexample.com"], ['01:22:03,500', 'Support us']],
            [SubtitleChangeReason::AdBlocksRemoved, SubtitleChangeReason::LineEndingsNormalized, SubtitleChangeReason::DuplicateCuesMerged],
        );

        $report = SubtitleCleaningReport::of($file, false);

        self::assertSame('Removed 2 ad cues', $report->summary);
        self::assertSame([
            ['kind' => FileReportDetail::TAGS, 'label' => 'Also', 'items' => [['text' => 'Duplicate cues merged', 'title' => '']], 'tone' => 'changed'],
            ['kind' => FileReportDetail::OUTPUT, 'text' => "00:00:01,000  Subtitles by / example.com\n01:22:03,500  Support us"],
        ], array_map(static fn(FileReportDetail $detail): array => $detail->toArray(), $report->details));
    }

    /** A cue that kept its line of dialogue is counted apart and quotes only the rows it lost. */
    public function testACueThatKeptItsDialogueQuotesOnlyItsAdLine(): void
    {
        $file = self::file([['00:00:01,000', 'Support us']], [SubtitleChangeReason::AdBlocksRemoved]);
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setOriginalStartTime('00:05:00,000');
        $line->setText("Did you turn these away from each other?\nsubtitles ripped by someone");
        $file->getCleanerData()->addTrimmedLine($line, 'Did you turn these away from each other?');

        $report = SubtitleCleaningReport::of($file, false);

        self::assertSame('Removed 1 ad cue and the ad lines of 1 cue', $report->summary);
        self::assertSame(
            ['kind' => FileReportDetail::OUTPUT, 'text' => "00:00:01,000  Support us\n00:05:00,000  subtitles ripped by someone"],
            $report->details[0]->toArray(),
        );
    }

    /** A dry run says what a real run would do, and a clean with no ad cues says so. */
    public function testADryRunWithoutAdBlocksWouldClean(): void
    {
        $file = self::file([], [SubtitleChangeReason::CueTextRewritten]);

        $report = SubtitleCleaningReport::of($file, true);

        self::assertSame('Would clean the subtitle', $report->summary);
        self::assertSame('Would also', $report->details[0]->label);
    }

    /**
     * @param list<array{string, string}> $purged
     * @param list<SubtitleChangeReason> $reasons
     */
    private static function file(array $purged, array $reasons): SubtitleFile
    {
        $data = new SubtitleCleanerFileData();
        foreach ($purged as [$time, $text]) {
            $line = new SubtitleLine(new SubtitleCleanerLineData());
            $line->setOriginalStartTime($time);
            $line->setText($text);
            $data->addPurgeBlock($line);
        }
        $file = new SubtitleFile('/library/Show/S01E01.en.srt', $data);
        foreach ($reasons as $reason) {
            $file->markModified($reason);
        }
        return $file;
    }
}
