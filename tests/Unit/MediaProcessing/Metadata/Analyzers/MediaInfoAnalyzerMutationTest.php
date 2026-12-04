<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata\Analyzers;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Holds stream-size boundaries and independent resolution dimensions. */
final class MediaInfoAnalyzerMutationTest extends TestCase
{
    /** @return iterable<string, array{MediaInfoRecord}> */
    public static function unknownStreamSizes(): iterable
    {
        yield 'missing general' => [new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamSize: 1000)])];
        yield 'missing general size' => [new MediaInfoRecord(general: new MediaInfoGeneral(), videoTracks: [new MediaInfoVideo(streamSize: 1000)])];
        yield 'missing video size' => [new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamSize: 1000), new MediaInfoVideo()])];
        yield 'missing audio size' => [new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamSize: 1000)], audioTracks: [new MediaInfoAudio()])];
    }

    #[DataProvider('unknownStreamSizes')]
    public function testUnknownSizesContributeZeroWithNoTolerance(MediaInfoRecord $record): void
    {
        $result = (new MediaInfoAnalyzer())->isValidStreamSize($record, 1000, 0.0);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue());
    }

    /** @return iterable<string, array{int, bool}> */
    public static function toleranceEdges(): iterable
    {
        yield 'lower boundary' => [900, true];
        yield 'below lower boundary' => [899, false];
        yield 'upper boundary' => [1100, true];
        yield 'above upper boundary' => [1101, false];
    }

    #[DataProvider('toleranceEdges')]
    public function testToleranceIncludesBothBoundaries(int $size, bool $expected): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(streamSize: $size)]);
        $result = (new MediaInfoAnalyzer())->isValidStreamSize($record, 1000, 0.1);
        self::assertTrue($result->isSuccess());
        self::assertSame($expected, $result->getValue());
    }

    /** @return iterable<string, array{int, int, ?string}> */
    public static function asymmetricResolutions(): iterable
    {
        yield 'NTSC height with wide frame' => [1000, 480, '480p'];
        yield 'below NTSC height with wide frame' => [1000, 479, null];
        yield 'above NTSC height with wide frame' => [1000, 481, null];
        yield 'large height below largest width' => [4223, 2376, '2160p'];
        yield 'large width below largest height' => [4224, 2375, '2160p'];
        yield 'UHD height below UHD width' => [2815, 1584, '1080p'];
        yield 'UHD width below UHD height' => [2816, 1583, '1080p'];
        yield 'FHD height below FHD width' => [1403, 778, '720p'];
        yield 'FHD width below FHD height' => [1404, 777, '720p'];
        yield 'PAL height below PAL width' => [791, 528, null];
        yield 'PAL width below PAL height' => [792, 527, null];
        yield 'small frame below both PAL dimensions' => [791, 527, '480p'];
    }

    #[DataProvider('asymmetricResolutions')]
    public function testBothDimensionsMustReachTheResolutionRung(int $width, int $height, ?string $expected): void
    {
        $record = new MediaInfoRecord(videoTracks: [new MediaInfoVideo(width: $width, height: $height)]);
        self::assertSame($expected, (new MediaInfoAnalyzer())->getVideoResolution($record));
    }

    public function testSmallerAndMissingTracksCannotReplaceTheLargestDimensions(): void
    {
        $record = new MediaInfoRecord(videoTracks: [
            new MediaInfoVideo(width: 2816, height: 1584),
            new MediaInfoVideo(width: 600, height: 400),
            new MediaInfoVideo(),
        ]);
        self::assertSame('2160p', (new MediaInfoAnalyzer())->getVideoResolution($record));
    }
}
