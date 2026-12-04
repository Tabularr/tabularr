<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ImageCache\CoverImage;

/**
 * A title's poster as a chat message attaches it: the image's bytes, its type and a file name
 * whose extension matches the bytes.
 *
 * {@see fit()} keeps a poster within a service's byte limit. A JPEG, PNG, WebP or GIF within
 * the limit travels as it is. A larger one is written again as a JPEG at narrower widths until
 * it fits, which needs the GD extension, and a poster that still cannot fit, or bytes that are
 * no image, travel as no poster at all. A larger one of more than {@see SHRINK_MAX_PIXELS}
 * pixels is left off before GD decodes it, because GD holds four bytes a pixel.
 */
final readonly class ChatPoster
{
    /** The widths a poster over its limit is written at, widest first. */
    public const array SHRINK_WIDTHS = [1000, 700, 500, 350, 250, 160];

    /** The JPEG quality of a written poster. */
    public const int SHRINK_QUALITY = 82;

    /** The most pixels a poster over its limit may hold to be written again, about 100 MB decoded. */
    public const int SHRINK_MAX_PIXELS = 25_000_000;

    /** The image types each chat service shows, and the extension and media type of each. */
    private const array TYPES = [
        IMAGETYPE_JPEG => ['jpg', 'image/jpeg'],
        IMAGETYPE_PNG  => ['png', 'image/png'],
        IMAGETYPE_WEBP => ['webp', 'image/webp'],
        IMAGETYPE_GIF  => ['gif', 'image/gif'],
    ];

    private function __construct(
        public string $bytes,
        public string $contentType,
        public string $fileName,
    ) {}

    /** The poster within `$maxBytes`, or null when the bytes are no image or cannot be made to fit. */
    public static function fit(CoverImage $image, int $maxBytes): ?self
    {
        $size = @getimagesizefromstring($image->body);
        if ($size === false || !isset(self::TYPES[$size[2]])) {
            return null;
        }
        if (strlen($image->body) <= $maxBytes) {
            [$extension, $type] = self::TYPES[$size[2]];

            return new self($image->body, $type, 'poster.' . $extension);
        }
        if ($size[0] * $size[1] > self::SHRINK_MAX_PIXELS) {
            return null;
        }
        $shrunk = self::shrink($image->body, $size[0], $maxBytes);

        return $shrunk === null ? null : new self($shrunk, 'image/jpeg', 'poster.jpg');
    }

    /** The poster written as a JPEG at the widest width in {@see SHRINK_WIDTHS} that fits, or null. */
    private static function shrink(string $bytes, int $width, int $maxBytes): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }
        $height = imagesy($source);
        foreach (self::SHRINK_WIDTHS as $target) {
            $target = max(1, min($target, $width));
            $scaled = imagecreatetruecolor($target, max(1, (int) round($height * $target / max(1, $width))));
            if ($scaled === false) {
                return null;
            }
            imagefill($scaled, 0, 0, (int) imagecolorallocate($scaled, 255, 255, 255));
            imagecopyresampled($scaled, $source, 0, 0, 0, 0, imagesx($scaled), imagesy($scaled), $width, $height);
            $stream = fopen('php://memory', 'w+b');
            if ($stream === false) {
                return null;
            }
            imagejpeg($scaled, $stream, self::SHRINK_QUALITY);
            rewind($stream);
            $written = (string) stream_get_contents($stream);
            fclose($stream);
            if ($written !== '' && strlen($written) <= $maxBytes) {
                return $written;
            }
        }

        return null;
    }
}
