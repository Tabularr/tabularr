<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleNames;
use App\Connections\Servarr\Models\SonarrSeriesFields;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Library\Models\ArtworkFlags;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MetadataProvider\Models\TvdbId;

/**
 * Maps a Sonarr series or a Radarr movie to the fields Tabularr compares with a title and to the
 * title's media manager row, for the adapters whose items are titles.
 *
 * @phpstan-import-type MediaManagerTitleData from MediaManagerTitleRepository
 *
 * @phpstan-type ServarrApiItem = array{
 *     id?: int,
 *     tags?: array<int, int>,
 *     genres?: array<int, string>,
 *     title?: string,
 *     releaseDate?: string,
 *     inCinemas?: string,
 *     collection?: array{title?: string, tmdbId?: int}|list<string>,
 *     firstAired?: string,
 *     year?: int,
 *     originalLanguage?: array{name?: string},
 *     status?: string,
 *     runtime?: int,
 *     tvdbId?: int,
 *     tmdbId?: int,
 *     imdbId?: string,
 *     tvMazeId?: int,
 *     titleSlug?: string,
 *     certification?: string,
 *     studio?: string,
 *     network?: string,
 *     overview?: string,
 *     monitored?: bool,
 *     added?: string,
 *     qualityProfileId?: int,
 *     seasons?: array<int, array{seasonNumber?: int, monitored?: bool}>,
 *     ratings?: array<string, mixed>,
 *     images?: list<array{coverType?: mixed}>
 * }
 *
 * @phpstan-type MappedTitleData = array{
 *     connection_id: int|null,
 *     remote_id: int|null,
 *     tags: array<int, int>,
 *     title: string|null,
 *     release_date: string|null,
 *     release_year: int|null,
 *     original_language: string,
 *     status: string|null,
 *     duration: float|null,
 *     tvdb_id: int|null,
 *     tmdb_id: int|null,
 *     imdb_id: string|null,
 *     tvmaze_id: int|null,
 *     slug: string|null,
 *     certification: string|null,
 *     genres: array<int, string>
 * }
 */
