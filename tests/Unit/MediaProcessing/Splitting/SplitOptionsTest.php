<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\SplitOptions;
use PHPUnit\Framework\TestCase;

final class SplitOptionsTest extends TestCase
{
    public function testDefaults(): void
    {
        $options = new SplitOptions();

        self::assertFalse($options->debug);
        self::assertSame(
            [SplitOptions::DEFAULT_BLACK_MIN_SECONDS, SplitOptions::DEFAULT_BLACK_PICTURE_RATIO, SplitOptions::DEFAULT_BLACK_PIXEL_LUMINANCE],
            [$options->blackMinDuration, $options->blackPictureRatio, $options->blackPixelLuminance],
        );
    }

    public function testExplicitValuesRoundTrip(): void
    {
        $options = new SplitOptions(debug: true, blackMinDuration: 0.5, blackPictureRatio: 0.9, blackPixelLuminance: 0.2);

        self::assertTrue($options->debug);
        self::assertSame([0.5, 0.9, 0.2], [$options->blackMinDuration, $options->blackPictureRatio, $options->blackPixelLuminance]);
    }
}
