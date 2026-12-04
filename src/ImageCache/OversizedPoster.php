<?php

declare(strict_types=1);

namespace App\ImageCache;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\AppMemoryProbe;

/**
 * Writes a poster wider than {@see SettingsRegistry::ARTWORK_POSTER_WIDTH_PX} again at that width,
 * where GD is there and the result is smaller. TheTVDB serves one size of each poster, 680 by
 * 1,000, and Lidarr often only the whole cover. It takes about 15 ms and leaves a third of the
 * bytes.
 *
 * A picture is decoded only where the process has room for it, because a source can send a few
 * kilobytes that decode to hundreds of megabytes, and running out ends the request.
 */
final class OversizedPoster
{
    /** The JPEG quality of a written poster. */
    private const int QUALITY = 85;

    /** The most pixels a poster may hold to be written again, about 100 MB decoded. */
    private const int MAX_PIXELS = 25_000_000;

    /** What a decoded pixel of a JPEG takes, which GD reads a line at a time. */
    private const int JPEG_BYTES_PER_PIXEL = 5;

    /**
     * What a decoded pixel of any other format takes. GD reads a PNG whole, at up to 8 bytes a pixel
     * for 16 bits a channel, before it copies it into its own 4.
     */
    private const int OTHER_BYTES_PER_PIXEL = 12;

    /** The part of the memory the process has left that a decode may take. */
    private const float ROOM_SHARE = 0.8;

    /** The poster as it came, or written smaller. */
    public static function shrink(CoverImage $image): CoverImage
    {
        $size = function_exists('imagecreatefromstring') ? @getimagesizefromstring($image->body) : false;
        if ($size === false || $size[0] <= SettingsRegistry::ARTWORK_POSTER_WIDTH_PX || $size[0] * $size[1] > self::MAX_PIXELS) {
            return $image;
        }
        $height = self::targetHeight($size[0], $size[1]);
        $perPixel = $size[2] === IMAGETYPE_JPEG ? self::JPEG_BYTES_PER_PIXEL : self::OTHER_BYTES_PER_PIXEL;
        if (!self::fits($size[0] * $size[1] * $perPixel + 2 * SettingsRegistry::ARTWORK_POSTER_WIDTH_PX * $height * 4)) {
            return $image;
        }
        $written = self::written($image->body, $height, $size[2] === IMAGETYPE_JPEG);

        return $written === '' || strlen($written) >= strlen($image->body) ? $image : new CoverImage($written, 'image/jpeg', $image->validator);
    }

    /** Whether this process has the bytes left, which a process with no limit always has. */
    private static function fits(int $bytes): bool
    {
        $limit = AppMemoryProbe::parseMemoryLimit((string) ini_get('memory_limit'));

        return $limit === null || $bytes <= ($limit - memory_get_usage()) * self::ROOM_SHARE;
    }

    private static function targetHeight(int $width, int $height): int
    {
        return max(1, (int) round($height * SettingsRegistry::ARTWORK_POSTER_WIDTH_PX / $width));
    }

    private static function written(string $bytes, int $height, bool $opaque): string
    {
        $source = @imagecreatefromstring($bytes);
        // The triangle filter averages the pixels it drops and takes a quarter of the time of
        // imagecopyresampled().
        $scaled = $source === false ? false : imagescale($source, SettingsRegistry::ARTWORK_POSTER_WIDTH_PX, $height, IMG_TRIANGLE);
        unset($source);
        if ($scaled !== false && !$opaque) {
            $scaled = self::onWhite($scaled);
        }
        $stream = $scaled === false ? false : fopen('php://memory', 'w+b');
        if ($scaled === false || $stream === false) {
            return '';
        }
        imagejpeg($scaled, $stream, self::QUALITY);
        rewind($stream);
        $written = (string) stream_get_contents($stream);
        fclose($stream);

        return $written;
    }

    /** The picture on white, because a JPEG has no transparency. */
    private static function onWhite(\GdImage $picture): \GdImage|false
    {
        $width = imagesx($picture);
        $height = imagesy($picture);
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas !== false) {
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagecopy($canvas, $picture, 0, 0, 0, 0, $width, $height);
        }

        return $canvas;
    }
}
