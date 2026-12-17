<?php

declare(strict_types=1);

namespace App\MediaProcessing\MusicTags;

/**
 * The change a music tag task makes to a file's tags, in the names the file's format stores.
 *
 * Every field named in `$set` or `$remove` is taken out first, matched without case, and then each
 * field of `$set` is written once, so a file that held a name twice holds it once afterwards. A
 * cover takes the place of every picture a player shows as the cover, which
 * {@see EmbeddedPicture::isCover()} names, and the other pictures, such as a back cover, stay.
 * Every other field and picture of the file stays as it was, byte for byte.
 */
final readonly class MusicTagEdit
{
    /**
     * @param array<string, string> $set Field names and the values they take.
     * @param list<string> $remove Field names taken out with nothing in their place.
     */
    public function __construct(
        public array $set = [],
        public array $remove = [],
        public ?EmbeddedPicture $cover = null,
    ) {}

    /** Whether a field of this name is taken out, matched without case. */
    public function drops(string $name): bool
    {
        foreach ([...array_keys($this->set), ...$this->remove] as $dropped) {
            if (strcasecmp((string) $dropped, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /** Whether a picture is taken out, which a cover does to every picture shown as the cover. */
    public function dropsPicture(EmbeddedPicture $picture): bool
    {
        return $this->cover !== null && $picture->isCover();
    }
}
