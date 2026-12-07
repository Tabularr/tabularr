<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Servarr\Models\ServarrContext;

/**
 * Fetches track records from Lidarr, per album or (when it pays) per artist in one call.
 *
 * Each track carries the string `trackNumber`, `absoluteTrackNumber`, the disc's
 * `mediumNumber`, `duration` in milliseconds, `explicit`, the MusicBrainz track GUID
 * `foreignTrackId`, the MusicBrainz recording GUID `foreignRecordingId`, `trackFileId`,
 * `hasFile` and `albumId`. See docs/MEDIA_MANAGERS.md "API versions".
 *
 * The endpoints are GET /track?albumId={id} and GET /track?artistId={id}.
 */
class LidarrTrackClient extends AbstractServarrClient
{
    /** @var array<string, array<int, array<string, mixed>>> keyed by baseUrl and albumId */
    private array $cache = [];

    /**
     * Returns all tracks for the given Lidarr album ID, keyed by track ID.
     *
     * @return array<int, array<string, mixed>>
     * @phpstan-impure
     */
    public function getTracks(ServarrContext $context, int $albumId): array
    {
        $cacheKey = $this->cacheKey($context, $albumId);
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $url = $context->getApiPrefix() . '/track?albumId=' . $albumId;
        $tracks = $this->getJsonList($context, $url, 'Error fetching tracks for album ID ' . $albumId);
        if ($tracks === null) {
            return [];
        }

        $result = $this->indexById($tracks);
        unset($tracks);

        $this->cache[$cacheKey] = $result;
        return $result;
    }

    /**
     * The per-album fetches of {@see getTracks()} for many albums at once, with several
     * requests in flight.
     *
     * It is the other half of the caller's decision between the bulk and the per-album fetch.
     * When the artist-wide pull is declined, because there are too few albums to pay for it
     * or a discography so large the single response is 62 MB, what remains is N small round
     * trips whose cost is latency and which have no reason to be serialized. The requests,
     * the responses and the cache are the same, and only the waiting overlaps.
     *
     * A failed album is left uncached. Seeding it empty is indistinguishable from a genuinely
     * trackless album and suppresses the retry. Absent, the caller's {@see getTracks()} makes
     * its ordinary single request, logs and counts its own failure, and the title's freshness
     * stamp is withheld, so the worst case of this optimization is the behavior without it.
     *
     * @param list<int> $albumIds
     * @return int How many albums the batch seeded. An already-cached album is not refetched.
     */
    public function warmAlbumCache(ServarrContext $context, array $albumIds): int
    {
        /** @var array<int, string> $urls keyed by album id, and getConcurrent() preserves keys */
        $urls = [];
        foreach ($albumIds as $albumId) {
            if ($albumId < 1 || isset($this->cache[$this->cacheKey($context, $albumId)]) || isset($urls[$albumId])) {
                continue;
            }
            $urls[$albumId] = $context->getApiPrefix() . '/track?albumId=' . $albumId;
        }

        if ($urls === []) {
            return 0;
        }

        $responses = $this->getJsonArrayBatch(
            $context,
            $urls,
            'Error prefetching tracks for album ID',
            // Speculative, because the per-album retry below is what counts and counting
            // twice withholds a stamp for a title whose tracks arrived.
            trackFailures: false,
            lists: true,
        );

        $seeded = 0;
        foreach ($responses as $albumId => $tracks) {
            if ($tracks === null) {
                continue;
            }
            $this->cache[$this->cacheKey($context, $albumId)] = $this->indexById($tracks);
            $seeded++;
        }

        return $seeded;
    }

    /**
     * Lidarr's track list, keyed by track ID; entries without one are dropped rather than
     * given a synthetic key, since every downstream read addresses them by that ID.
     *
     * @param array<mixed> $tracks
     * @return array<int, array<string, mixed>>
     */
    private function indexById(array $tracks): array
    {
        $result = [];
        foreach ($tracks as $track) {
            if (!is_array($track) || !isset($track['id'])) {
                continue;
            }
            /** @var array{id: int} $track */
            $result[(int) $track['id']] = $track;
        }

        return $result;
    }

    /**
     * Fetches every track of an artist in one request and files it into the per-album cache,
     * so the caller's subsequent {@see getTracks()} calls for `$albumIds` are all hits.
     *
     * This is the bulk half of the caller's threshold; see
     * {@see \App\Connections\Servarr\Services\ServarrSyncService}. The endpoint returns the artist's whole
     * known discography rather than what is on disk, so it wins for an ordinary artist, where
     * 110 tracks in 50 KB in 0.2 s replace 11 round trips, and loses badly for a classical
     * composer, where J. S. Bach is 124,000 tracks in 62 MB in 62 s. The caller decides, and
     * this method reports whether the fetch succeeded.
     *
     * `$albumIds`, the albums the caller will ask for, are seeded empty when the response
     * carries no track for them, so a genuinely trackless album does not fall back to a
     * redundant per-album request. Albums outside that list are cached, which is free and
     * correct, and never seeded.
     *
     * @param list<int> $albumIds
     * @return bool Whether the artist-wide fetch succeeded; false leaves the cache untouched.
     */
    public function warmArtistCache(ServarrContext $context, int $artistId, array $albumIds): bool
    {
        $url = $context->getApiPrefix() . '/track?artistId=' . $artistId;
        $tracks = $this->getJsonList($context, $url, 'Error fetching tracks for artist ID ' . $artistId);
        if ($tracks === null) {
            return false;
        }

        /** @var array<int, array<int, array<string, mixed>>> $byAlbum */
        $byAlbum = [];
        foreach ($tracks as $track) {
            if (!is_array($track) || !isset($track['id'])) {
                continue;
            }
            /** @var array{id: int, albumId?: int} $track */
            $albumId = (int) ($track['albumId'] ?? 0);
            if ($albumId < 1) {
                continue;
            }
            $byAlbum[$albumId][(int) $track['id']] = $track;
        }
        unset($tracks);

        foreach ($byAlbum as $albumId => $albumTracks) {
            $this->cache[$this->cacheKey($context, $albumId)] = $albumTracks;
        }
        foreach ($albumIds as $albumId) {
            $this->cache[$this->cacheKey($context, $albumId)] ??= [];
        }

        return true;
    }

    public function invalidate(ServarrContext $context, int $albumId): void
    {
        unset($this->cache[$this->cacheKey($context, $albumId)]);
    }

    /**
     * Empties the cache wholesale. The artist walk visits each artist once and never re-reads
     * an earlier artist's tracks, so it calls this between artists. A {@see warmArtistCache()}
     * pull files albums the caller never asked about, and per-album invalidation leaves those
     * to accumulate across a 3,000-artist run.
     */
    public function clear(): void
    {
        $this->cache = [];
    }

    private function cacheKey(ServarrContext $context, int $albumId): string
    {
        return $context->getBaseUrl() . '_' . $albumId;
    }
}
