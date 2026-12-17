<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * What a music file's tags hold that the music tag tasks ask about: its free-form text fields and
 * its pictures. A field's name is the one the format stores, which is the Vorbis comment name in a
 * FLAC or Ogg file, the description of an ID3v2 TXXX frame, the name of an MP4 free-form item, and
 * the key of an APEv2 item, and {@see has()} matches it without case, as players do.
 */
final readonly class MusicTagContents
{
    /**
     * @param MusicTagFormat $format The container the tags were read from.
     * @param list<array{0: string, 1: string}> $fields Each field's name and value, in file order.
     * @param list<EmbeddedPicture> $pictures
     */
    public function __construct(
        public MusicTagFormat $format,
        public array $fields = [],
        public array $pictures = [],
    ) {}

    /** Whether a field of this name is there, matched without case. */
    public function has(string $name): bool
    {
        return $this->value($name) !== null;
    }

    /** The first value of a field of this name, matched without case, or null. */
    public function value(string $name): ?string
    {
        foreach ($this->fields as [$field, $value]) {
            if (strcasecmp($field, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** @return list<EmbeddedPicture> The pictures a player shows as the cover. */
    public function covers(): array
    {
        return array_values(array_filter($this->pictures, static fn(EmbeddedPicture $picture): bool => $picture->isCover()));
    }
}
