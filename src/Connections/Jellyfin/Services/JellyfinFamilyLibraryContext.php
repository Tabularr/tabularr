<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Services;

/**
 * The library a Jellyfin family walk step is working in, passed beside the
 * {@see \App\MediaServer\Sync\MediaServerSyncRun} through the
 * {@see JellyfinFamilySyncService} walk helpers. It carries the filters that narrow a walk to
 * part of the library, so they reach the paged fetch through grain-specific closures that
 * take no walk-strategy argument.
 *
 * The counterpart to {@see \App\Connections\Plex\Services\PlexSectionContext}. `libraryId` is TEXT,
 * because Jellyfin's ids are 32 hex characters and Emby's are numeric strings.
 */
final readonly class JellyfinFamilyLibraryContext
{
    /**
     * @param string $libraryType the server's own `CollectionType`: `movies`, `tvshows` or `music`
     * @param string $libraryName the library's display name, for the progress line only
     * @param string|null $minDateLastSaved ISO-8601 UTC bound sent as `MinDateLastSaved`, or
     *        null for a full walk. Null is safe in every direction, because an unfiltered
     *        walk fetches too much rather than too little.
     * @param string|null $userId the full-access user context that makes child counts
     *        visible on `/Items`
     * @param list<string> $albumArtistIds album-artist ids a music listing is scoped to, or []
     *        for the whole library. It narrows by whose an item is rather than by when it was
     *        saved, so a first scan with no watermark can still fetch only the artist folders
     *        it walked. [] is the only value safe by construction, because a wrong id fetches
     *        too little, so the caller proves coverage before accepting the result.
     * @param bool $readsOnPastMoves true for the second walk of a library whose listing moved,
     *        which reads each listing on to its end when it moves again rather than stopping, so
     *        every item it reaches is read; see {@see \App\MediaServer\Sync\MediaServerSatelliteWriter::eachPage()}
     * @param string|null $parentId the server item a listing is read under, such as one album, or
     *        null for the whole library. A file read under it still belongs to `$libraryId`.
     */
    public function __construct(
        public string  $libraryId,
        public string  $libraryType,
        public string  $libraryName = '',
        public ?string $minDateLastSaved = null,
        public ?string $userId = null,
        public array   $albumArtistIds = [],
        public bool    $readsOnPastMoves = false,
        public ?string $parentId = null,
    ) {}

    /** The same context with a different `MinDateLastSaved` bound, or none. */
    public function withMinDateLastSaved(?string $minDateLastSaved): self
    {
        return new self($this->libraryId, $this->libraryType, $this->libraryName, $minDateLastSaved, $this->userId, $this->albumArtistIds, $this->readsOnPastMoves, $this->parentId);
    }

    /**
     * The same context scoped to a set of album artists.
     *
     * @param list<string> $albumArtistIds
     */
    public function withAlbumArtistIds(array $albumArtistIds): self
    {
        return new self($this->libraryId, $this->libraryType, $this->libraryName, $this->minDateLastSaved, $this->userId, $albumArtistIds, $this->readsOnPastMoves, $this->parentId);
    }

    /** The same context for the second walk of a library, which reads on past a listing's move. */
    public function readingOnPastMoves(): self
    {
        return new self($this->libraryId, $this->libraryType, $this->libraryName, $this->minDateLastSaved, $this->userId, $this->albumArtistIds, true, $this->parentId);
    }

    /** The same library read under one of its items, such as an album, with no other filter. */
    public function withParentId(string $parentId): self
    {
        return new self($this->libraryId, $this->libraryType, $this->libraryName, null, $this->userId, [], $this->readsOnPastMoves, $parentId);
    }

    /**
     * Whether this pass fetches a subset of its library, by either filter.
     *
     * It is the one question every decision about claiming the library is fully seen asks,
     * whether that is sweeping it, stamping `last_walked_at` or reconciling an item total.
     * Two separate `!== null` checks at each of those sites is how one of them gets missed.
     */
    public function isFiltered(): bool
    {
        return $this->minDateLastSaved !== null || $this->albumArtistIds !== [] || $this->parentId !== null;
    }
}
