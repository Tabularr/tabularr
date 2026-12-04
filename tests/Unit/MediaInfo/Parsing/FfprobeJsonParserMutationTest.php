<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\FfprobeJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies parser boundaries and competing sources for stream fields. */
final class FfprobeJsonParserMutationTest extends TestCase
{
    /** @return iterable<string, array{string, ?float}> */
    public static function taggedDurations(): iterable
    {
        yield 'hours and minutes' => ['02:03:04.125', 7384.125];
        yield 'leading text' => ['x02:03:04.125', null];
        yield 'trailing text' => ['02:03:04.125x', null];
    }

    #[DataProvider('taggedDurations')]
    public function testDurationStatisticsRequireACompleteTimestamp(string $value, ?float $expected): void
    {
        $record = $this->parse(['format' => ['format_name' => 'matroska,webm'], 'streams' => [
            ['codec_type' => 'audio', 'codec_name' => 'flac', 'tags' => ['DURATION' => $value]],
        ]]);
        self::assertSame($expected, $record->audioTracks[0]->duration);
    }

    /** @return iterable<string, array{string, ?float, ?int, ?int}> */
    public static function frameRates(): iterable
    {
        yield 'fractional' => ['30000/1001', 29.97, 30000, 1001];
        yield 'zero numerator' => ['0/1001', null, null, null];
        yield 'zero denominator' => ['30000/0', null, null, null];
        yield 'leading text' => ['x30000/1001', null, null, null];
        yield 'trailing text' => ['30000/1001x', null, null, null];
    }

    #[DataProvider('frameRates')]
    public function testFrameRatesRetainPrecisionAndRejectInvalidRatios(
        string $raw,
        ?float $rate,
        ?int $num,
        ?int $den,
    ): void {
        $record = $this->parse(['format' => ['format_name' => 'avi'], 'streams' => [
            ['codec_type' => 'video', 'codec_name' => 'h264', 'r_frame_rate' => $raw],
        ]]);
        $video = $record->videoTracks[0];
        self::assertSame([$rate, $num, $den], [$video->frameRate, $video->frameRateNum, $video->frameRateDen]);
    }

    public function testStreamSourcesWinOverFallbacksAndSamplingCountsRound(): void
    {
        $record = $this->parse(['format' => ['format_name' => 'avi'], 'streams' => [
            ['codec_type' => 'video', 'codec_name' => 'h264', 'bits_per_raw_sample' => '12', 'pix_fmt' => 'yuv420p10le',
                'sample_aspect_ratio' => '1:3', 'display_aspect_ratio' => '16:9', 'tags' => ['language' => ' UND ']],
            ['codec_type' => 'audio', 'codec_name' => 'flac', 'duration' => '0.00004', 'sample_rate' => '48000',
                'bit_rate' => '128000', 'bits_per_raw_sample' => '24', 'bits_per_sample' => '16',
                'tags' => ['BPS' => '64000', 'title' => '  Track  ']],
            ['codec_type' => 'audio', 'codec_name' => 'aac', 'duration' => '0.00003', 'sample_rate' => '48000'],
        ]]);
        $video = $record->videoTracks[0];
        $audio = $record->audioTracks[0];
        self::assertSame([12, 0.333, 1.778, null, null], [
            $video->bitDepth, $video->pixelAspectRatio, $video->displayAspectRatio,
            $video->language, $video->languageNormalized,
        ]);
        self::assertSame([128000, 24, 2, 'Lossless', 'Track'], [
            $audio->bitRate, $audio->bitDepth, $audio->samplingCount, $audio->compressionMode, $audio->title,
        ]);
        self::assertSame(1, $record->audioTracks[1]->samplingCount);
    }

    public function testInvalidStreamsDoNotHideLaterTracksAndFirstCoverWins(): void
    {
        $record = $this->parse(['format' => ['format_name' => 'mp3', 'tags' => ['album' => 'A']], 'streams' => [
            null,
            ['codec_type' => 'attachment'],
            ['codec_type' => 'audio', 'codec_name' => 'mp3'],
            ['codec_type' => 'video', 'codec_name' => 'png', 'disposition' => ['attached_pic' => 1],
                'tags' => ['comment' => 'Front']],
            ['codec_type' => 'video', 'codec_name' => 'mjpeg', 'disposition' => ['attached_pic' => 1],
                'tags' => ['comment' => 'Back']],
        ]]);
        self::assertCount(1, $record->audioTracks);
        self::assertSame([], $record->videoTracks);
        self::assertSame([2, 'Front', 'image/png'], [
            $record->general?->imageCount, $record->music?->coverType, $record->music?->coverMime,
        ]);
    }

    public function testVersionIsTrimmedAndBoundedAndFingerprintsLeaveOtherTags(): void
    {
        $record = $this->parse([
            'program_version' => ['version' => '  ' . str_repeat('v', 80) . '  '],
            'format' => ['format_name' => 'mp3', 'tags' => [
                'ACOUSTID_FINGERPRINT' => 'large', 'album' => 'A', 'title' => 'B', 'genre' => 'Rock',
            ]],
        ]);
        self::assertSame('ffprobe ' . str_repeat('v', 56), $record->general?->mediainfoVersion);
        self::assertSame(['album' => 'A', 'title' => 'B', 'genre' => 'Rock'], $record->general->extra);
        $withoutVersion = $this->parse(['format' => ['format_name' => 'mp3'], 'program_version' => ['version' => ' ']]);
        self::assertNull($withoutVersion->general?->mediainfoVersion);
    }

    public function testImageContainerUsesTheFirstNonemptyPictureCodec(): void
    {
        $record = $this->parse(['format' => ['format_name' => 'image2'], 'streams' => [
            ['codec_type' => 'video', 'codec_name' => ''],
            ['codec_type' => 'video', 'codec_name' => 'png'],
            ['codec_type' => 'video', 'codec_name' => 'mjpeg'],
        ]]);
        self::assertSame('PNG', $record->general?->format);
        self::assertSame(3, $record->general->imageCount);
    }

    /** @param array<string, mixed> $json */
    private function parse(array $json): MediaInfoRecord
    {
        return (new FfprobeJsonParser(
            self::createStub(LoggerInterface::class),
            new LanguageUtils(),
            new MusicTagNormalizer(),
        ))->parse($json, 17, 100, 200);
    }
}
