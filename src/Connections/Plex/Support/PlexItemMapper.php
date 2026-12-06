<?php

declare(strict_types=1);

namespace App\Connections\Plex\Support;

use App\Config\Model\MediaKind;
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
 * Pure, stateless shaping of raw Plex items into the scalars and satellite rows the sync
 * persists. docs/MEDIA_SERVERS.md "The satellite tables" describes the shape, and
 * docs/APP_COMPONENTS.md "Media-server satellite columns" the canonical unit of each column.
 *
 * `$libraryId` is the Plex section id as the satellites store it, TEXT, or null when the
 * item omitted `librarySectionID`.
 *
 * @phpstan-import-type MediaServerTitleData from MediaServerTitleRepository
 * @phpstan-import-type MediaServerShowOrder from MediaServerTitleRepository
 * @phpstan-import-type MediaServerVolumeData from MediaServerVolumeRepository
 * @phpstan-import-type MediaServerEntryData from MediaServerEntryRepository
 * @phpstan-import-type MediaServerFileData from MediaServerFileRepository
 */
final class PlexItemMapper
{
    /** What Plex puts before a TMDB episode group's id in an order id. */
    private const string TMDB_GROUP_PREFIX = 'tmdbGroup-';

    /** The order columns of a title that sets no order for itself. */
    private const array NO_EPISODE_ORDER = [
        'episode_order'             => null,
        'episode_order_group'       => null,
        'remote_episode_order'      => null,
        'remote_episode_order_name' => null,
        'remote_episode_orders_json' => null,
    ];

    /**
     * An episode or season of a Plex NFO agent whose file names no id of its own. Its GUID is
     * its show's id with the season, and for an episode the episode, behind it.
     */
    private const string INHERITED_NFO_GUID = '#^tv\.plex\.agents\.nfo\.[^:/]+://(?:season/.+_\d+|episode/.+_\d+_\d+)$#';

    /** A Plex NFO agent's GUID that names the id it was built from, as `episode/tvdb_297989`. */
    private const string NAMED_NFO_GUID = '#^tv\.plex\.agents\.nfo\.[^:/]+://[a-z]+/(tmdb|tvdb|imdb)_([^/]+)$#';

    /** The GUID a metadata provider gives an item, unlike an id such as `tvmaze://7`. */
    private const string PROVIDER_GUID = '#^[^:/]+://(?:movie|show|season|episode|artist|album|track)/.#';

