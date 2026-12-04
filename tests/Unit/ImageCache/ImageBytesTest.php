<?php

declare(strict_types=1);

namespace Tests\Unit\ImageCache;

use App\ImageCache\CoverImage;
use App\ImageCache\ImageBytes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Artwork\ArtworkTest;

/** Pins image format and dimensions to the bytes rather than an upstream MIME label. */
final class ImageBytesTest extends TestCase
{
    /** @return iterable<string, array{string, string, string|null}> */
    public static function formats(): iterable
    {
        yield 'JPEG' => [base64_decode(ArtworkTest::JPEG), 'JPEG', 'jpg'];
        yield 'PNG' => [base64_decode(ArtworkTest::PNG), 'PNG', 'png'];
        yield 'WebP' => [base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA'), 'WebP', null];
        yield 'GIF' => [base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 'GIF', null];
        yield 'unknown' => ['not an image', 'Unrecognized image', null];
    }

    #[DataProvider('formats')]
    public function testTheBytesDetermineTheExtension(string $bytes, string $format, ?string $extension): void
    {
        $image = ImageBytes::inspect($bytes);
        self::assertSame($format, $image->format);
        self::assertSame($extension, $image->extension);
        self::assertSame($format === 'Unrecognized image' ? 0 : 1, $image->width);
        self::assertSame($format === 'Unrecognized image' ? 0 : 1, $image->height);
    }

    public function testAPngWithAJpegHeaderStillGetsAPngExtension(): void
    {
        $cover = new CoverImage(base64_decode(ArtworkTest::PNG), 'image/jpeg');
        self::assertSame('png', ImageBytes::inspect($cover->body)->extension);
    }
}
