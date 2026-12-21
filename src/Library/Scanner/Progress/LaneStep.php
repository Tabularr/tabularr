<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\ValueObjects\ScanWorkload;
use App\MediaManager\MediaManagerReadPace;
use Override;

/**
 * A step that reads a connection and can run as a lane of the scan's concurrent group: a media
 * manager or a media server. Its own time is the music albums it walks after media info, because
 * its first pass runs beside media info and adds no time while media info is the long pole. A
 * forced pass, as Scan & Update and a deep scan run, reads every title or file in scope beside
 * media info, which sets how long wave 1 lasts.
 *
 * A lane that holds work for wave 2 names its first pass by what it leaves, see
 * {@see heldPassName()}, and each album it holds costs its type's measured time in wave 2.
 */
abstract class LaneStep extends ScanStep
{
    /** The pace the connection measured on its last pass, which prices the new albums, or null. */
    private ?MediaManagerReadPace $pace = null;

    #[Override]
    public function readAt(MediaManagerReadPace $pace): void
    {
        $this->pace = $pace;
    }

    /**
     * The new albums the walk found, each at the pace the connection measured on its last pass
     * when it has one: each new artist folder, each new album, and the artist list once, which a
     * pace that never read the list prices at the type's constant. Without a pace each album
     * costs its type's held-album time.
     */
    #[Override]
    protected function estimateFrom(ScanWorkload $whole): float
    {
        if ($this->pace !== null) {
            return $this->pace->seconds(
                $whole->newMusicArtists,
                $whole->newMusicTitles,
                $whole->newMusicTitles > 0,
                $this->phase->scanWeights()->owedArtistListMicroseconds,
            );
        }

        return self::seconds($whole->newMusicTitles * $this->phase->scanWeights()->heldAlbumMicroseconds);
    }

    #[Override]
    protected function firstPassSecondsFrom(ScanWorkload $whole): ?float
    {
        return $this->host()->plan()->forces($this->phase) ? $this->forcedFirstPassSeconds($whole) : null;
    }

    /** The seconds the forced first pass takes over every title or file in scope. */
    abstract protected function forcedFirstPassSeconds(ScanWorkload $whole): float;

    #[Override]
    public function heldPassName(): string
    {
        return $this->phase->syncsMusicAlbums() ? 'all but the held albums' : $this->unheldPassName();
    }

    /** The name of the held first pass of a lane that holds no albums. */
    abstract protected function unheldPassName(): string;

    #[Override]
    public function heldAlbumMicroseconds(): int
    {
        return $this->phase->scanWeights()->heldAlbumMicroseconds;
    }

    #[Override]
    public function answersBeforeProviders(): bool
    {
        return true;
    }
}