    /**
     * External ids parsed from an item's `Guid[]` children (`tmdb://`, `tvdb://`,
     * `imdb://`), for the item as its own agent matched it.
     *
     * A second provider in a custom agent adds its ids behind the agent's own, and its GUID as a
     * child. Of two ids of one kind the one the item's GUID names is kept, and otherwise the first
     * when one other provider sent the second. An id that only one of two disagreeing providers
     * can have sent is not kept. An NFO episode or season with no id of its own carries its show's
     * ids, and keeps none. Measured on 2026-11-23, Plex 1.43.3.
     *
     * A second provider finds a title by its ids and an episode by its number. So an episode whose
     * own agent is not Plex's keeps only the ids that agent is known to have sent.
     *
     * @param array<array-key, mixed> $item
     * @return array{tmdb_id: int|null, tvdb_id: int|null, imdb_id: string|null}
     */
    public static function extractExternalIds(array $item, bool $isEntry = false): array
    {
        $out = ['tmdb_id' => null, 'tvdb_id' => null, 'imdb_id' => null];
        $children = $item['Guid'] ?? null;
        $guid = Cast::toString($item['guid'] ?? '');
        if (!is_array($children) || preg_match(self::INHERITED_NFO_GUID, $guid) === 1) {
            return $out;
        }

        $values = ['tmdb' => [], 'tvdb' => [], 'imdb' => []];
        $otherProviders = [];
        $disagree = false;
        foreach ($children as $child) {
            $id = is_array($child) ? Cast::toString($child['id'] ?? '') : '';
            $kind = substr($id, 0, 4);
            if (isset($values[$kind]) && str_starts_with(substr($id, 4), '://')) {
                $value = substr($id, 7);
                if ($value !== '') {
                    $values[$kind][$value] = $value;
                }
            } elseif ($id !== $guid && preg_match(self::PROVIDER_GUID, $id) === 1) {
                $otherProviders[$id] = true;
                $disagree = $disagree || preg_match(self::INHERITED_NFO_GUID, $id) === 1;
            }
        }

        $named = preg_match(self::NAMED_NFO_GUID, $guid, $match) === 1 ? [$match[1] => $match[2]] : [];
        $others = count($otherProviders);
        foreach ($values as $found) {
            $disagree = $disagree || count($found) > 1;
        }
        $mayBeAnothers = $others > 0 && ($disagree || ($isEntry && !str_starts_with($guid, 'plex://')));
        foreach ($values as $kind => $found) {
            $kept = match (true) {
                isset($named[$kind], $found[$named[$kind]])  => $named[$kind],
                count($found) === 1 && !$mayBeAnothers,
                count($found) === 2 && $others === 1         => (string) array_key_first($found),
                default                                      => null,
            };
            // Plex's NFO agent reads the stand-ins a Sonarr that serves another source's data writes.
            $out[$kind . '_id'] = $kind === 'imdb' ? $kept : ($kind === 'tvdb' ? TvdbId::of(Cast::toIntOrNull($kept)) : Cast::toIntOrNull($kept));
        }

        return $out;
    }

    /**
     * Provider ratings parsed from an item's `Rating[]` children.
     *
     * `value` is always a 0 to 10 float. Rotten Tomatoes is stored 0 to 100 through
     * `(int) round(value * 10)`, split into critic and audience by the entry's `type`.
     *
     * @param array<array-key, mixed> $item
     * @return array{imdb: float|null, tmdb: float|null, rt_critic: int|null, rt_audience: int|null}
     */
    public static function extractRatings(array $item): array
    {
        $out = ['imdb' => null, 'tmdb' => null, 'rt_critic' => null, 'rt_audience' => null];
        $ratings = $item['Rating'] ?? null;
        if (!is_array($ratings)) {
            return $out;
        }
        foreach ($ratings as $rating) {
            if (!is_array($rating)) {
                continue;
            }
            $image = Cast::toString($rating['image'] ?? '');
            $type = Cast::toString($rating['type'] ?? '');
            $value = Cast::toFloatOrNull($rating['value'] ?? null);
            if ($value === null) {
                continue;
            }
            if (str_starts_with($image, 'imdb')) {
                $out['imdb'] = $value;
            } elseif (str_starts_with($image, 'themoviedb')) {
                $out['tmdb'] = $value;
            } elseif (str_starts_with($image, 'rottentomatoes')) {
                if ($type === 'audience') {
                    $out['rt_audience'] = (int) round($value * 10);
                } else {
                    $out['rt_critic'] = (int) round($value * 10);
                }
            }
        }
        return $out;
    }

    /**
     * Intro / credits presence parsed from an item's `Marker[]` children.
     *
     * Call this only on a response fetched with `includeMarkers=1`. Plex omits `Marker[]`
     * unless asked, so on any other payload every episode reads as having no markers and
     * `has_intro_marker` and `has_credits_marker` end up entirely NULL.
     *
     * On a marker-enabled response the absence of a type is information, because that
     * episode has no intro. The return is therefore plain bools rather than nulls, so after
     * an enrichment pass those two columns are answered.
     *
     * @param array<array-key, mixed> $item
     * @return array{intro: bool, credits: bool}
     */
    public static function extractMarkers(array $item): array
    {
        $out = ['intro' => false, 'credits' => false];
        $markers = $item['Marker'] ?? null;
        if (!is_array($markers)) {
            return $out;
        }
        foreach ($markers as $marker) {
            if (!is_array($marker)) {
                continue;
            }
            $type = strtolower(trim(Cast::toString($marker['type'] ?? '')));
            if ($type === 'intro') {
                $out['intro'] = true;
            } elseif ($type === 'credits') {
                $out['credits'] = true;
            }
        }
        return $out;
    }

