<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\SubtitleOutput;
use App\Tasks\User\Subtitles\SubtitleConversionReport;
use PHPUnit\Framework\TestCase;

/**
 * What a subtitle conversion did, in the words the task monitor shows.
 */
final class SubtitleConversionReportTest extends TestCase
{
    public function testAConversionCountsTheTracksAndTagsEachOne(): void
    {
        $report = SubtitleConversionReport::of(
            SubtitleConversionOutcome::embedded(
                [new SubtitleTrackSummary(3, 'eng', 'ass', 'Signs'), new SubtitleTrackSummary(5, 'jpn', 'ass')],
                [],
                '/tv/Show/.tmp/ep.1a2b3c4d.mkv',
            ),
            'ass',
            'srt',
        );

        self::assertSame('Converted 2 ASS subtitles to SRT', $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame(FileReportDetail::TAGS, $report->details[0]->kind);
        self::assertSame('Converted', $report->details[0]->label);
        self::assertSame([
            ['text' => 'Track 3, eng, ASS', 'title' => 'Signs'],
            ['text' => 'Track 5, jpn, ASS', 'title' => ''],
        ], $report->details[0]->items);
    }

    /** A track only cleaned gets its own row of tags under the conversions. */
    public function testATrackOnlyCleanedIsListedAfterTheConversions(): void
    {
        $report = SubtitleConversionReport::of(
            SubtitleConversionOutcome::embedded(
                [new SubtitleTrackSummary(3, 'eng', 'vtt')],
                [new SubtitleTrackSummary(4, '', 'srt')],
                '/tv/Show/.tmp/ep.1a2b3c4d.mkv',
            ),
            'vtt',
            'srt',
        );

        self::assertSame('Converted 1 VTT subtitle to SRT', $report->summary);
        self::assertCount(2, $report->details);
        self::assertSame('Cleaned', $report->details[1]->label);
        self::assertSame([['text' => 'Track 4, SRT', 'title' => '']], $report->details[1]->items);
    }

    public function testADryRunSaysWhatARealRunWouldDo(): void
    {
        $report = SubtitleConversionReport::of(
            SubtitleConversionOutcome::dryRun([], [new SubtitleTrackSummary(4, 'eng', 'srt'), new SubtitleTrackSummary(6, 'eng', 'srt')]),
            'ass',
            'srt',
        );

        self::assertSame('Would clean 2 subtitles', $report->summary);
        self::assertCount(1, $report->details);
        self::assertSame('Would clean', $report->details[0]->label);
    }

    /** A converted video still lists the tracks it left, under their reason. */
    public function testAConvertedVideoListsTheTracksItLeft(): void
    {
        $report = SubtitleConversionReport::of(
            SubtitleConversionOutcome::embedded(
                [new SubtitleTrackSummary(3, 'eng', 'ass')],
                [],
                '/tv/Show/.tmp/ep.1a2b3c4d.mkv',
                [['track' => new SubtitleTrackSummary(4, 'eng', 'ass'), 'reason' => TrackLeftReason::Styled]],
            ),
            'ass',
            'srt',
        );

        self::assertSame('Converted 1 ASS subtitle to SRT (Track 3, eng, ASS; Styled: Track 4, eng, ASS)', $report->toLogLine());
    }

    /**
     * An added SRT track is named in the report by where it stands among the subtitle tracks,
     * with the place and format of the track it was made from, which Compare reads.
     */
    public function testAnAddedTrackIsNamedWithTheTrackItWasMadeFrom(): void
    {
        $outcome = SubtitleConversionOutcome::embedded([new SubtitleTrackSummary(2, 'eng', 'ass', 'Signs')], [], '/tmp/out.mkv')
            ->withAddedTracks([['ordinal' => 3, 'sourceOrdinal' => 2, 'name' => 'Signs (Converted from ASS)', 'sourceFormat' => 'ass']]);

        $report = SubtitleConversionReport::added($outcome);

        self::assertSame('Added 1 SRT track', $report->summary);
        self::assertEquals([new SubtitleOutput(3, 'Subtitle 4, Signs (Converted from ASS)', 2, 'ass')], $report->subtitleOutputs);
        self::assertTrue($report->subtitleOutputs[0]->hasBefore());
    }

    /** Several languages read as one phrase. */
    public function testLanguagesReadAsOnePhrase(): void
    {
        $languages = new LanguageUtils();

        self::assertSame('English', SubtitleConversionReport::languageNames($languages, ['en', 'eng']));
        self::assertSame('English, French, or Spanish', SubtitleConversionReport::languageNames($languages, ['en', 'fr', 'es']));
        self::assertSame('', SubtitleConversionReport::languageNames($languages, []));
    }
}
