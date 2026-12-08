<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Support;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Library\Models\ArtworkFlags;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Repositories\MediaServerVolumeRepository;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\TvdbId;

/**
 * Pure, stateless shaping of raw Jellyfin and Emby item payloads into the scalars the sync
 * persists. The counterpart to {@see \App\Connections\Plex\Support\PlexItemMapper}.
 *
 * This class owns all normalization. `mediaserver_*` is one table filled by three services,
 * whose worst failure mode is the same column carrying two different units, which is green
 * in every test and garbage in the UI. The repository stores canonical values only, so every
 * conversion happens here:
 *
 * | value | Jellyfin delivers | canonical |
 * |---|---|---|
 * | `CriticRating` | 0 to 100 | 0 to 10 REAL, since {@see criticRating()} divides by 10 |
 * | `CommunityRating` | 0 to 10 | 0 to 10 REAL, unchanged |
 * | `DateCreated`, `PremiereDate` | ISO-8601 `Z` with 7 fractional digits | naive UTC through `DbClock` in {@see dateTime()} |
 * | `PremiereDate`, `ProductionYear` below year 1000 | `0001-01-01` for an item with no date | null, in {@see releaseDate()} and {@see releaseYear()} |
 * | `ProviderIds.*` | strings such as `"30709"` | int for tmdb, tvdb and tvmaze, string for imdb |
 * | `Id`, `AlbumId`, … | 32 hex on Jellyfin, a numeric string on Emby | TEXT verbatim |
 *
 * Emby speaks this shape too. The measured divergence is fill rate and id format rather than
 * structure, so these helpers are service-neutral. The two places that would tempt a
 * per-service branch are handled without one: {@see albumId()}, because Emby's `ParentId` is
 * a folder so the album link reads `AlbumId` unconditionally, and {@see discNumber()}, which
 * is partial on both servers so the default lives in the shared path.
 *
 * @phpstan-import-type MediaServerTitleData from MediaServerTitleRepository
 * @phpstan-import-type MediaServerShowOrder from MediaServerTitleRepository
 * @phpstan-import-type MediaServerVolumeData from MediaServerVolumeRepository
 * @phpstan-import-type MediaServerEntryData from MediaServerEntryRepository
 * @phpstan-import-type MediaServerFileData from MediaServerFileRepository
 */
final class JellyfinFamilyItemMapper
{
    /** The first year {@see releaseDate()} and {@see releaseYear()} keep. */
    private const int FIRST_DATED_YEAR = 1000;

    /**
     * Each `DisplayOrder` Jellyfin offers a series, by its lowercase value, with the kind of order
     * it is, the name the server's own settings show, and the season type of TheTVDB it names when
     * the TheTVDB plugin reads the series, or ''. Emby offers a few of the same.
     *
     * @var array<string, array{EpisodeOrder, string, string}>
     */
    private const array DISPLAY_ORDERS = [
        'aired'           => [EpisodeOrder::Aired, 'Aired', 'aired'],
        'originalairdate' => [EpisodeOrder::Aired, 'Original Air Date', ''],
        'absolute'        => [EpisodeOrder::Absolute, 'Absolute', 'absolute'],
        'dvd'             => [EpisodeOrder::Dvd, 'DVD', 'dvd'],
        'digital'         => [EpisodeOrder::Alternate, 'Digital', ''],
        'storyarc'        => [EpisodeOrder::Alternate, 'Story Arc', ''],
        'production'      => [EpisodeOrder::Alternate, 'Production', ''],
        'tv'              => [EpisodeOrder::Alternate, 'TV', ''],
        'alternate'       => [EpisodeOrder::Alternate, 'Alternate', 'alternate'],
        'regional'        => [EpisodeOrder::Alternate, 'Regional', 'regional'],
        'altdvd'          => [EpisodeOrder::Alternate, 'Alternate DVD', 'altdvd'],
    ];

    /**
     * The values Jellyfin's web client offers under Display order for every series, in its order
     * and with its casing, which the TMDb provider and the TheTVDB plugin match as written. The
     * empty value is Aired. The lab read the list on Jellyfin 10.11.11, and no answer of the
     * server holds it.
     */
    private const array JELLYFIN_OFFERED = ['', 'originalAirDate', 'absolute', 'dvd', 'digital', 'storyArc', 'production', 'tv', 'alternate', 'regional', 'altdvd'];

    /**
     * The values Emby keeps for a series' Display order, which its web client calls File order,
     * in Emby's own casing. Emby drops any other value. The empty value stands for Aired, which
     * Emby answers for a series that sets no order, and is posted as `Aired`.
     */
    private const array EMBY_OFFERED = ['', 'Absolute', 'Dvd'];

