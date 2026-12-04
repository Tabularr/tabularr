<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

class TitleMetadata
{
    public function __construct(
        private readonly string  $titlePath,
        private readonly string  $title,
        private readonly ?int    $releaseYear,
        private readonly ?int    $tvdbId,
        private readonly ?int    $tmdbId,
        private readonly ?string $kind = null,
        private readonly ?string $artist = null,
    ) {}

    public function getTitlePath(): string
    {
        return $this->titlePath;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getReleaseYear(): ?int
    {
        return $this->releaseYear;
    }

    public function getTvdbId(): ?int
    {
        return $this->tvdbId;
    }

    public function getTmdbId(): ?int
    {
        return $this->tmdbId;
    }

    /**
     * The canonical media kind, `movie`, `series` or `album`, or null when unknown. It comes
     * from the owning library path's media type through
     * {@see \App\Config\Model\MediaKind::titleKind()}.
     */
    public function getKind(): ?string
    {
        return $this->kind;
    }

    /**
     * The album artist derived at scan time from the parent artist folder of a depth-2 music
     * library. It is a fallback, because the merge layer owns the canonical
     * `media_titles.artist` and tags, Lidarr and Plex win by precedence. It is null for a
     * non-music title.
     */
    public function getArtist(): ?string
    {
        return $this->artist;
    }
}