    /**
     * Converts a Plex unix-epoch-seconds attribute to a canonical datetime string, or null
     * when it is absent or not positive.
     */
    public static function epoch(mixed $value): ?string
    {
        $ts = Cast::toIntOrNull($value);
        if ($ts === null || $ts <= 0) {
            return null;
        }
        return DbClock::fromTimestamp($ts);
    }

    /**
     * Maps a movie or show item to its `mediaserver_titles` row.
     *
     * @param array<array-key, mixed> $item
     * @return MediaServerTitleData
     */
    public static function titleData(array $item, ?string $libraryId): array
    {
        $ids = self::extractExternalIds($item);
        $ratings = self::extractRatings($item);
        $order = self::episodeOrder($item);

        return [
            'artwork_flags'           => self::artworkFlags($item),
            'remote_id'               => (string) Cast::toInt($item['ratingKey'] ?? 0),
            'guid'                    => ($item['guid'] ?? '') !== '' ? Cast::toString($item['guid']) : null,
            'slug'                    => ($item['slug'] ?? '') !== '' ? Cast::toString($item['slug']) : null,
            'remote_library_id'       => $libraryId,
            'library_type'            => self::titleKind($item['type'] ?? null),
            'tmdb_id'                 => $ids['tmdb_id'],
            'tvdb_id'                 => $ids['tvdb_id'],
            'imdb_id'                 => $ids['imdb_id'],
            'title'                   => ($item['title'] ?? '') !== '' ? Cast::toString($item['title']) : null,
            'title_sort'              => ($item['titleSort'] ?? '') !== '' ? Cast::toString($item['titleSort']) : null,
            'original_title'          => ($item['originalTitle'] ?? '') !== '' ? Cast::toString($item['originalTitle']) : null,
            'studio'                  => ($item['studio'] ?? '') !== '' ? Cast::toString($item['studio']) : null,
            'content_rating'          => ($item['contentRating'] ?? '') !== '' ? Cast::toString($item['contentRating']) : null,
            'year'                    => Cast::toIntOrNull($item['year'] ?? null),
            'originally_available_at' => ($item['originallyAvailableAt'] ?? '') !== '' ? Cast::toString($item['originallyAvailableAt']) : null,
            'summary'                 => ($item['summary'] ?? '') !== '' ? Cast::toString($item['summary']) : null,
            'tagline'                 => ($item['tagline'] ?? '') !== '' ? Cast::toString($item['tagline']) : null,
            'rating_critic'           => Cast::toFloatOrNull($item['rating'] ?? null),
            'rating_audience'         => Cast::toFloatOrNull($item['audienceRating'] ?? null),
            'rating_imdb'             => $ratings['imdb'],
            'rating_tmdb'             => $ratings['tmdb'],
            'rating_rt_critic'        => $ratings['rt_critic'],
            'rating_rt_audience'      => $ratings['rt_audience'],
            'genres'                  => self::tagNames($item, 'Genre'),
            'labels'                  => self::tagNames($item, 'Label'),
            'collections'             => self::tagNames($item, 'Collection'),
            'leaf_count'              => Cast::toIntOrNull($item['leafCount'] ?? null),
            'child_count'             => Cast::toIntOrNull($item['childCount'] ?? null),
            'has_trailer'             => isset($item['primaryExtraKey']) ? true : null,
            'remote_added_at'         => self::epoch($item['addedAt'] ?? null),
            'remote_updated_at'       => self::epoch($item['updatedAt'] ?? null),
            'keeps_episode_order'     => $order === null,
            ...$order ?? self::NO_EPISODE_ORDER,
        ];
    }

