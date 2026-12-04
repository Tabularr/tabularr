<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\MediaInfo\StillImageFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins image spellings without treating real video codecs as artwork. */
final class StillImageFormatTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function formats(): iterable
    {
        foreach (['JPEG', 'MJPEG', 'V_MJPEG', 'PNG', 'V_PNG', 'GIF', 'BMP', 'WebP', 'mjpeg', ' png ', '0x4d4a5047 "MJPG"', '0x4d504e47 "MPNG"'] as $format) {
            yield $format => [$format, true];
        }
        foreach (['V_QUICKTIME', 'HEVC', 'AVC', 'AV1', 'VP9', '', 'V_MS/VFW/FOURCC'] as $format) {
            yield ($format === '' ? 'empty' : $format) => [$format, false];
        }
    }

    #[DataProvider('formats')]
    public function testImageAndVideoFormats(string $format, bool $image): void
    {
        self::assertSame($image, StillImageFormat::isImage($format));
    }
}