    /**
     * External ids parsed from an item's `ProviderIds` map.
     *
     * The values are strings on both servers, as in `{"Tmdb": "30709"}`. The keys are matched
     * through {@see providerIds()}, because the two servers spell one provider differently:
     * Emby keys a series' IMDb id `IMDB` and its TVmaze id `TV Maze`, where Jellyfin writes
     * `Imdb` and `TvMaze`.
     *
     * @param array<array-key, mixed> $item
     * @return array{tmdb_id: int|null, tvdb_id: int|null, imdb_id: string|null, tvmaze_id: int|null}
     */
    public static function externalIds(array $item): array
    {
        $providers = self::providerIds($item);
        $imdb = trim(Cast::toString($providers['imdb'] ?? ''));

        return [
            'tmdb_id'   => self::positiveIntOrNull($providers['tmdb'] ?? null),
            // A Sonarr that serves another source's data writes NFO files with stand-ins TheTVDB never issued.
            'tvdb_id'   => TvdbId::of(self::positiveIntOrNull($providers['tvdb'] ?? null)),
            'imdb_id'   => $imdb !== '' ? $imdb : null,
            'tvmaze_id' => self::positiveIntOrNull($providers['tvmaze'] ?? null),
        ];
    }

    /**
     * A single provider id as an opaque string. MusicBrainz ids are GUIDs and must never be
     * cast to int.
     *
     * @param array<array-key, mixed> $item
     */
    public static function providerId(array $item, string $key): ?string
    {
        $value = trim(Cast::toString(self::providerIds($item)[self::providerKey($key)] ?? ''));

        return $value !== '' ? $value : null;
    }

    /**
     * The item's `ProviderIds` map keyed by {@see providerKey()}, or an empty map when the
     * item carries none.
     *
     * @param array<array-key, mixed> $item
     * @return array<string, mixed>
     */
    private static function providerIds(array $item): array
    {
        $providers = $item['ProviderIds'] ?? null;
        if (!is_array($providers)) {
            return [];
        }

        $out = [];
        foreach ($providers as $key => $value) {
            $out[self::providerKey((string) $key)] ??= $value;
        }

        return $out;
    }

    /** A provider key lowercased with its spaces removed, so `TV Maze` and `TvMaze` meet. */
    private static function providerKey(string $key): string
    {
        return strtolower(str_replace(' ', '', $key));
    }

    /**
     * Converts a Jellyfin ISO-8601 datetime to the canonical naive-UTC string, or null when
     * it is absent or unparseable.
     *
     * Jellyfin emits seven fractional digits, as in `2026-08-04T13:20:04.2815696Z`, which is
     * finer than microsecond precision. `DbClock::parse()` accepts that form, measured
     * rather than assumed.
     */
    public static function dateTime(mixed $value): ?string
    {
        $raw = trim(Cast::toString($value));
        if ($raw === '') {
            return null;
        }
        $timestamp = DbClock::parse($raw);

        return $timestamp === null ? null : DbClock::fromTimestamp($timestamp);
    }

    /**
     * An item's `PremiereDate` as {@see dateTime()} converts it, or null when its year is below
     * 1000. Jellyfin sends `0001-01-01T07:53:00.0000000Z` for an album track with no date, the
     * same placeholder Lidarr sends as `0001-01-01T00:00:00Z`.
     */
    public static function releaseDate(mixed $value): ?string
    {
        $date = self::dateTime($value);
        if ($date === null || (int) substr($date, 0, 4) < self::FIRST_DATED_YEAR) {
            return null;
        }

        return $date;
    }

    /** An item's `ProductionYear`, or null when it is below 1000, the placeholder's year. */
    public static function releaseYear(mixed $value): ?int
    {
        $year = Cast::toIntOrNull($value);

        return $year === null || $year < self::FIRST_DATED_YEAR ? null : $year;
    }

    /**
     * `CriticRating` normalized from Jellyfin's 0 to 100 scale to the family's canonical 0
     * to 10 REAL.
     *
     * The scale is measured rather than inferred, from a matched pair on one item:
     * `CriticRating: 100` beside `CommunityRating: 6.933`. Storing it raw would put a 100 in
     * the column Plex fills with 7.4.
     */
    public static function criticRating(mixed $value): ?float
    {
        $rating = Cast::toFloatOrNull($value);

        return $rating === null ? null : $rating / 10.0;
    }

    /**
     * A remote id as TEXT exactly as the server issued it, being Jellyfin's 32 hex
     * characters or Emby's numeric string. It is never cast to int, because Jellyfin's
     * would become 0.
     */
    public static function remoteId(mixed $value): ?string
    {
        $id = trim(Cast::toString($value));

        return $id !== '' ? $id : null;
    }

