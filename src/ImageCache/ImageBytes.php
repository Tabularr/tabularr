<?php

declare(strict_types=1);

namespace App\ImageCache;

/** Identifies an artwork image from its bytes, independently of its HTTP content type. */
final readonly class ImageBytes
{
    private function __construct(public ?string $extension, public string $format, public int $width, public int $height) {}

    /** Reads the format and dimensions, accepting only JPEG and PNG for export. */
    public static function inspect(string $bytes): self
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false) {
            return new self(null, 'Unrecognized image', 0, 0);
        }
        $type = $size[2];
        return new self(
            match ($type) {
                IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', default => null,
            },
            match ($type) {
                IMAGETYPE_JPEG => 'JPEG', IMAGETYPE_PNG => 'PNG', IMAGETYPE_WEBP => 'WebP', IMAGETYPE_GIF => 'GIF', default => image_type_to_mime_type($type),
            },
            $size[0],
            $size[1],
        );
    }
}
