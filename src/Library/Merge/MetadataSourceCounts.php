<?php

declare(strict_types=1);

namespace App\Library\Merge;

use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Json;

/**
 * How many of a title's descriptive fields each source won in its last merge, as
 * `media_title_details.metadata_sources_json` stores it: a JSON object such as
 * `{"radarr":14,"themoviedb":6,"plex":2}`, the source that won the most fields first.
 *
 * A media manager is stored under its own connection type, `radarr`, `sonarr`, or `lidarr`, rather
 * than as the `servarr` source the merge ranks, because a later manager of movies or series is a
 * source of its own to a reader. Every other source is stored under its {@see MetadataSource} value,
 * such as `plex`, `themoviedb`, `nfo`, or `mediainfo`. Sources that won as many fields stand in the
 * order the title merged with. The IDs are not counted, because they say which work a title is
 * rather than describe it, and neither are seasons and episodes, which merge in a step of their own.
 *
 * A media manager's details are its upstream's, so wherever a title's sources are named, in the detail
 * band, the Media Table's Metadata Sources column, and its filter, {@see withUpstreams()} names Sonarr's
 * TheTVDB, Radarr's TMDB, and Lidarr's MusicBrainz right after the manager, unless the title stores the
 * upstream itself. The stored value never holds an upstream the merge did not count.
 * See docs/METADATA_SOURCES.md "The sources a title's details came from".
 */
final class MetadataSourceCounts
{
    /** The fields the merge writes that no source is counted for, because each names the work. */
    public const array UNCOUNTED = [
        'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id',
        'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
    ];

    /**
     * The name a person reads for MusicBrainz, the source of Lidarr's details, which is no
     * connection type and no source of Metadata Priority. The NFO files and the file tags are named
     * as Metadata Priority names them, so a source has one name.
     */
    private const array NAMES = ['musicbrainz' => 'MusicBrainz'];

    private function __construct() {}

    /**
     * The name of a stored key as the band's Metadata line and the Metadata Sources column show it,
     * such as `Radarr`, `TMDB`, `TheTVDB`, or `File Tags`, or the key itself for one no source has.
     */
    public static function name(string $key): string
    {
        if ($key === MetadataSource::NFO || $key === MetadataSource::MEDIAINFO) {
            return MetadataSource::from($key)->label();
        }
        $type = ConnectionTypes::find($key);

        return self::NAMES[$key] ?? $type->attributionName ?? $type->label ?? $key;
    }

    /**
     * The name of every key a title's sources can be named by, in the shipped order of the sources,
     * each media manager in the place of the family, and then each manager's upstream that is no
     * source of its own, which is MusicBrainz.
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        $names = [];
        foreach (MetadataSource::cases() as $source) {
            foreach ($source->value === MetadataSource::SERVARR ? $source->connectionTypes() : [$source->value] as $key) {
                $names[$key] = self::name($key);
            }
        }
        foreach (ConnectionTypeCatalog::detailsSources() as $upstream) {
            $names[$upstream] ??= self::name($upstream);
        }

        return $names;
    }

    /**
     * The stored keys as a title's sources are named, with each media manager's upstream right after
     * the manager, such as `sonarr`, `thetvdb`, `plex` for the stored `sonarr`, `plex`. An upstream the
     * title stores keeps its own place, because it gave details of its own.
     *
     * @param list<string> $keys The stored keys in their stored order.
     * @return list<string>
     */
    public static function withUpstreams(array $keys): array
    {
        $upstreams = ConnectionTypeCatalog::detailsSources();
        $named = [];
        foreach ($keys as $key) {
            if (!in_array($key, $named, true)) {
                $named[] = $key;
            }
            $upstream = $upstreams[$key] ?? null;
            if ($upstream !== null && !in_array($upstream, $keys, true) && !in_array($upstream, $named, true)) {
                $named[] = $upstream;
            }
        }

        return $named;
    }

    /**
     * The stored keys that name `$key` among a title's sources: the key itself, and each media manager
     * whose upstream it is, so a filter on TheTVDB finds the titles whose details came from Sonarr.
     *
     * @return non-empty-list<string>
     */
    public static function keysNaming(string $key): array
    {
        $keys = [$key];
        foreach (ConnectionTypeCatalog::detailsSources() as $manager => $upstream) {
            if ($upstream === $key) {
                $keys[] = $manager;
            }
        }

        return $keys;
    }

    /**
     * The stored value for the fields each source won, or null when no source won a counted field.
     *
     * @param array<string, string> $winners Each canonical field and the {@see MetadataSource} value that won it.
     * @param list<string> $order The sources in the order the title merged with, the first first.
     * @param string $managerType The connection type of the title's media manager row, such as `radarr`.
     */
    public static function json(array $winners, array $order, string $managerType): ?string
    {
        $counts = [];
        foreach ($winners as $field => $source) {
            if (in_array($field, self::UNCOUNTED, true)) {
                continue;
            }
            $counts[$source] = ($counts[$source] ?? 0) + 1;
        }
        if ($counts === []) {
            return null;
        }
        $rank = array_flip(array_values(array_unique($order)));
        uksort($counts, static fn(string $a, string $b): int => [$counts[$b], $rank[$a] ?? PHP_INT_MAX, $a] <=> [$counts[$a], $rank[$b] ?? PHP_INT_MAX, $b]);
        $stored = [];
        foreach ($counts as $source => $count) {
            $stored[$source === MetadataSource::SERVARR && $managerType !== '' ? $managerType : $source] = $count;
        }

        return Json::encodeValue($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The stored value as each source's count in its stored order, with anything that is not a
     * source and a count left out, so a value written by hand or cut short reads as less rather
     * than failing a page.
     *
     * @return array<string, int>
     */
    public static function decode(mixed $stored): array
    {
        if (!is_string($stored) || $stored === '') {
            return [];
        }
        $decoded = Json::decodeValue($stored, $error);
        if ($error !== null || !is_array($decoded)) {
            return [];
        }
        $counts = [];
        foreach ($decoded as $source => $count) {
            if (is_string($source) && $source !== '' && is_int($count) && $count > 0) {
                $counts[$source] = $count;
            }
        }

        return $counts;
    }
}