    /**
     * The album a track belongs to.
     *
     * It reads `AlbumId` rather than `ParentId` on both services. On Jellyfin
     * `ParentId == AlbumId` in 1000 of 1000 items, so a `ParentId` implementation looks
     * perfect. On Emby it is 0 of 1000, because `ParentId` is the physical folder while the
     * album node is virtual. `AlbumId` itself is present in 1000 of 1000 on both.
     *
     * @param array<array-key, mixed> $track
     */
    public static function albumId(array $track): ?string
    {
        return self::remoteId($track['AlbumId'] ?? null);
    }

    /**
     * The album artist, denormalized onto the album's `mediaserver_titles` row.
     *
     * `AlbumArtists` is `[{Name, Id}]` on both servers, so one read fills both
     * `artist_title` and `artist_remote_id`. It is not derived from `ParentId`, which
     * resolves to "Various Artists" for compilations and does not exist on Emby.
     *
     * @param array<array-key, mixed> $item
     * @return array{title: string|null, remote_id: string|null}
     */
    public static function albumArtist(array $item): array
    {
        $artists = $item['AlbumArtists'] ?? null;
        $first = is_array($artists) ? ($artists[0] ?? null) : null;
        if (!is_array($first)) {
            // `AlbumArtist` is the flat string fallback both servers send.
            $flat = trim(Cast::toString($item['AlbumArtist'] ?? ''));
            return ['title' => $flat !== '' ? $flat : null, 'remote_id' => null];
        }

        $name = trim(Cast::toString($first['Name'] ?? ''));

        return [
            'title'     => $name !== '' ? $name : null,
            'remote_id' => self::remoteId($first['Id'] ?? null),
        ];
    }

    /**
     * The disc number a track sits on.
     *
     * `ParentIndexNumber` is partial on both servers, at 80% on Jellyfin and 99% on Emby,
     * and neither defaults a missing one. The coalesce to disc 1 therefore belongs in this
     * shared path rather than a per-service branch: a Jellyfin-only fix would leave 1% of
     * Emby tracks disc-less, and a per-service branch would imply a shape difference
     * measurement says is not there.
     *
     * @param array<array-key, mixed> $track
     */
    public static function discNumber(array $track): int
    {
        $disc = Cast::toIntOrNull($track['ParentIndexNumber'] ?? null);

        return $disc !== null && $disc > 0 ? $disc : 1;
    }

    /**
     * Plain string genres. Both servers send `Genres` as a string array beside a richer
     * `GenreItems`, and the plain list is what `mediaserver_titles.genres_json` stores.
     *
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    public static function genres(array $item): array
    {
        return Cast::toUniqueTrimmedNonEmptyStringList($item['Genres'] ?? null);
    }

    /**
     * Free-text labels from the two live wire shapes.
     *
     * Jellyfin returns `Tags` as a string list. Emby omits that field and returns
     * `TagItems` objects instead. Merge both so the mapper stays service-neutral and a
     * future server version that sends both cannot duplicate a label.
     *
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    public static function labels(array $item): array
    {
        $out = Cast::toUniqueTrimmedNonEmptyStringList($item['Tags'] ?? null);
        $tagItems = $item['TagItems'] ?? null;
        if (!is_array($tagItems)) {
            return $out;
        }

        foreach ($tagItems as $tagItem) {
            if (!is_array($tagItem)) {
                continue;
            }
            $name = trim(Cast::toString($tagItem['Name'] ?? ''));
            if ($name !== '' && !in_array($name, $out, true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * The `People` type of each role a title's credit can hold, mapped to its
     * `media_title_people.role_kind`, in the order {@see people()} lists them.
     */
    private const array PEOPLE_ROLES = ['Actor' => 'actor', 'Director' => 'director', 'Writer' => 'writer', 'Producer' => 'producer'];

