<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * What {@see AlbumTrackNumbers} knows about one song of an album: its tag's disc and track,
 * the number its file name starts with, and the disc and track each media server listing the
 * file gives it. A server that lists the file without a track number contributes null.
 */
final readonly class AlbumTrackFile
{
    /**
     * @param list<array{disc: int, track: int}|null> $serverPositions one per server connection
     *        that lists the file
     */
    public function __construct(
        public int                  $fileId,
        public int                  $tagDisc,
        public ?int                 $tagTrack,
        public ?TrackFileNameNumber $name,
        public array                $serverPositions,
    ) {}

    /** @return array{disc: int, track: int}|null */
    public function tagPosition(): ?array
    {
        return $this->tagTrack === null ? null : ['disc' => $this->tagDisc, 'track' => $this->tagTrack];
    }

    /**
     * The position the file name states. A name that states only the track keeps the tag's
     * disc.
     *
     * @return array{disc: int, track: int}|null
     */
    public function namePosition(): ?array
    {
        return $this->name === null ? null : ['disc' => $this->name->disc ?? $this->tagDisc, 'track' => $this->name->track];
    }

    /** Whether at least one server lists the file and every one of them gives the name's position. */
    public function serversAgreeWithName(): bool
    {
        $name = $this->namePosition();
        if ($name === null || $this->serverPositions === []) {
            return false;
        }
        foreach ($this->serverPositions as $position) {
            if ($position !== $name) {
                return false;
            }
        }

        return true;
    }
}
