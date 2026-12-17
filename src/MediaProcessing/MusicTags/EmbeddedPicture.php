<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * A picture inside a music file's tags, with the picture type the ID3v2 and FLAC formats share,
 * where 3 is the front cover and 0 is a picture of no stated kind. An MP4 file states no type, so
 * each of its pictures reads as a front cover.
 */
final readonly class EmbeddedPicture
{
    public const int TYPE_OTHER = 0;

    public const int TYPE_FRONT_COVER = 3;

    public function __construct(
        public int $type,
        public string $mime,
        public string $bytes,
        public string $description = '',
    ) {}

    /**
     * Whether a player shows this picture as the album's cover: a front cover, or a picture of no
     * stated kind, which is the kind many taggers write for the cover.
     */
    public function isCover(): bool
    {
        return $this->type === self::TYPE_FRONT_COVER || $this->type === self::TYPE_OTHER;
    }

    /** The MIME type of a JPEG or PNG picture from its first bytes, or null for any other. */
    public static function mimeOf(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            default => null,
        };
    }
}