    /**
     * The credits of an item's `People`, in each role {@see PEOPLE_ROLES} names and in the server's
     * billing order within it, the actors first. Jellyfin and Emby send the same shape. A type such
     * as `Composer` or `GuestStar` is left out, a person with no name too, and an actor the server
     * lists twice, once for each character, keeps the first billing and both characters joined by a
     * slash, as a Plex credit does. Actors stop at {@see SettingsRegistry::JELLYFIN_FAMILY_CAST_LIMIT}.
     *
     * @param array<array-key, mixed> $item
     * @return list<array{name: string, id: string, role_kind: string, character: string|null, image_tag: string|null}>
     */
    public static function people(array $item): array
    {
        /** @var array<string, array<string, array{name: string, id: string, role_kind: string, character: string|null, image_tag: string|null}>> $byRole */
        $byRole = [];
        foreach (Cast::toList($item['People'] ?? null) as $entry) {
            $person = Cast::toStringKeyedArray($entry);
            $role = self::PEOPLE_ROLES[Cast::toString($person['Type'] ?? '')] ?? null;
            $name = trim(Cast::toString($person['Name'] ?? ''));
            if ($role === null || $name === '') {
                continue;
            }
            $id = trim(Cast::toString($person['Id'] ?? ''));
            $key = $id !== '' ? $id : 'name:' . $name;
            $character = $role === 'actor' ? trim(Cast::toString($person['Role'] ?? '')) : '';
            $listed = $byRole[$role][$key] ?? null;
            if ($listed !== null) {
                if ($character !== '') {
                    $byRole[$role][$key]['character'] = $listed['character'] === null ? $character : $listed['character'] . ' / ' . $character;
                }
                continue;
            }
            if ($role === 'actor' && count($byRole['actor'] ?? []) >= SettingsRegistry::JELLYFIN_FAMILY_CAST_LIMIT) {
                continue;
            }
            $tag = trim(Cast::toString($person['PrimaryImageTag'] ?? ''));
            $byRole[$role][$key] = ['name' => $name, 'id' => $id, 'role_kind' => $role, 'character' => $character !== '' ? $character : null, 'image_tag' => $tag !== '' ? $tag : null];
        }

        $credits = [];
        foreach (self::PEOPLE_ROLES as $role) {
            array_push($credits, ...array_values($byRole[$role] ?? []));
        }

        return $credits;
    }

    /**
     * Trailer presence from either local or remote evidence.
     *
     * Both live servers commonly return `LocalTrailerCount: 0` beside a populated
     * `RemoteTrailers` list. Treating the local count as the whole answer incorrectly
     * stored false for almost every movie and series with a remote trailer.
     *
     * @param array<array-key, mixed> $item
     */
    public static function hasTrailer(array $item): ?bool
    {
        $remoteTrailers = $item['RemoteTrailers'] ?? null;
        if (is_array($remoteTrailers) && $remoteTrailers !== []) {
            return true;
        }

        $localCount = Cast::toIntOrNull($item['LocalTrailerCount'] ?? null);
        if ($localCount !== null) {
            return $localCount > 0;
        }

        return is_array($remoteTrailers) ? false : null;
    }

    /**
     * Jellyfin's preview-thumbnail dictionary as a tri-state boolean.
     *
     * An empty dictionary is explicit false. Emby omits `Trickplay`, so absence remains
     * null rather than pretending that server made a claim it did not make.
     *
     * @param array<array-key, mixed> $item
     */
    public static function hasPreviewThumbnails(array $item): ?bool
    {
        if (!array_key_exists('Trickplay', $item)) {
            return null;
        }

        $trickplay = $item['Trickplay'];

        return is_array($trickplay) ? $trickplay !== [] : null;
    }

    /**
     * The source vocabulary used by the shared satellite column.
     *
     * Jellyfin and Emby expose chapters parsed from the media item. Their chapter
     * records do not carry Plex's `chapterSource` scalar, so a non-empty list maps to
     * the same canonical `media` value Plex uses for embedded chapters.
     *
     * @param array<array-key, mixed> $item
     */
    public static function chapterSource(array $item): ?string
    {
        $chapters = $item['Chapters'] ?? null;

        return is_array($chapters) && $chapters !== [] ? 'media' : null;
    }

    /** @param array<array-key, mixed> $item */
    public static function firstStudio(array $item): ?string
    {
        $studios = $item['Studios'] ?? null;
        $first = is_array($studios) ? ($studios[0] ?? null) : null;
        if (!is_array($first)) {
            return null;
        }
        $name = trim(Cast::toString($first['Name'] ?? ''));

        return $name !== '' ? $name : null;
    }

    /** @param array<array-key, mixed> $item */
    public static function firstTagline(array $item): ?string
    {
        $taglines = $item['Taglines'] ?? null;
        $first = is_array($taglines) ? ($taglines[0] ?? null) : null;
        $tagline = trim(Cast::toString($first));

        return $tagline !== '' ? $tagline : null;
    }

