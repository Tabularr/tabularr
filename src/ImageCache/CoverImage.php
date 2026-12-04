<?php

declare(strict_types=1);

namespace App\ImageCache;

/**
 * Immutable value object carrying a fetched cover image: the raw binary body and its media
 * type. {@see fromFetchedBytes()} takes the type from the bytes, and an unchanged answer
 * carries none.
 */
final readonly class CoverImage
{
    /** The raster formats a fetched answer may be, by their PHP image type. */
    private const array RASTER_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP, IMAGETYPE_AVIF];

    /**
     * @param ImageValidator|null $validator What the source said the image was, where it said.
     * @param bool $unchanged Whether the source answered that the held image is still the one, and sent no bytes.
     */
    public function __construct(
        public string $body,
        public string $contentType,
        public ?ImageValidator $validator = null,
        public bool $unchanged = false,
    ) {}

    /** A source's answer that the image a caller holds is still its image. */
    public static function unchanged(ImageValidator $validator): self
    {
        return new self('', '', $validator, true);
    }

    /**
     * The image a fetched answer holds, typed by its bytes, or null when the bytes are no raster image.
     *
     * The bytes decide, because the app serves the answer from its own origin and a
     * Content-Type the remote server wrote, or left out, says nothing about what it sent.
     */
    public static function fromFetchedBytes(string $body, ?ImageValidator $validator = null): ?self
    {
        if ($body === '') {
            return null;
        }

        $size = @getimagesizefromstring($body);
        if ($size === false || !in_array($size[2], self::RASTER_TYPES, true)) {
            return null;
        }

        return new self($body, image_type_to_mime_type($size[2]), $validator);
    }
}
