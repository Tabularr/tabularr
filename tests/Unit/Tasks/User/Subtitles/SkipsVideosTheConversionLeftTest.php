<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The reason Convert Embedded ASS to SRT and Convert Embedded VTT to SRT give for a video the workflow left as
 * it was: the most telling reason is the summary, and every reason gets its own row of tags.
 */
final class SkipsVideosTheConversionLeftTest extends TestCase
{
    /**
     * @param class-string $task
     * @param list<TrackLeftReason> $reasons
     */
    #[DataProvider('leftVideos')]
    public function testALeftVideoSaysWhy(string $task, array $reasons, string $summary, string $logLine): void
    {
        $left = [];
        foreach ($reasons as $i => $reason) {
            $left[] = ['track' => new SubtitleTrackSummary($i + 2, 'eng', $reason === TrackLeftReason::AlreadyClean ? 'srt' : 'ass'), 'reason' => $reason];
        }

        $skip = self::skip($task, SubtitleConversionOutcome::unchanged($left));

        self::assertSame($summary, $skip->reason);
        self::assertSame($logLine, $skip->report()->toLogLine());
    }

    /** @return iterable<string, array{class-string, list<TrackLeftReason>, string, string}> */
    public static function leftVideos(): iterable
    {
        yield 'no track names the wanted tracks' => [ConvertAssToSrt::class, [], 'No English ASS subtitle', 'No English ASS subtitle'];
        yield 'two styled tracks name the option' => [
            ConvertAssToSrt::class,
            [TrackLeftReason::Styled, TrackLeftReason::Styled],
            '2 ASS subtitles are styled; Convert Styled ASS Tracks is off',
            '2 ASS subtitles are styled; Convert Styled ASS Tracks is off (Styled: Track 2 · eng · ASS, Track 3 · eng · ASS)',
        ];
        yield 'a styled track outranks a clean one' => [
            ConvertAssToSrt::class,
            [TrackLeftReason::AlreadyClean, TrackLeftReason::Styled],
            '1 ASS subtitle is styled; Convert Styled ASS Tracks is off',
            '1 ASS subtitle is styled; Convert Styled ASS Tracks is off (Styled: Track 3 · eng · ASS; Already clean: Track 2 · eng · SRT)',
        ];
        yield 'a refused conversion outranks everything' => [
            ConvertAssToSrt::class,
            [TrackLeftReason::Styled, TrackLeftReason::ConversionFailed],
            '1 ASS subtitle could not be converted',
            '1 ASS subtitle could not be converted (Could not convert: Track 3 · eng · ASS; Styled: Track 2 · eng · ASS)',
        ];
        yield 'two refused VTT tracks' => [
            ConvertVttToSrt::class,
            [TrackLeftReason::ConversionFailed, TrackLeftReason::ConversionFailed],
            '2 VTT subtitles could not be converted',
            '2 VTT subtitles could not be converted (Could not convert: Track 2 · eng · ASS, Track 3 · eng · ASS)',
        ];
        yield 'a track of ads' => [ConvertAssToSrt::class, [TrackLeftReason::EveryCueIsAnAd], '1 subtitle would lose every cue', '1 subtitle would lose every cue (Every cue scores as an ad: Track 2 · eng · ASS)'];
        yield 'empty tracks' => [ConvertVttToSrt::class, [TrackLeftReason::Empty, TrackLeftReason::Empty], '2 subtitles are empty', '2 subtitles are empty (Empty: Track 2 · eng · ASS, Track 3 · eng · ASS)'];
        yield 'clean tracks' => [ConvertAssToSrt::class, [TrackLeftReason::AlreadyClean], '1 subtitle is already clean', '1 subtitle is already clean (Already clean: Track 2 · eng · SRT)'];
        yield 'tracks equal to the video' => [ConvertAssToSrt::class, [TrackLeftReason::SameAsVideo], '1 subtitle is the same as in the video', '1 subtitle is the same as in the video (Same as in the video: Track 2 · eng · ASS)'];
        yield 'tracks outside the cleaning languages' => [
            ConvertVttToSrt::class,
            [TrackLeftReason::OutsideCleaningLanguages],
            '1 subtitle is outside Subtitle Languages to Clean',
            '1 subtitle is outside Subtitle Languages to Clean (Outside Subtitle Languages to Clean: Track 2 · eng · ASS)',
        ];
    }

    /** @param class-string $task */
    private static function skip(string $task, SubtitleConversionOutcome $outcome): TaskSkip
    {
        $class = new \ReflectionClass($task);
        $format = $task === ConvertAssToSrt::class ? 'ASS' : 'VTT';
        $skip = $class->getMethod('nothingConverted')->invoke($class->newInstanceWithoutConstructor(), $outcome, $format, 'English ' . $format);
        self::assertInstanceOf(TaskSkip::class, $skip);

        return $skip;
    }
}