    /**
     * The item's playable sources, normalized to `{id, path}` pairs.
     *
     * `MediaSources[].Id` is service-divergent and is stored as it stands: identical to the
     * item `Id` on Jellyfin, and `"mediasource_<itemId>"` on Emby. It is the right
     * `remote_file_id` on both, because it is unique per source and stable per server, which
     * is all the satellite key needs.
     *
     * Falls back to the item-level `Path` when `MediaSources` is absent, keyed by the
     * item id, so a payload that omits the array still matches its file.
     *
     * @param array<array-key, mixed> $item
     * @return list<array{id: string, path: string}>
     */
    public static function mediaSources(array $item): array
    {
        $out = [];
        $sources = $item['MediaSources'] ?? null;
        if (is_array($sources)) {
            foreach ($sources as $source) {
                if (!is_array($source)) {
                    continue;
                }
                $path = trim(Cast::toString($source['Path'] ?? ''));
                $id = self::remoteId($source['Id'] ?? null) ?? self::remoteId($item['Id'] ?? null);
                if ($path !== '' && $id !== null) {
                    $out[] = ['id' => $id, 'path' => $path];
                }
            }
        }

        if ($out === []) {
            $path = trim(Cast::toString($item['Path'] ?? ''));
            $id = self::remoteId($item['Id'] ?? null);
            if ($path !== '' && $id !== null) {
                $out[] = ['id' => $id, 'path' => $path];
            }
        }

        return $out;
    }

    /**
     * An edition label, or null.
     *
     * `MediaSources[].Name` is the filename stem rather than an edition whenever the item
     * has a single source, as in `"All the Marbles (1981) {tmdb-30709} … -SEV"`. Mapping it
     * unconditionally would fill `edition_title` with filenames for the whole library. It
     * carries edition meaning only when a title has more than one source, which was true for
     * 0 of 800 sampled movies, so this returns null almost always.
     *
     * @param array<array-key, mixed> $item
     */
    public static function editionTitle(array $item): ?string
    {
        $sources = $item['MediaSources'] ?? null;
        if (!is_array($sources) || count($sources) < 2) {
            return null;
        }
        $first = $sources[0] ?? null;
        if (!is_array($first)) {
            return null;
        }
        $name = trim(Cast::toString($first['Name'] ?? ''));

        return $name !== '' ? $name : null;
    }

    /**
     * Whether the item's file is present, from `LocationType`.
     *
     * Service-divergent and null-tolerant. Jellyfin reports `LocationType: "FileSystem"` and
     * Emby omits the field. Absent means unknown, which is null rather than false, because
     * claiming a file missing when the server did not mention it is a false negative.
     * `IsMissing` is not consulted, because it appears only on missing episodes, so its
     * absence proves nothing either.
     *
     * @param array<array-key, mixed> $item
     */
    public static function fileExists(array $item): ?bool
    {
        $location = trim(Cast::toString($item['LocationType'] ?? ''));
        if ($location === '') {
            return null;
        }

        return strcasecmp($location, 'Virtual') !== 0;
    }

    /** @param array<array-key, mixed> $item */
    public static function nonEmptyString(array $item, string $key): ?string
    {
        $value = trim(Cast::toString($item[$key] ?? ''));

        return $value !== '' ? $value : null;
    }

    /**
     * Maps a Movie or Series to its `mediaserver_titles` row.
     *
     * `leaf_count` and `child_count` come from the user-scoped listing. Emby's
     * `DateModified` fills `remote_updated_at`. Jellyfin 12 exposes no equivalent datetime,
     * so that service stays null rather than fabricating one from its ETag.
     *
     * `$airedIsDefault` is true for Emby, which answers Aired for a series that sets no order, see
     * {@see episodeOrder()}.
     *
     * @param array<array-key, mixed> $item
     * @return MediaServerTitleData
     */
    public static function videoTitleData(array $item, string $libraryId, bool $airedIsDefault = false): array
    {
        $ids = self::externalIds($item);

        return [
            'artwork_flags'           => self::artworkFlags($item),
            'remote_id'               => self::remoteId($item['Id'] ?? null) ?? '',
            'guid'                    => self::nonEmptyString($item, 'PresentationUniqueKey'),
            'slug'                    => null,
            'remote_library_id'       => $libraryId,
            // `library_type` is the title kind of the item's MediaKind, which is what Plex
            // writes and what MediaServerWinningRow::kindMatchCase() matches, rather than the
            // item's own Type string.
            'library_type'            => match (Cast::toString($item['Type'] ?? '')) {
                'Movie'  => MediaKind::Movie->titleKind(),
                'Series' => MediaKind::Series->titleKind(),
                default  => null,
            },
            'tmdb_id'                 => $ids['tmdb_id'],
            'tvdb_id'                 => $ids['tvdb_id'],
            'imdb_id'                 => $ids['imdb_id'],
            'tvmaze_id'               => $ids['tvmaze_id'],
            'title'                   => self::nonEmptyString($item, 'Name'),
            'title_sort'              => self::nonEmptyString($item, 'SortName'),
            'original_title'          => self::nonEmptyString($item, 'OriginalTitle'),
            'studio'                  => self::firstStudio($item),
            'content_rating'          => self::nonEmptyString($item, 'OfficialRating'),
            'year'                    => self::releaseYear($item['ProductionYear'] ?? null),
            'originally_available_at' => self::releaseDate($item['PremiereDate'] ?? null),
            'summary'                 => self::nonEmptyString($item, 'Overview'),
            'tagline'                 => self::firstTagline($item),
            // A 0 to 100 value becomes 0 to 10. Storing it raw would put a 100 beside Plex's
            // 7.4.
            'rating_critic'           => self::criticRating($item['CriticRating'] ?? null),
            'rating_audience'         => Cast::toFloatOrNull($item['CommunityRating'] ?? null),
            'rating_imdb'             => null,
            'rating_tmdb'             => null,
            'rating_rt_critic'        => null,
            'rating_rt_audience'      => null,
            'genres'                  => self::genres($item),
            'labels'                  => self::labels($item),
            'collections'             => [],
            'leaf_count'              => Cast::toIntOrNull($item['RecursiveItemCount'] ?? null),
            'child_count'             => Cast::toIntOrNull($item['ChildCount'] ?? null),
            'has_trailer'             => self::hasTrailer($item),
            'remote_added_at'         => self::dateTime($item['DateCreated'] ?? null),
            'remote_updated_at'       => self::dateTime($item['DateModified'] ?? null),
        ] + self::episodeOrder($item, $airedIsDefault);
    }

