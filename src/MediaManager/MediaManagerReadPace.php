<?php

declare(strict_types=1);

namespace App\MediaManager;

/**
 * How fast one Lidarr connection answered its last pass that walked artists, which a scan's bar
 * prices that connection's next owed reads by. See docs/LIBRARY_SCAN_CONTRACT.md "The progress
 * bar spends time".
 *
 * A pass reads each artist it walks, the artist itself, its albums, and its track files, and then
 * the tracks of each album it writes, so the pace has a part for each artist and a part for each
 * album. The artist list is the third part, which a pass reads once when an album it owes has no
 * stored artist, and `$artistListMicroseconds` is 0 while no pass of the connection read it.
 */
final readonly class MediaManagerReadPace
{
    public function __construct(
        public int $artistMicroseconds,
        public int $albumMicroseconds,
        public int $artistListMicroseconds,
    ) {}

    /**
     * Seconds a pass of `$artists` artists and `$albums` albums takes at this pace, with the
     * artist list when `$readsTheList` says the pass reads it. A list no pass of the connection
     * has read yet is priced at `$unmeasuredListMicroseconds`, the type's constant.
     */
    public function seconds(int $artists, int $albums, bool $readsTheList, int $unmeasuredListMicroseconds): float
    {
        $list = !$readsTheList ? 0 : ($this->artistListMicroseconds > 0 ? $this->artistListMicroseconds : $unmeasuredListMicroseconds);

        return (max(0, $artists) * $this->artistMicroseconds + max(0, $albums) * $this->albumMicroseconds + $list) / 1_000_000;
    }

    /**
     * The slower of this pace and `$other` in each part, which prices a type with more than one
     * connection by the slowest of them, because the pass reads each connection in turn and the
     * bar must not run ahead of the slow one.
     */
    public function slowerOf(self $other): self
    {
        return new self(
            max($this->artistMicroseconds, $other->artistMicroseconds),
            max($this->albumMicroseconds, $other->albumMicroseconds),
            max($this->artistListMicroseconds, $other->artistListMicroseconds),
        );
    }
}
