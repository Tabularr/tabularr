<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/** What the NFO files of an album's artists say, in the order the album credits them. */
final readonly class AlbumArtistTexts
{
    /**
     * @param ArtistText|null $artist the first artist the album's title names whose file says anything
     * @param list<ArtistText> $others the other artists of the album whose files do
     * @param bool $several whether the album is credited to several artists
     */
    public function __construct(
        public ?ArtistText $artist = null,
        public array $others = [],
        public bool $several = false,
    ) {}

    /** @return list<ArtistText> */
    public function all(): array
    {
        return [...($this->artist === null ? [] : [$this->artist]), ...$this->others];
    }
}