    /**
     * The order a series' `DisplayOrder` sets for its episodes, which the listing carries on the
     * series itself, so every read writes it. Jellyfin leaves `DisplayOrder` empty for a series
     * that sets no order, and Emby answers Aired, its default, for one, so either is no order of the
     * show's own, as Plex's default is none, and the rest of the chain answers. Aired, DVD, and
     * Absolute keep their kind, and every other order, such as Story Arc or Alternate DVD, is an
     * alternate order named as the server names it, which
     * {@see \App\MetadataProvider\EpisodeOrderChain} reads. A series also lists every order its
     * server offers, {@see offeredOrders()}, in the shape Plex's shows keep.
     *
     * @param array<array-key, mixed> $item
     * @param bool $airedIsDefault Whether the server is Emby, which answers Aired for a series that sets no order.
     * @return MediaServerShowOrder
     */
    public static function episodeOrder(array $item, bool $airedIsDefault = false): array
    {
        $series = Cast::toString($item['Type'] ?? '') === 'Series';
        $none = [
            'episode_order'              => null,
            'episode_order_group'        => null,
            'remote_episode_order'       => null,
            'remote_episode_order_name'  => null,
            'remote_episode_orders_json' => $series ? ShowOrder::listJson(self::offeredOrders($airedIsDefault)) : null,
        ];
        $id = $series ? trim(Cast::toString($item['DisplayOrder'] ?? '')) : '';
        if ($id === '' || ($airedIsDefault && strtolower($id) === 'aired')) {
            return $none;
        }
        $known = self::DISPLAY_ORDERS[strtolower($id)] ?? null;
        $name = $known[1] ?? ucwords(trim((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $id)));

        return ['episode_order' => ($known[0] ?? EpisodeOrder::Alternate)->value, 'remote_episode_order' => $id, 'remote_episode_order_name' => $name] + $none;
    }

    /**
     * The orders Jellyfin or Emby offers every series under Display order, each by the value the
     * server keeps and the name its settings show, with what the value names of the providers' orders.
     * The empty value, Aired, is TMDB's aired order or TheTVDB's, by the provider that reads the
     * series. Every other value of Jellyfin's names a type of TMDB episode group to the TMDb
     * provider, which takes TMDB's group of that type (30 Rock's `dvd` took its one DVD group on the
     * lab, 2026-12-07). Tabularr stores TMDB's DVD and Absolute groups by their kind and the other
     * types as Alternate, so `dvd` and `absolute` carry that kind in `tmdbGroup`, and `tmdb` stays
     * empty, because which group of a kind Jellyfin takes among several is not known. A value that
     * is one of TheTVDB's season types names that order where the TheTVDB plugin reads the series.
     *
     * @param bool $emby Whether the server is Emby, which keeps only Aired, Absolute, and Dvd.
     * @return list<ShowOrder>
     */
    public static function offeredOrders(bool $emby): array
    {
        return array_map(static function (string $value) use ($emby): ShowOrder {
            $known = self::DISPLAY_ORDERS[$value === '' ? 'aired' : strtolower($value)] ?? [EpisodeOrder::Alternate, $value, ''];
            $group = !$emby && in_array($value, [EpisodeOrder::Dvd->value, EpisodeOrder::Absolute->value], true) ? $value : '';

            return new ShowOrder($value, $known[1], $value === '' ? EpisodeOrder::Aired->value : '', false, $known[2], $group);
        }, $emby ? self::EMBY_OFFERED : self::JELLYFIN_OFFERED);
    }