    /**
     * The episode order a show sets for itself, from the `Preferences` of an item fetched with
     * `includePreferences=1`, or null when the item carries none, which says nothing.
     *
     * The `showOrdering` setting holds the order's id, an open list: `tmdbAiring`,
     * `tmdbGroup-<id>` for a TMDB episode group, and an id per TheTVDB order, such as
     * `tvdbStreaming`. A show no one refreshed answers `aired`, `absolute` or `dvd` alone. An
     * empty value follows the library, and every field but the list is null. `enumValues` names
     * each order the show offers as `id:name`, joined by `|`, and one id carries different names on
     * different shows. The item's own `showOrdering` attribute is never read, because a change made
     * through another library leaves it stale. Measured on 2026-11-23, Plex 1.43.5.
     *
     * @param array<array-key, mixed> $item
     * @return MediaServerShowOrder|null
     */
    public static function episodeOrder(array $item): ?array
    {
        $preferences = $item['Preferences'] ?? null;
        if (!is_array($preferences)) {
            return null;
        }
        $id = '';
        $names = '';
        foreach (Cast::toList($preferences['Setting'] ?? null) as $setting) {
            if (is_array($setting) && ($setting['id'] ?? null) === 'showOrdering') {
                $id = trim(Cast::toString($setting['value'] ?? ''));
                $names = Cast::toString($setting['enumValues'] ?? '');
            }
        }
        $name = '';
        $offered = [];
        foreach (explode('|', $names) as $choice) {
            [$choiceId, $choiceName] = [...explode(':', $choice, 2), ''];
            if (trim($choiceId) !== '') {
                $offered[] = self::showOrder($choiceId, $choiceName);
            }
            if ($choiceId === $id) {
                $name = self::showOrder($choiceId, $choiceName)->name;
            }
        }
        $list = ShowOrder::listJson($offered);
        if ($id === '') {
            return ['remote_episode_orders_json' => $list] + self::NO_EPISODE_ORDER;
        }
        $order = match (strtolower($id)) {
            'tmdbairing', 'tvdbairing', 'aired' => EpisodeOrder::Aired,
            'tvdbabsolute', 'absolute'          => EpisodeOrder::Absolute,
            'tvdbdvd', 'dvd'                    => EpisodeOrder::Dvd,
            default                             => EpisodeOrder::Alternate,
        };
        $group = str_starts_with($id, self::TMDB_GROUP_PREFIX) ? substr($id, strlen(self::TMDB_GROUP_PREFIX)) : '';

        return [
            'episode_order'             => $order->value,
            'episode_order_group'       => $group !== '' ? $group : null,
            'remote_episode_order'      => $id,
            'remote_episode_order_name' => $name !== '' ? $name : $id,
            'remote_episode_orders_json' => $list,
        ];
    }

    /** TMDB's order an order id names: `aired`, an episode group's id, or '' for another provider's. */
    /**
     * One order of a show's `enumValues`, its id and its name. A Plex signed in to plex.tv names
     * an order it no longer offers "Deprecated - TheTVDB (Aired)", so the order keeps its own name
     * and carries the mark instead, which every view says apart from the name. Seen on Plex 1.43
     * on 2026-12-05.
     */
    public static function showOrder(string $id, string $name): ShowOrder
    {
        $id = trim($id);
        $name = trim($name);
        $own = trim((string) preg_replace('/\ADeprecated\s*[-\x{2013}\x{2014}:]\s*/iu', '', $name));

        return new ShowOrder($id, $own !== '' ? $own : $id, self::tmdbOrder($id), $own !== $name);
    }

    public static function tmdbOrder(string $id): string
    {
        return match (true) {
            strtolower($id) === 'tmdbairing' => EpisodeOrder::Aired->value,
            str_starts_with($id, self::TMDB_GROUP_PREFIX) => substr($id, strlen(self::TMDB_GROUP_PREFIX)),
            default => '',
        };
    }

