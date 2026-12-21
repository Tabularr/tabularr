<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Utils\CountFormatter;

/**
 * Times one connection's Lidarr pass while it walks artists, so {@see MediaManagerReadPaces}
 * keeps that connection's pace for the next scan's bar.
 *
 * The pass takes a {@see mark()} before the album reads, the tracks of each album, and before the
 * download of the artist list, and reports each when it ends through {@see albumsRead()} and
 * {@see artistListRead()}. Every other second of the pass is the artists' part: reading each
 * artist, its albums, and its track files, and writing what they hold. A pass that walked no
 * artist measures nothing.
 */
class MediaManagerPassTiming
{
    private readonly float $startedAt;

    private float $albumSeconds = 0.0;

    private float $listSeconds = 0.0;

    private bool $readTheList = false;

    private int $artists = 0;

    private int $albums = 0;

    /** @param \Closure(): float $now The reading of a monotonic clock, in seconds. */
    public function __construct(private readonly \Closure $now)
    {
        $this->startedAt = ($now)();
    }

    /** The clock's reading, which a later report of the part that starts here passes back. */
    public function mark(): float
    {
        return ($this->now)();
    }

    /** Counts the time since `$since` as the reads of `$count` albums' tracks. */
    public function albumsRead(int $count, float $since): void
    {
        $this->albumSeconds += max(0.0, ($this->now)() - $since);
        $this->albums += max(0, $count);
    }

    /** Counts the time since `$since` as the download of the artist list. */
    public function artistListRead(float $since): void
    {
        $this->listSeconds += max(0.0, ($this->now)() - $since);
        $this->readTheList = true;
    }

    /** Counts one artist the pass walked. */
    public function artistWalked(): void
    {
        $this->artists++;
    }

    /**
     * The pace this pass measured, or null when it walked no artist. A pass that wrote no album
     * keeps `$albumMicroseconds` 0, and {@see MediaManagerReadPaces::record()} keeps the stored
     * part instead, as it does for a list this pass did not read.
     */
    public function pace(): ?MediaManagerReadPace
    {
        if ($this->artists === 0) {
            return null;
        }
        $total = ($this->now)() - $this->startedAt;
        $artistSeconds = max(0.0, $total - $this->albumSeconds - $this->listSeconds);

        return new MediaManagerReadPace(
            (int) round($artistSeconds / $this->artists * 1_000_000),
            $this->albums > 0 ? (int) round($this->albumSeconds / $this->albums * 1_000_000) : 0,
            $this->readTheList ? (int) round($this->listSeconds * 1_000_000) : 0,
        );
    }

    /** The artists and albums the pass walked, for its log line. */
    public function counts(): string
    {
        return CountFormatter::withNoun($this->artists, 'artist', 'artists') . ', ' . CountFormatter::withNoun($this->albums, 'album', 'albums') . ($this->readTheList ? ', and the artist list' : '');
    }
}