    /**
     * Maps a MusicAlbum to its `mediaserver_titles` row at album grain.
     *
     * `summary`, `studio`, `content_rating` and every `rating_*` are NULL, because
     * measurement finds them absent on both servers' music grains.
     *
     * `$trackCount` stands in for `ChildCount` and `RecursiveItemCount` when the item carries
     * neither, because the walk counted the album's tracks itself.
     *
     * @param array<array-key, mixed> $item
     * @return MediaServerTitleData
     */
    public static function albumTitleData(array $item, string $libraryId, ?int $trackCount = null): array
    {
        $artist = self::albumArtist($item);

        return [
            'artwork_flags'           => self::artworkFlags($item),
            'remote_id'               => self::remoteId($item['Id'] ?? null) ?? '',
            'guid'                    => self::providerId($item, 'MusicBrainzAlbum')
                ?? self::nonEmptyString($item, 'PresentationUniqueKey'),
            'slug'                    => null,
            'remote_library_id'       => $libraryId,
            'library_type'            => MediaKind::Music->titleKind(),
            'tmdb_id'                 => null,
            'tvdb_id'                 => null,
            'imdb_id'                 => null,
            'title'                   => self::nonEmptyString($item, 'Name'),
            'title_sort'              => self::nonEmptyString($item, 'SortName'),
            'original_title'          => null,
            'studio'                  => null,
            'content_rating'          => null,
            'year'                    => self::releaseYear($item['ProductionYear'] ?? null),
            'originally_available_at' => self::releaseDate($item['PremiereDate'] ?? null),
            'summary'                 => null,
            'tagline'                 => null,
            'rating_critic'           => null,
            'rating_audience'         => null,
            'rating_imdb'             => null,
            'rating_tmdb'             => null,
            'rating_rt_critic'        => null,
            'rating_rt_audience'      => null,
            'genres'                  => self::genres($item),
            'labels'                  => self::labels($item),
            'collections'             => [],
            'leaf_count'              => Cast::toIntOrNull($item['RecursiveItemCount'] ?? null) ?? $trackCount,
            'child_count'             => Cast::toIntOrNull($item['ChildCount'] ?? null) ?? $trackCount,
            'has_trailer'             => self::hasTrailer($item),
            'artist_title'            => $artist['title'],
            'artist_remote_id'        => $artist['remote_id'],
            'remote_added_at'         => self::dateTime($item['DateCreated'] ?? null),
            'remote_updated_at'       => self::dateTime($item['DateModified'] ?? null),
        ];
    }

    /**
     * Maps a Season to its `mediaserver_volumes` row. An empty `$season` writes a row with
     * no descriptive fields, for a season the listing did not return.
     *
     * @param array<array-key, mixed> $season
     * @return MediaServerVolumeData
     */
    public static function volumeData(string $seasonId, array $season, string $libraryId): array
    {
        return [
            'remote_id'         => $seasonId,
            'remote_library_id' => $libraryId,
            'guid'              => self::nonEmptyString($season, 'PresentationUniqueKey'),
            'volume_number'     => Cast::toIntOrNull($season['IndexNumber'] ?? null),
            'title'             => self::nonEmptyString($season, 'Name'),
            'summary'           => self::nonEmptyString($season, 'Overview'),
            'remote_added_at'   => self::dateTime($season['DateCreated'] ?? null),
            'remote_updated_at' => self::dateTime($season['DateModified'] ?? null),
        ];
    }

