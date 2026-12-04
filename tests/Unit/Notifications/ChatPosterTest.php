<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\ImageCache\CoverImage;
use App\Notifications\ChatPoster;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\FixedPosters;

/**
 * A poster within its limit travels as it is, a larger one is written again as a smaller
 * JPEG, and bytes that are no image or cannot fit travel as no poster.
 */
final class ChatPosterTest extends TestCase
{
    /** A PNG of one palette color at one bit a pixel, written without GD, so a large one costs little to build. */
    private static function onePalettePng(int $width, int $height): string
    {
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $row = "\0" . str_repeat("\0", intdiv($width + 7, 8));

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 1, 3, 0, 0, 0))
            . $chunk('PLTE', "\x30\x60\x90")
            . $chunk('IDAT', (string) gzcompress(str_repeat($row, $height), 9))
            . $chunk('IEND', '');
    }

    public function testAPosterWithinItsLimitTravelsAsItIsUnderTheNameOfItsType(): void
    {
        $png = FixedPosters::png(2000);

        $poster = ChatPoster::fit(new CoverImage($png->body, 'application/octet-stream'), 2000 + 100);

        self::assertNotNull($poster);
        self::assertSame($png->body, $poster->bytes);
        self::assertSame('image/png', $poster->contentType);
        self::assertSame('poster.png', $poster->fileName);
    }

    public function testBytesThatAreNoImageTravelAsNoPoster(): void
    {
        self::assertNull(ChatPoster::fit(new CoverImage('<html>Not found</html>', 'image/jpeg'), 1024));
        self::assertNull(ChatPoster::fit(new CoverImage('', 'image/jpeg'), 1024));
    }

    /** Even the narrowest JPEG passes ten bytes, so the poster is left off rather than sent too large. */
    public function testAPosterThatCannotFitTravelsAsNoPoster(): void
    {
        self::assertNull(ChatPoster::fit(FixedPosters::png(5000), 10));
    }

    #[RequiresPhpExtension('gd')]
    public function testAPosterOverItsLimitIsWrittenAsANarrowerJpegThatFits(): void
    {
        $large = FixedPosters::jpeg(2000, 3000, 3 * 1024 * 1024);
        self::assertGreaterThan(3 * 1024 * 1024, strlen($large->body));

        $poster = ChatPoster::fit($large, 1024 * 1024);

        self::assertNotNull($poster);
        self::assertLessThanOrEqual(1024 * 1024, strlen($poster->bytes));
        self::assertSame('image/jpeg', $poster->contentType);
        self::assertSame('poster.jpg', $poster->fileName);
        $size = getimagesizefromstring($poster->bytes);
        self::assertIsArray($size);
        self::assertSame(ChatPoster::SHRINK_WIDTHS[0], $size[0]);
        self::assertSame(1500, $size[1]);
    }

    /**
     * A poster over its limit and past the pixel bound is left off before GD decodes it. The
     * poster is a one-color palette PNG of a few kilobytes, which GD would shrink to fit.
     */
    #[RequiresPhpExtension('gd')]
    public function testAPosterPastThePixelBoundIsLeftOffUndecoded(): void
    {
        $side = (int) ceil(sqrt(ChatPoster::SHRINK_MAX_PIXELS)) + 1;
        $png = self::onePalettePng($side, $side);

        self::assertNull(ChatPoster::fit(new CoverImage($png, 'image/png'), strlen($png) - 1));
        $within = self::onePalettePng(4000, 6000);
        self::assertNotNull(ChatPoster::fit(new CoverImage($within, 'image/png'), strlen($within) - 1), 'A poster within the bound is still written again.');
    }

    #[RequiresPhpExtension('gd')]
    public function testATightLimitStepsDownToANarrowerWidth(): void
    {
        $poster = ChatPoster::fit(FixedPosters::jpeg(2000, 3000), 20 * 1024);

        self::assertNotNull($poster);
        self::assertLessThanOrEqual(20 * 1024, strlen($poster->bytes));
        $size = getimagesizefromstring($poster->bytes);
        self::assertIsArray($size);
        self::assertLessThan(ChatPoster::SHRINK_WIDTHS[0], $size[0]);
    }
}
