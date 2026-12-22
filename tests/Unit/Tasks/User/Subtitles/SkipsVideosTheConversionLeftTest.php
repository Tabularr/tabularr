<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The reason Convert ASS Subtitles to SRT Tracks and Convert VTT Subtitles to SRT Tracks give for a video the workflow left as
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
            NameMark::fromStars('2 ASS subtitles are styled; *Convert Styled ASS Tracks* is off'),
            '2 ASS subtitles are styled; ' . NameMark::of('Convert Styled ASS Tracks') . ' is off (Styled: Track 2, eng, ASS, Track 3, eng, ASS)',
        ];
        yield 'a styled and a clean track count their causes' => [
            ConvertAssToSrt::class,
            [TrackLeftReason::AlreadyClean, TrackLeftReason::Styled],
            '2 subtitles were left as they were, for 2 different reasons',
            '2 subtitles were left as they were, for 2 different reasons (Styled: Track 3, eng, ASS; Already clean: Track 2, eng, SRT)',
        ];
        yield 'a refused conversion beside a styled track says some need a look' => [
            ConvertAssToSrt::class,
            [TrackLeftReason::Styled, TrackLeftReason::ConversionFailed],
            '2 subtitles were left as they were, for 2 different reasons, and some need a look',
            '2 subtitles were left as they were, for 2 different reasons, and some need a look (Could not convert: Track 3, eng, ASS; Styled: Track 2, eng, ASS)',
        ];
        yield 'two empty tracks and a refused one count the tracks' => [
            ConvertVttToSrt::class,
            [TrackLeftReason::Empty, TrackLeftReason::ConversionFailed, TrackLeftReason::Empty],
            '3 subtitles were left as they were, for 2 different reasons, and some need a look',
            '3 subtitles were left as they were, for 2 different reasons, and some need a look (Could not convert: Track 3, eng, ASS; Empty: Track 2, eng, ASS, Track 4, eng, ASS)',
        ];
        yield 'an empty track beside a clean one' => [
            ConvertVttToSrt::class,
            [TrackLeftReason::Empty, TrackLeftReason::AlreadyClean],
            '2 subtitles were left as they were, for 2 different reasons',
            '2 subtitles were left as they were, for 2 different reasons (Empty: Track 2, eng, ASS; Already clean: Track 3, eng, SRT)',
        ];
        yield 'two refused VTT tracks' => [
            ConvertVttToSrt::class,
            [TrackLeftReason::ConversionFailed, TrackLeftReason::ConversionFailed],
            '2 VTT subtitles could not be converted',
            '2 VTT subtitles could not be converted (Could not convert: Track 2, eng, ASS, Track 3, eng, ASS)',
        ];
        yield 'a track of ads' => [ConvertAssToSrt::class, [TrackLeftReason::EveryCueIsAnAd], '1 subtitle would lose every cue', '1 subtitle would lose every cue (Every cue scores as an ad: Track 2, eng, ASS)'];
        yield 'empty tracks' => [ConvertVttToSrt::class, [TrackLeftReason::Empty, TrackLeftReason::Empty], '2 subtitles are empty', '2 subtitles are empty (Empty: Track 2, eng, ASS, Track 3, eng, ASS)'];
        yield 'clean tracks' => [ConvertAssToSrt::class, [TrackLeftReason::AlreadyClean], '1 subtitle is already clean', '1 subtitle is already clean (Already clean: Track 2, eng, SRT)'];
        yield 'tracks equal to the video' => [ConvertAssToSrt::class, [TrackLeftReason::SameAsVideo], '1 subtitle is the same as in the video', '1 subtitle is the same as in the video (Same as in the video: Track 2, eng, ASS)'];
        yield 'tracks outside the cleaning languages' => [
            ConvertVttToSrt::class,
            [TrackLeftReason::OutsideCleaningLanguages],
            NameMark::fromStars('1 subtitle is outside *Subtitle Languages to Clean*'),
            '1 subtitle is outside ' . NameMark::of('Subtitle Languages to Clean') . ' (Outside Subtitle Languages to Clean: Track 2, eng, ASS)',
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