    /**
     * Maps an Episode to its `mediaserver_entries` row. Jellyfin answers TheTVDB and IMDb ids
     * for an episode and no TMDB one, and Emby answers a TMDB id for few. Measured against
     * Jellyfin 10.11 and Emby 4.9 on 2026-11-23.
     *
     * `has_intro_marker` and `has_credits_marker` stay NULL here, because the listing carries no
     * markers, and the upsert keeps a value already stored. Jellyfin keeps them as media segments,
     * which only a segment provider such as a plugin makes and which cost one request per
     * episode, so {@see \App\Connections\Jellyfin\Services\JellyfinFamilySyncService} reads them
     * once for each episode whose markers are unknown, and only from a server that has a
     * provider. Filling them with `false` without one would claim that every episode has no intro.
     *
     * @param array<array-key, mixed> $item
     * @return MediaServerEntryData
     */
    public static function episodeData(array $item, string $libraryId): array
    {
        $ids = self::externalIds($item);

        return [
            'remote_id'               => self::remoteId($item['Id'] ?? null) ?? '',
            'remote_library_id'       => $libraryId,
            'guid'                    => self::nonEmptyString($item, 'PresentationUniqueKey'),
            'tmdb_id'                 => $ids['tmdb_id'],
            'tvdb_id'                 => $ids['tvdb_id'],
            'imdb_id'                 => $ids['imdb_id'],
            'title'                   => self::nonEmptyString($item, 'Name'),
            'group_number'            => Cast::toIntOrNull($item['ParentIndexNumber'] ?? null),
            'member_number'           => Cast::toIntOrNull($item['IndexNumber'] ?? null),
            'originally_available_at' => self::releaseDate($item['PremiereDate'] ?? null),
            'rating_audience'         => Cast::toFloatOrNull($item['CommunityRating'] ?? null),
            'summary'                 => self::nonEmptyString($item, 'Overview'),
            'has_intro_marker'        => null,
            'has_credits_marker'      => null,
            'chapter_source'          => self::chapterSource($item),
            'remote_added_at'         => self::dateTime($item['DateCreated'] ?? null),
            'remote_updated_at'       => self::dateTime($item['DateModified'] ?? null),
        ];
    }

    /**
     * Maps an audio track to its `mediaserver_entries` row. `group_number` is the disc,
     * which {@see discNumber()} defaults to 1.
     *
     * @param array<array-key, mixed> $item
     * @return MediaServerEntryData
     */
    public static function trackData(array $item, string $libraryId): array
    {
        return [
            'remote_id'               => self::remoteId($item['Id'] ?? null) ?? '',
            'remote_library_id'       => $libraryId,
            'guid'                    => self::providerId($item, 'MusicBrainzTrack')
                ?? self::nonEmptyString($item, 'PresentationUniqueKey'),
            'title'                   => self::nonEmptyString($item, 'Name'),
            'group_number'            => self::discNumber($item),
            'member_number'           => Cast::toIntOrNull($item['IndexNumber'] ?? null),
            'originally_available_at' => self::releaseDate($item['PremiereDate'] ?? null),
            'rating_audience'         => null,
            'summary'                 => null,
            'has_intro_marker'        => null,
            'has_credits_marker'      => null,
            'chapter_source'          => self::chapterSource($item),
            'remote_added_at'         => self::dateTime($item['DateCreated'] ?? null),
            'remote_updated_at'       => self::dateTime($item['DateModified'] ?? null),
        ];
    }

    /**
     * Every media source of an item as a remote file path and its `mediaserver_files` row.
     * An item with no id has no files.
     *
     * The family has no Plex-style split between Media and Part, because the source is the
     * media, so `remote_media_id` is null. Jellyfin's `Trickplay` dictionary answers
     * `has_preview_thumbnails`, and Emby omits it, so it stays unknown there.
     *
     * @param array<array-key, mixed> $item
     * @return list<array{path: string, data: MediaServerFileData}>
     */
    public static function files(array $item, string $libraryId): array
    {
        $itemId = self::remoteId($item['Id'] ?? null);
        if ($itemId === null) {
            return [];
        }
        $editionTitle = self::editionTitle($item);

        $files = [];
        foreach (self::mediaSources($item) as $source) {
            $files[] = [
                'path' => $source['path'],
                'data' => [
                    'remote_id'              => $itemId,
                    'remote_media_id'        => null,
                    'remote_file_id'         => $source['id'],
                    'remote_library_id'      => $libraryId,
                    'edition_title'          => $editionTitle,
                    'file_exists'            => self::fileExists($item),
                    'file_accessible'        => null,
                    'has_preview_thumbnails' => self::hasPreviewThumbnails($item),
                    'remote_added_at'        => self::dateTime($item['DateCreated'] ?? null),
                    'remote_updated_at'      => self::dateTime($item['DateModified'] ?? null),
                ],
            ];
        }

        return $files;
    }

    /** @param array<array-key, mixed> $item */
    public static function artworkFlags(array $item): int
    {
        $imageTags = $item['ImageTags'] ?? null;
        $backdrops = $item['BackdropImageTags'] ?? null;

        return ArtworkFlags::fromJellyfinFamilyImageTags(
            is_array($imageTags) ? $imageTags : [],
            is_array($backdrops) ? $backdrops : [],
        );
    }

    private static function positiveIntOrNull(mixed $value): ?int
    {
        $int = Cast::toIntOrNull($value);

        return $int !== null && $int > 0 ? $int : null;
    }
}
