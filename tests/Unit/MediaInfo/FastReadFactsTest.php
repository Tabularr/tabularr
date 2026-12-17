<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\MediaInfo\DetailedMediaInfoField;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\FastReadFacts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A fast-read track waits for a field only when the detailed read can change it: an AAC or
 * Opus track never waits for its format, a DTS or TrueHD track always does, and an AC-3 track
 * waits only when the fast read did not open its stream.
 */
final class FastReadFactsTest extends TestCase
{
    /** @return iterable<string, array{DetailedMediaInfoField, array<string, string>, bool}> */
    public static function tracks(): iterable
    {
        $format = DetailedMediaInfoField::AudioFormat;
        yield 'AAC never waits for its format' => [$format, ['format' => 'AAC', 'format_commercial_if_any' => ''], false];
        yield 'Opus never waits for its format' => [$format, ['format' => 'Opus', 'format_commercial_if_any' => ''], false];
        yield 'FLAC never waits for its format' => [$format, ['format' => 'FLAC', 'format_commercial_if_any' => ''], false];
        yield 'DTS waits, because it can be DTS-HD Master Audio' => [$format, ['format' => 'DTS', 'format_commercial_if_any' => ''], true];
        yield 'TrueHD waits' => [$format, ['format' => 'TrueHD', 'format_commercial_if_any' => ''], true];
        yield 'MLP FBA is a track the fast read opened, so it does not wait' => [$format, ['format' => 'MLP FBA', 'format_commercial_if_any' => 'Dolby TrueHD with Dolby Atmos'], false];
        yield 'DTS the fast read opened does not wait' => [$format, ['format' => 'DTS', 'format_commercial_if_any' => 'DTS-HD Master Audio'], false];
        yield 'AC-3 the fast read opened does not wait' => [$format, ['format' => 'AC-3', 'format_commercial_if_any' => 'Dolby Digital'], false];
        yield 'AC-3 the fast read did not open waits' => [$format, ['format' => 'AC-3', 'format_commercial_if_any' => ''], true];
        yield 'E-AC-3 the fast read did not open waits' => [$format, ['format' => 'E-AC-3', 'format_commercial_if_any' => ''], true];

        $layout = DetailedMediaInfoField::AudioChannelLayout;
        yield 'AAC never waits for its layout' => [$layout, ['format' => 'AAC', 'channel_layout' => ''], false];
        yield 'DTS with a layout does not wait for it' => [$layout, ['format' => 'DTS', 'channel_layout' => 'C L R Ls Rs LFE'], false];
        yield 'DTS with no layout waits for it' => [$layout, ['format' => 'DTS', 'channel_layout' => ''], true];

        $bitRate = DetailedMediaInfoField::AudioBitRate;
        yield 'DTS waits for its bit rate, which is the core rate' => [$bitRate, ['format' => 'DTS', 'format_commercial_if_any' => ''], true];
        yield 'DTS the fast read opened does not wait for its bit rate' => [$bitRate, ['format' => 'DTS', 'format_commercial_if_any' => 'DTS-HD Master Audio'], false];
        yield 'MPEG Audio waits for its bit rate' => [$bitRate, ['format' => 'MPEG Audio', 'format_commercial_if_any' => ''], true];
        yield 'AAC never waits for its bit rate' => [$bitRate, ['format' => 'AAC', 'format_commercial_if_any' => ''], false];

        $kind = DetailedMediaInfoField::AudioServiceKind;
        yield 'unopened AC-3 waits for its service kind' => [$kind, ['format' => 'AC-3', 'format_commercial_if_any' => '', 'service_kind' => ''], true];
        yield 'opened AC-3 does not wait for its service kind' => [$kind, ['format' => 'AC-3', 'format_commercial_if_any' => 'Dolby Digital', 'service_kind' => 'CM'], false];

        yield 'every audio track waits for its delay' => [DetailedMediaInfoField::AudioDelay, ['format' => 'AAC'], true];
        yield 'every video track waits for its frame rate' => [DetailedMediaInfoField::VideoFrameRate, ['format' => 'HEVC'], true];
        yield 'a stored frame count is final' => [DetailedMediaInfoField::VideoFrameCount, ['format' => 'HEVC', 'frame_count' => '1800'], false];
        yield 'an empty frame count waits' => [DetailedMediaInfoField::VideoFrameCount, ['format' => 'HEVC', 'frame_count' => ''], true];

        $hdr = DetailedMediaInfoField::VideoHdrFormat;
        yield 'Dolby Vision alone waits for its HDR10 fallback' => [$hdr, ['format' => 'HEVC', 'hdr_format' => 'Dolby Vision'], true];
        yield 'Dolby Vision with its fallback does not wait' => [$hdr, ['format' => 'HEVC', 'hdr_format' => 'Dolby Vision / SMPTE ST 2086'], false];
        yield 'HDR10 does not wait' => [$hdr, ['format' => 'HEVC', 'hdr_format' => 'SMPTE ST 2086'], false];
        yield 'no HDR does not wait' => [$hdr, ['format' => 'HEVC', 'hdr_format' => ''], false];

        $length = DetailedMediaInfoField::Length;
        yield 'a length waits while the video track has no delay' => [$length, ['format' => 'AVC', 'delay' => ''], true];
        yield 'a length waits for a video track whose delay was not asked' => [$length, ['format' => 'AVC'], true];
        yield 'a length read with the video delay is final' => [$length, ['format' => 'AVC', 'delay' => '600.005'], false];
        yield 'a length read with a video delay of 0 is final' => [$length, ['format' => 'HEVC', 'delay' => '0'], false];
    }

    /** @param array<string, string> $track */
    #[DataProvider('tracks')]
    public function testATrackWaitsOnlyWhenTheDetailedReadCanChangeTheField(DetailedMediaInfoField $field, array $track, bool $waits): void
    {
        self::assertSame($waits, FastReadFacts::canHide($field, $track));
    }

    public function testAStepThatReadsTheFirstTracksIgnoresALaterTrack(): void
    {
        $audio = [['format' => 'AAC', 'format_commercial_if_any' => ''], ['format' => 'DTS', 'format_commercial_if_any' => '']];

        self::assertFalse(FastReadFacts::canHideAny(DetailedMediaInfoNeed::ofFirstTracks(DetailedMediaInfoField::AudioFormat), $audio, []));
        self::assertTrue(FastReadFacts::canHideAny(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat), $audio, []));
    }

    public function testAStepThatNeedsNothingNeverWaits(): void
    {
        self::assertFalse(FastReadFacts::canHideAny(DetailedMediaInfoNeed::none(), [['format' => 'DTS']], [['format' => 'HEVC']]));
    }

    public function testAFileWithNoTrackOfTheKindDoesNotWait(): void
    {
        self::assertFalse(FastReadFacts::canHideAny(DetailedMediaInfoNeed::ofEveryTrack(DetailedMediaInfoField::AudioFormat), [], [['format' => 'HEVC']]));
    }
}