    /**
     * The `library_type` a title row stores for a Plex item type, which is the title kind of
     * the item's {@see MediaKind}. Plex calls a series a `show`. Null for a type that is no
     * title.
     */
    public static function titleKind(mixed $type): ?string
    {
        $kind = match (strtolower(Cast::toString($type))) {
            'movie' => MediaKind::Movie,
            'show'  => MediaKind::Series,
            'album' => MediaKind::Music,
            default => null,
        };

        return $kind?->titleKind();
    }

    /**
     * Maps a type 9 album to the `mediaserver_titles` row of the album's canonical title.
     *
     * An album carries no tmdb, tvdb or imdb ids, no critic or audience ratings and no
     * Label or Collection arrays. Its artist rides on `parentTitle` and `parentRatingKey`,
     * denormalized into `artist_title` and `artist_remote_id`, so the precedence merge
     * sources `media_titles.artist` without an artist row. Genres come from the artist
     * level, supplied by the caller, because album listings omit `Genre[]`.
     *
     * @param array<array-key, mixed> $album
     * @param list<string> $genres artist-level genre names
     * @return MediaServerTitleData
     */
    public static function albumTitleData(array $album, array $genres, ?string $libraryId): array
    {
        return [
            'artwork_flags'           => self::artworkFlags($album),
            'remote_id'               => (string) Cast::toInt($album['ratingKey'] ?? 0),
            'guid'                    => ($album['guid'] ?? '') !== '' ? Cast::toString($album['guid']) : null,
            'slug'                    => null,
            'remote_library_id'       => $libraryId,
            'library_type'            => self::titleKind($album['type'] ?? null),
            'tmdb_id'                 => null,
            'tvdb_id'                 => null,
            'imdb_id'                 => null,
            'title'                   => ($album['title'] ?? '') !== '' ? Cast::toString($album['title']) : null,
            'title_sort'              => ($album['titleSort'] ?? '') !== '' ? Cast::toString($album['titleSort']) : null,
            'original_title'          => null,
            'studio'                  => ($album['studio'] ?? '') !== '' ? Cast::toString($album['studio']) : null,
            'content_rating'          => null,
            'year'                    => Cast::toIntOrNull($album['year'] ?? null),
            'originally_available_at' => ($album['originallyAvailableAt'] ?? '') !== '' ? Cast::toString($album['originallyAvailableAt']) : null,
            'summary'                 => ($album['summary'] ?? '') !== '' ? Cast::toString($album['summary']) : null,
            'tagline'                 => null,
            'rating_critic'           => null,
            'rating_audience'         => null,
            'rating_imdb'             => null,
            'rating_tmdb'             => null,
            'rating_rt_critic'        => null,
            'rating_rt_audience'      => null,
            'genres'                  => $genres,
            'labels'                  => [],
            'collections'             => [],
            'leaf_count'              => Cast::toIntOrNull($album['leafCount'] ?? null),
            'child_count'             => null,
            'has_trailer'             => null,
            'artist_title'            => ($album['parentTitle'] ?? '') !== '' ? Cast::toString($album['parentTitle']) : null,
            'artist_remote_id'        => self::remoteId($album['parentRatingKey'] ?? null),
            'remote_added_at'         => self::epoch($album['addedAt'] ?? null),
            'remote_updated_at'       => self::epoch($album['updatedAt'] ?? null),
            'keeps_episode_order'     => false,
            ...self::NO_EPISODE_ORDER,
        ];
    }

    /**
     * Maps the artwork attributes a section listing carries.
     *
     * Measured against 614 show and 1,822 album listing and detail pairs: thumb and art
     * match exactly. The banner follows its own attribute as they do. On 2026-11-15 the live
     * Plex answered 404 for the banner of all 120 sampled shows and movies, none of which
     * carried the attribute, so claiming a banner it lacks only sends every page to a 404.
     *
     * @param array<array-key, mixed> $item
     */
    public static function artworkFlags(array $item): int
    {
        return ArtworkFlags::fromPlexAttributes(
            Cast::toString($item['thumb'] ?? '') !== '',
            Cast::toString($item['art'] ?? '') !== '',
            Cast::toString($item['banner'] ?? '') !== '',
        );
    }

