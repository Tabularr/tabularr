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
}
