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

    /**
     * The most bytes the edit can add to a file, which the free space check keeps room for beside
     * the file's own size: the cover a third larger again, because Ogg and Opus keep a picture as
     * Base64, each field twice over, because ID3v2.3 writes text as UTF-16, with room for each
     * format's frame header, and 64 KB for the headers and the end of a tag the edit grows.
     */
    public function mostBytesAdded(): int
    {
        $added = 65_536;
        foreach ($this->set as $name => $value) {
            $added += 2 * (strlen((string) $name) + strlen($value)) + 64;
        }
        if ($this->cover !== null) {
            $added += intdiv(4 * strlen($this->cover->bytes) + 2, 3) + 2 * (strlen($this->cover->mime) + strlen($this->cover->description)) + 1_024;
        }

        return $added;
    }

    /** Whether a picture is taken out, which a cover does to every picture shown as the cover. */
    public function dropsPicture(EmbeddedPicture $picture): bool
    {
        return $this->cover !== null && $picture->isCover();
    }
}