    /**
     * Maps a season or album group to its `mediaserver_volumes` row.
     *
     * @param array<array-key, mixed> $group
     * @return MediaServerVolumeData
     */
    public static function volumeData(int $groupKey, array $group, ?string $libraryId): array
    {
        return [
            'remote_id'         => (string) $groupKey,
            'remote_library_id' => $libraryId,
            'guid'              => ($group['guid'] ?? '') !== '' ? Cast::toString($group['guid']) : null,
            'volume_number'     => Cast::toIntOrNull($group['index'] ?? null),
            'title'             => ($group['title'] ?? '') !== '' ? Cast::toString($group['title']) : null,
            'summary'           => ($group['summary'] ?? '') !== '' ? Cast::toString($group['summary']) : null,
            'remote_added_at'   => self::epoch($group['addedAt'] ?? null),
            'remote_updated_at' => self::epoch($group['updatedAt'] ?? null),
        ];
    }

    /**
     * Maps an episode or track leaf to its `mediaserver_entries` row. A track's disc
     * number rides on `parentIndex`, because Plex has no disc object. An episode Plex has not
     * matched has a `local://` GUID and keeps the ids of the match it lost, so it stores none.
     *
     * @param array<array-key, mixed> $leaf
     * @return MediaServerEntryData
     */
    public static function entryData(array $leaf, ?string $libraryId): array
    {
        $guid = Cast::toString($leaf['guid'] ?? '');
        $ids = self::extractExternalIds(str_starts_with($guid, 'local://') ? [] : $leaf, isEntry: true);

        return [
            'remote_id'               => (string) Cast::toInt($leaf['ratingKey'] ?? 0),
            'remote_library_id'       => $libraryId,
            'guid'                    => $guid !== '' ? $guid : null,
            'tmdb_id'                 => $ids['tmdb_id'],
            'tvdb_id'                 => $ids['tvdb_id'],
            'imdb_id'                 => $ids['imdb_id'],
            'title'                   => ($leaf['title'] ?? '') !== '' ? Cast::toString($leaf['title']) : null,
            'group_number'            => Cast::toIntOrNull($leaf['parentIndex'] ?? null),
            'member_number'           => Cast::toIntOrNull($leaf['index'] ?? null),
            'originally_available_at' => ($leaf['originallyAvailableAt'] ?? '') !== '' ? Cast::toString($leaf['originallyAvailableAt']) : null,
            'rating_audience'         => Cast::toFloatOrNull($leaf['audienceRating'] ?? null),
            'summary'                 => ($leaf['summary'] ?? '') !== '' ? Cast::toString($leaf['summary']) : null,
            'chapter_source'          => ($leaf['chapterSource'] ?? '') !== '' ? Cast::toString($leaf['chapterSource']) : null,
            'remote_added_at'         => self::epoch($leaf['addedAt'] ?? null),
            'remote_updated_at'       => self::epoch($leaf['updatedAt'] ?? null),
        ];
    }

