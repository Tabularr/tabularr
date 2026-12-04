<?php

declare(strict_types=1);

namespace Tests\Support\Artwork;

/**
 * One-pixel images whose bytes are a real raster, for a test that feeds a fetched answer to a
 * client that keeps only image bytes. A different color gives different bytes.
 */
final class TinyImages
{
    public static function jpeg(int $color = 0): string
    {
        return self::render($color, static fn(\GdImage $image): bool => imagejpeg($image));
    }

    public static function png(int $color = 0): string
    {
        return self::render($color, static fn(\GdImage $image): bool => imagepng($image));
    }

    public static function webp(int $color = 0): string
    {
        return self::render($color, static fn(\GdImage $image): bool => imagewebp($image));
    }

    /** The image of a MIME type. */
    public static function of(string $mimeType, int $color = 0): string
    {
        return match ($mimeType) {
            'image/png' => self::png($color),
            'image/webp' => self::webp($color),
            default => self::jpeg($color),
        };
    }

    /** @param \Closure(\GdImage): bool $write */
    private static function render(int $color, \Closure $write): string
    {
        $image = imagecreatetruecolor(1, 1);
        imagesetpixel($image, 0, 0, $color);
        ob_start();
        $write($image);

        return (string) ob_get_clean();
    }
}
