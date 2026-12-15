<?php

declare(strict_types=1);

namespace App\ImageCache;

use App\Config\SettingsRegistry;

/**
 * The room the artwork cache has for posters saved ahead of the pages, as
 * {@see ArtworkCacheStore::saveAheadRoom()} counted it, and the images that may be dropped to make
 * room for the poster of one of the newest titles.
 *
 * It counts on from that one listing of the folder, because a listing of 27,000 images takes about
 * a second. An image is looked at once more before it is dropped, so one that a page showed since
 * the listing stays.
 */
final class SaveAheadRoom
{
    /** How many images were dropped to make room. */
    private int $dropped = 0;

    /** The place in the list of the next image to drop. */
    private int $next = 0;

    /**
     * @param int $free The bytes that may still be stored before the cache is as large as a trim leaves it, below 0 for a larger cache.
     * @param list<array{path: string, looked: int, size: int}> $droppable The images that may be dropped, the first one first.
     */
    public function __construct(private int $free, private readonly array $droppable) {}

    /** Whether a poster may be stored without dropping an image. */
    public function isFree(): bool
    {
        return self::isEnough($this->free);
    }

    /** Whether so many bytes below the size a trim leaves count as free room. */
    public static function isEnough(int $bytes): bool
    {
        return $bytes >= SettingsRegistry::SAVE_POSTERS_FREE_ROOM_BYTES;
    }

    /** Whether a poster of one of the newest titles may be stored, also by dropping images for it. */
    public function canBeMade(): bool
    {
        return $this->isFree() || isset($this->droppable[$this->next]);
    }

    public function dropped(): int
    {
        return $this->dropped;
    }

    /** Counts a poster that was stored in free room. */
    public function take(int $bytes): void
    {
        $this->free -= $bytes;
    }

    /**
     * Counts a poster of one of the newest titles that was stored, and drops as many images as it
     * needs. A cache that was larger than a trim leaves it already, because pages stored images
     * beside this, gives up the size of the poster and no more, so it never grows by one.
     */
    public function takeAndMakeRoom(int $bytes): void
    {
        $this->free -= $bytes;
        $needed = min($bytes, -$this->free);
        while ($needed > 0 && isset($this->droppable[$this->next])) {
            $image = $this->droppable[$this->next++];
            clearstatcache(true, $image['path']);
            $looked = @fileatime($image['path']);
            if ($looked !== false && $looked !== $image['looked']) {
                continue;
            }
            // A trim that runs at the same time may have dropped the image first, and its room is
            // free either way.
            $removed = $looked !== false && @unlink($image['path']);
            if ($removed || !file_exists($image['path'])) {
                $this->dropped += $removed ? 1 : 0;
                $this->free += $image['size'];
                $needed -= $image['size'];
            }
        }
    }
}
