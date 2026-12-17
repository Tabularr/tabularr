<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\MediaInfo\VideoBitrateSource;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\VideoBitrateColumn;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The Bitrate column shows, sorts, and filters by the figure Find Low Bitrate for Resolution
 * compares, which each video track stores, and a cell whose figure is not MediaInfo's own says
 * where it comes from.
 */
#[CoversClass(VideoBitrateColumn::class)]
final class VideoBitrateColumnTest extends TestCase
{
    public function testTheColumnReadsTheStoredFigure(): void
    {
        self::assertSame('bit_rate_figure', MediaColumnReferenceCatalog::physicalColumn('video', 'bit_rate'));
        self::assertStringContainsString('"bit_rate_figure"', (string) MediaColumnReferenceCatalog::multiTrackSortExpression(VideoBitrateColumn::KEY));
    }

    public function testATooltipSaysWhereAFigureThatIsNotMediaInfosOwnComesFrom(): void
    {
        self::assertSame('', VideoBitrateColumn::tooltip([null, null]));
        self::assertSame("The file's overall bitrate less its audio.", VideoBitrateColumn::tooltip([VideoBitrateSource::File->value, null]));
        self::assertSame(
            "The file's overall bitrate less its audio, because the video track's own bitrate is far from it.",
            VideoBitrateColumn::tooltip([VideoBitrateSource::FileFarFromTrack->value, VideoBitrateSource::FileFarFromTrack->value]),
        );
        self::assertSame("The video stream's size over its length, because MediaInfo gives the video no bitrate.", VideoBitrateColumn::tooltip(['stream_size', 'unknown']));
    }
}