    /**
     * Every `Media/Part` of an item as a remote file path and its `mediaserver_files` row.
     *
     * `editionTitle` is an item-level attribute, such as "Director's Cut", and never a Part
     * one, so the caller passes it. `remote_added_at` and `remote_updated_at` are item-level
     * for the same reason: the `Media` and `Part` objects carry no timestamp, so a file's
     * Plex-side times are its owning item's.
     *
     * `file_exists` and `file_accessible` stay null on a listing, because listing routes
     * never carry them and Plex ignores `checkFiles=1` there. The enrichment pass fills them.
     * Plex sends `hasThumbnail` only on a part that has preview thumbnails, so a part without
     * them stores a null `has_preview_thumbnails`, which a reader takes as none.
     *
     * @param array<array-key, mixed> $item the movie, episode or track the parts hang off
     * @return list<array{path: string, data: MediaServerFileData}>
     */
    public static function files(array $item, ?string $editionTitle, ?string $libraryId): array
    {
        $ratingKey = Cast::toInt($item['ratingKey'] ?? 0);
        $files = [];
        foreach (self::parts($item) as $part) {
            $files[] = [
                'path' => Cast::toString($part['file'] ?? ''),
                'data' => [
                    'remote_id'              => (string) $ratingKey,
                    'remote_media_id'        => self::remoteId($part['__media_id'] ?? null),
                    'remote_file_id'         => (string) Cast::toInt($part['id'] ?? 0),
                    'remote_library_id'      => $libraryId,
                    'edition_title'          => ($editionTitle ?? '') !== '' ? $editionTitle : null,
                    'file_exists'            => isset($part['exists']) ? (bool) $part['exists'] : null,
                    'file_accessible'        => isset($part['accessible']) ? (bool) $part['accessible'] : null,
                    'has_preview_thumbnails' => isset($part['hasThumbnail']) ? Cast::toString($part['hasThumbnail']) === '1' : null,
                    'remote_added_at'        => self::epoch($item['addedAt'] ?? null),
                    'remote_updated_at'      => self::epoch($item['updatedAt'] ?? null),
                ],
            ];
        }

        return $files;
    }

    /**
     * Every `Part` under an item's `Media[]`, each carrying its parent media id as
     * `__media_id`.
     *
     * @param array<array-key, mixed> $item
     * @return list<array<array-key, mixed>>
     */
    public static function parts(array $item): array
    {
        $parts = [];
        $mediaList = $item['Media'] ?? null;
        if (!is_array($mediaList)) {
            return $parts;
        }
        foreach ($mediaList as $media) {
            if (!is_array($media)) {
                continue;
            }
            $mediaId = Cast::toIntOrNull($media['id'] ?? null);
            $partList = $media['Part'] ?? null;
            if (!is_array($partList)) {
                continue;
            }
            foreach ($partList as $part) {
                if (is_array($part)) {
                    $part['__media_id'] = $mediaId;
                    $parts[] = $part;
                }
            }
        }
        return $parts;
    }

    /**
     * The item-level `editionTitle` of a movie or leaf, or null when it is absent or blank.
     *
     * @param array<array-key, mixed> $item
     */
    public static function editionTitle(array $item): ?string
    {
        $edition = Cast::toString($item['editionTitle'] ?? '');
        return $edition !== '' ? $edition : null;
    }

    /**
     * De-duplicated names of a child tag array, meaning `Genre`, `Label` or `Collection`.
     *
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    public static function tagNames(array $item, string $key): array
    {
        $names = [];
        $list = $item[$key] ?? null;
        if (!is_array($list)) {
            return $names;
        }
        foreach ($list as $entry) {
            $name = is_array($entry) ? trim(Cast::toString($entry['tag'] ?? '')) : '';
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * A tag id to name map for a child tag array, for the label and collection lookups.
     *
     * @param array<array-key, mixed> $item
     * @return array<int, string>
     */
    public static function tagIdNames(array $item, string $key): array
    {
        $out = [];
        $list = $item[$key] ?? null;
        if (!is_array($list)) {
            return $out;
        }
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = Cast::toInt($entry['id'] ?? 0);
            $name = trim(Cast::toString($entry['tag'] ?? ''));
            if ($id > 0 && $name !== '') {
                $out[$id] = $name;
            }
        }
        return $out;
    }

    /**
     * A Plex integer id in the TEXT shape the satellites store, or null when absent. A zero
     * or absent id stays null rather than becoming the string `'0'`, which would read as a
     * real id.
     */
    public static function remoteId(mixed $value): ?string
    {
        $id = Cast::toIntOrNull($value);

        return $id !== null && $id > 0 ? (string) $id : null;
    }
}
