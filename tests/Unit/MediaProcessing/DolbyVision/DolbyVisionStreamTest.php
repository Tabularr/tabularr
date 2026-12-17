<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\DolbyVision;

use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\DolbyVision\DolbyVisionStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Dolby Vision fields below are the ones MediaInfo 25.04 wrote for the test files made on lab
 * guest 1396, in the private `verify/dolby-vision-tasks-2026-12-17/logs/1396-gen-media.log`.
 */
final class DolbyVisionStreamTest extends TestCase
{
    /** @return iterable<string, array{MediaInfoVideo, int, string, ?string, bool}> */
    public static function profiles(): iterable
    {
        yield 'profile 7 in one track' => [self::video('HEVC', 'Dolby Vision / SMPTE ST 2086', 'dvhe.07 / ', 'BL+EL+RPU / ', 'Blu-ray / HDR10'), 7, '7', 'HDR10', true];
        yield 'profile 8.1' => [self::video('HEVC', 'Dolby Vision / SMPTE ST 2086', 'dvhe.08 / ', 'BL+RPU / ', 'HDR10 / HDR10'), 8, '8.1', 'HDR10', false];
        yield 'profile 8.4' => [self::video('HEVC', 'Dolby Vision', 'dvhe.08', 'BL+RPU', 'HLG'), 8, '8.4', 'HLG', false];
        yield 'profile 5' => [self::video('HEVC', 'Dolby Vision', 'dvhe.05', 'BL+RPU', null), 5, '5', null, false];
        yield 'profile 10.1 in AV1' => [self::video('AV1', 'Dolby Vision / SMPTE ST 2086 / SMPTE ST 2086', 'dav1.10 / ', 'BL+RPU / ', 'HDR10 / HDR10 / HDR10'), 10, '10.1', 'HDR10', false];
    }

    #[DataProvider('profiles')]
    public function testReadsTheProfileThePictureUnderneathAndTheLayers(MediaInfoVideo $video, int $profile, string $name, ?string $picture, bool $enhancement): void
    {
        $stream = DolbyVisionStream::fromVideoTracks([$video]);

        self::assertNotNull($stream);
        self::assertSame(
            [$profile, $name, $picture, $enhancement, false, 0],
            [$stream->profile, $stream->profileName(), $stream->pictureUnderneath(), $stream->hasEnhancementLayer(), $stream->isTwoTracks(), $stream->pictureVideoIndex()],
        );
    }

    public function testAVideoWithoutDolbyVisionHasNone(): void
    {
        self::assertNull(DolbyVisionStream::fromVideoTracks([self::video('HEVC', 'SMPTE ST 2086', null, null, 'HDR10')]));
        self::assertNull(DolbyVisionStream::fromVideoTracks([]));
    }

    /** MediaInfo reads Dolby Vision only in the enhancement layer's own track, and the base layer is the HEVC track before it. */
    public function testAnEnhancementLayerInATrackOfItsOwnNamesTheBaseLayerTrack(): void
    {
        $stream = DolbyVisionStream::fromVideoTracks([
            self::video('HEVC', 'SMPTE ST 2086', null, null, 'HDR10', trackId: 1, frames: 72),
            self::video('HEVC', 'Dolby Vision', 'dvhe.07', 'BL+EL+RPU', 'Blu-ray', trackId: 2, frames: 72),
        ]);

        self::assertNotNull($stream);
        self::assertSame(
            [7, true, 1, 2, 0, 1, 0, 72, 'HDR10'],
            [$stream->profile, $stream->isTwoTracks(), $stream->videoIndex, $stream->trackId, $stream->baseVideoIndex, $stream->baseTrackId, $stream->pictureVideoIndex(), $stream->frameCount, $stream->pictureUnderneath()],
        );
    }

    private static function video(string $format, string $hdr, ?string $profile, ?string $settings, ?string $compatibility, int $trackId = 1, ?int $frames = null): MediaInfoVideo
    {
        return new MediaInfoVideo(
            trackId: $trackId,
            format: $format,
            hdrFormat: $hdr,
            hdrFormatCompatibility: $compatibility,
            hdrFormatProfile: $profile,
            hdrFormatSettings: $settings,
            frameCount: $frames,
        );
    }
}
