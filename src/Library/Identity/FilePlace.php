<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * Where a file is in the library now: its title, and what of the title it holds. A library scan reads
 * it from the file's path, Sonarr, a person, or a song's tags can say it instead, and
 * {@see MediaIdentityRepository::lineOf()} gives the file its line from it. See docs/MEDIA_IDENTITY.md
 * "A line per file".
 */
final readonly class FilePlace
{
    /**
     * @param list<int> $entryIds The episodes or tracks the file holds, in its order.
     * @param int $part The part of the film or of the episodes the file is, 1 for a whole one.
     * @param string|null $extraKey The key of the film extra a video is, or null.
     * @param bool $identified False for a video or audio file whose place names only its title, as a
     *        song before its tags are read, so it goes on with no other file's line.
     * @param bool $isSideFile Whether the file is a subtitle, an NFO file, a poster, or another file
     *        beside a video, which has a line of the kind `companion`.
     * @param int|null $videoLineId The line of the video a side file's name belongs to, or null.
     * @param int|null $titleExtraId The film extra a side file's name gives where it belongs to no one
     *        video, or null.
     */
    private function __construct(
        public int $titleId,
        public array $entryIds = [],
        public int $part = 1,
        public ?string $extraKey = null,
        public bool $identified = true,
        public bool $isSideFile = false,
        public ?int $videoLineId = null,
        public ?int $titleExtraId = null,
    ) {}

    /** The place of a video of a film, a version or a part of it. */
    public static function film(int $titleId, int $part = 1): self
    {
        return new self($titleId, part: $part);
    }

    /**
     * The place of a video or audio file of these episodes or tracks.
     *
     * @param non-empty-list<int> $entryIds
     */
    public static function entries(int $titleId, array $entryIds, int $part = 1): self
    {
        return new self($titleId, $entryIds, $part);
    }

    /** The place of a video that is an extra of a film, such as a trailer. */
    public static function extra(int $titleId, string $extraKey): self
    {
        return new self($titleId, extraKey: $extraKey);
    }

    /** The place of a video or audio file that nothing identified yet, such as a song before its tags are read. */
    public static function unidentified(int $titleId, int $part = 1): self
    {
        return new self($titleId, part: $part, identified: false);
    }

    /** The place of a side file whose name belongs to the video of line `$videoLineId`. */
    public static function besideVideo(int $titleId, int $videoLineId): self
    {
        return new self($titleId, isSideFile: true, videoLineId: $videoLineId);
    }

    /**
     * The place of a side file whose name belongs to no one video: the episodes, the part, or the film
     * extra its name gives, or the title as a whole.
     *
     * @param list<int> $entryIds
     */
    public static function sideFile(int $titleId, array $entryIds = [], int $part = 1, ?int $titleExtraId = null): self
    {
        return new self($titleId, $entryIds, $part, isSideFile: true, titleExtraId: $titleExtraId);
    }
}