final class ServarrItemMapper
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ServarrQualityProfileClient $servarrQualityProfileClient,
    ) {}

    /**
     * Maps a raw Sonarr or Radarr API item array to the shared diff shape and the
     * source-satellite mapping. Canonical materialization happens in the merge service.
     *
     * @param ServarrApiItem $apiItem
     * @return MappedTitleData
     */
    public function mapApiItemToTitleData(ServarrContext $context, array $apiItem): array
    {
        $tagIds = [];
        foreach ((array) ($apiItem['tags'] ?? []) as $tagId) {
            $id = (int) $tagId;
            if ($id > 0) {
                $tagIds[] = $id;
            }
        }
        $tagIds = array_values(array_unique($tagIds));
        sort($tagIds);

        $genres = [];
        foreach ((array) ($apiItem['genres'] ?? []) as $genre) {
            $name = trim((string) $genre);
            if ($name !== '') {
                $genres[] = $name;
            }
        }
        $genres = array_values(array_unique($genres));
        sort($genres, SORT_NATURAL | SORT_FLAG_CASE);

        $releaseDate = self::dateOf($apiItem, $context->getReleaseDateField());

        return [
            'connection_id'     => $context->getDbId(),
            'remote_id'         => isset($apiItem['id']) ? (int) $apiItem['id'] : null,
            'tags'              => $tagIds,
            'title'             => ($apiItem['title'] ?? '') !== '' ? (string) $apiItem['title'] : null,
            'release_date'      => $releaseDate,
            'release_year'      => isset($apiItem['year']) && (int) $apiItem['year'] > 0 ? (int) $apiItem['year'] : null,
            'original_language' => (string) (($apiItem['originalLanguage'] ?? [])['name'] ?? ''),
            'status'            => ($apiItem['status'] ?? '') !== '' ? (string) $apiItem['status'] : null,
            'duration'          => Cast::toInt($apiItem['runtime'] ?? null) > 0 ? Cast::toFloat($apiItem['runtime'] ?? null) * 60.0 : null,
            // A Sonarr that serves another source's data answers stand-ins TheTVDB never issued.
            'tvdb_id'           => TvdbId::of($apiItem['tvdbId'] ?? null),
            'tmdb_id'           => isset($apiItem['tmdbId']) && (int) $apiItem['tmdbId'] > 0 ? (int) $apiItem['tmdbId'] : null,
            'imdb_id'           => ($apiItem['imdbId'] ?? '') !== '' ? (string) $apiItem['imdbId'] : null,
            // Sonarr only. It answers 0 for a series with no TVmaze match.
            'tvmaze_id'         => Cast::toInt($apiItem['tvMazeId'] ?? null) > 0 ? Cast::toInt($apiItem['tvMazeId'] ?? null) : null,
            'slug'              => ($apiItem['titleSlug'] ?? '') !== '' ? (string) $apiItem['titleSlug'] : null,
            'certification'     => ($apiItem['certification'] ?? '') !== '' ? (string) $apiItem['certification'] : null,
            'genres'            => $genres,
        ];
    }

    /**
     * Maps a Sonarr or Radarr API item to the mediamanager_titles satellite shape.
     *
     * It extends the canonical mapping with the Servarr-only fields studio, network,
     * overview, monitored and added, the sort title and the other names, Sonarr 5's episode
     * order and metadata language, and the provider ratings. Radarr supplies imdb, tmdb,
     * metacritic and Rotten Tomatoes, and `rating_community` comes from Sonarr's single
     * ratings.value and Radarr's ratings.trakt.value. Radarr's Rotten Tomatoes value is
     * already a whole percent, 97 for Zulu, and is stored as it arrives, in the 0 to 100 unit
     * the Plex mapper produces from Plex's 0 to 10.
     *
     * @param ServarrApiItem $apiItem
     * @param MappedTitleData $mappedData
     * @return MediaManagerTitleData
     */
    public function mapApiItemToServarrTitleData(ServarrContext $context, array $apiItem, array $mappedData): array
    {
        $ratings = is_array($apiItem['ratings'] ?? null) ? $apiItem['ratings'] : [];

        // Radarr nests per-provider ratings, as in `{imdb:{value},…}`, and Sonarr has one
        // flat value.
        $imdb = is_array($ratings['imdb'] ?? null) ? Cast::toFloatOrNull($ratings['imdb']['value'] ?? null) : null;
        $tmdb = is_array($ratings['tmdb'] ?? null) ? Cast::toFloatOrNull($ratings['tmdb']['value'] ?? null) : null;
        $metacriticRaw = is_array($ratings['metacritic'] ?? null) ? Cast::toIntOrNull($ratings['metacritic']['value'] ?? null) : null;
        $rtRaw = is_array($ratings['rottenTomatoes'] ?? null) ? Cast::toFloatOrNull($ratings['rottenTomatoes']['value'] ?? null) : null;
        // Sonarr answers one flat `ratings.value`, the TVDB community score. Radarr has no
        // flat value, so reading only that stores NULL for every movie and leaves the
        // Community field and the `rating_community` column empty across the movie library.
        // Radarr's community score is `ratings.trakt`, measured present on 94.2% of a
        // production catalog of 37,000 movies, and it is the only rating key Radarr returns
        // that no other column consumes, because imdb, tmdb, metacritic and rottenTomatoes
        // each have their own.
        $community = $context->isSonarr()
            ? Cast::toFloatOrNull($ratings['value'] ?? null)
            : (is_array($ratings['trakt'] ?? null) ? Cast::toFloatOrNull($ratings['trakt']['value'] ?? null) : null);

        $studio = ($apiItem['studio'] ?? '') !== ''
            ? (string) $apiItem['studio']
            : (($apiItem['network'] ?? '') !== '' ? (string) $apiItem['network'] : null);

        // The quality profile name comes from the id on the item. The client caches per
        // (baseUrl, profileId) for the run, and a fetch failure degrades to NULL, logging its
        // own warning, and never fails the sync.
        $profileId = Cast::toInt($apiItem['qualityProfileId'] ?? 0);
        $qualityProfile = $profileId > 0
            ? ($this->servarrQualityProfileClient->getQualityProfile($context, $profileId)?->name ?: null)
            : null;

        return [
            'artwork_flags'     => is_array($apiItem['images'] ?? null)
                ? ArtworkFlags::fromServarrImages($apiItem['images'])
                : null,
            'remote_id'         => $mappedData['remote_id'],
            'title'             => $mappedData['title'],
            'slug'              => $mappedData['slug'],
            // The title variants. Both types answer `sortTitle`. Radarr and Sonarr 5 answer
            // `originalTitle`, the title in its original language, and Sonarr 4 has none, so
            // its series store NULL there. The original title is also one of the `names`.
            'title_sort'        => ($apiItem['sortTitle'] ?? '') !== '' ? (string) $apiItem['sortTitle'] : null,
            'original_title'    => ($apiItem['originalTitle'] ?? '') !== '' ? (string) $apiItem['originalTitle'] : null,
            'collection'        => self::collectionOf($apiItem['collection'] ?? null),
            'names'             => ServarrTitleNames::fromApiItem($apiItem, $mappedData['title']),
            'series_type'        => SonarrSeriesFields::seriesType($apiItem)?->value,
            'episode_order'      => SonarrSeriesFields::episodeOrder($apiItem),
            'episode_order_name' => SonarrSeriesFields::episodeOrderName($apiItem),
            'metadata_language'  => SonarrSeriesFields::metadataLanguage($apiItem),
            'status'            => $mappedData['status'],
            'year'              => $mappedData['release_year'],
            'release_date'      => $mappedData['release_date'],
            'home_release_date' => self::dateOf($apiItem, $context->getHomeReleaseDateField()),
            'duration'          => $mappedData['duration'],
            'tvdb_id'           => $mappedData['tvdb_id'],
            'tmdb_id'           => $mappedData['tmdb_id'],
            'imdb_id'           => $mappedData['imdb_id'],
            'tvmaze_id'         => $mappedData['tvmaze_id'],
            'certification'     => $mappedData['certification'],
            'genres'            => $mappedData['genres'],
            'tags'              => $mappedData['tags'],
            'studio'            => $studio,
            'original_language' => $mappedData['original_language'] !== '' ? $mappedData['original_language'] : null,
            'summary'           => ($apiItem['overview'] ?? '') !== '' ? (string) $apiItem['overview'] : null,
            'monitored'         => isset($apiItem['monitored']) ? (bool) $apiItem['monitored'] : null,
            'quality_profile'   => $qualityProfile,
            'rating_imdb'       => $imdb,
            'rating_tmdb'       => $tmdb,
            'rating_metacritic' => $metacriticRaw,
            'rating_rt_critic'  => $rtRaw !== null ? (int) round($rtRaw) : null,
            'rating_community'  => $community,
            'remote_added_at'   => ServarrProviderInstant::normalize(
                $this->logger,
                ($apiItem['added'] ?? '') !== '' ? (string) $apiItem['added'] : null,
                'mediamanager_titles.remote_added_at',
            ),
        ];
    }

    /**
     * The name of the collection Radarr puts a movie in. The bulk catalog holds the name alone, and a
     * targeted answer is `{title, tmdbId}`, whose title may be left out.
     */
    private static function collectionOf(mixed $collection): ?string
    {
        $name = is_array($collection) ? $collection['title'] ?? $collection[0] ?? null : $collection;
        $name = is_string($name) ? trim($name) : '';

        return $name === '' ? null : $name;
    }

    /**
     * The calendar day of an item's date field, or null when the field is empty or not named.
     * Sonarr and Radarr send a day as midnight UTC, so its first ten characters are the day.
     *
     * @param ServarrApiItem $apiItem
     */
    private static function dateOf(array $apiItem, string $field): ?string
    {
        $raw = $field !== '' ? ($apiItem[$field] ?? null) : null;

        return is_string($raw) && $raw !== '' ? substr($raw, 0, 10) : null;
    }
}
