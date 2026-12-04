<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Connections\Registry\ConnectionTypes;
use App\MediaServer\MediaServerService;

/**
 * The single owner of the catalog's media-server column groups.
 *
 * A hard-coded catalog spells each group's key, label, backing table, SQL alias and column
 * list out once in {@see \App\MediaTable\Fields\MediaColumnReferenceCatalog}, again in
 * {@see \App\MediaTable\Fields\MediaTableMetadata}, again as flags and join blocks in
 * {@see \App\Web\Query\MediaTableQueryBuilder}, and again as an alias map in
 * {@see \App\Web\Query\FilterConditionBuilder}. Four `plex_*` groups written that way
 * triple when Jellyfin and Emby arrive.
 *
 * The group set is therefore generated from the four grains below and the
 * {@see MediaServerService} of each media server type. Every consumer asks this class for the
 * key, label, table or alias rather than writing one out, so a new media server type gets its
 * groups from its descriptor.
 *
 * A group such as `plex_title` or `jellyfin_entry` is the winning-row subquery with
 * `AND service = '<service>'` baked in. These let a user put a Plex title's year beside a
 * Jellyfin title's year. They are offered only for services that have an enabled connection;
 * see {@see \App\Web\Services\MediaServerGroupVisibility}. Every group reads the same
 * physical `mediaserver_*` tables and exposes the same columns, which is why
 * {@see columnsFor()} is keyed on the grain alone. Plex's groups add the Not Sent by Tabularr
 * columns, which name what the Tabularr Metadata Provider leaves out and read no satellite
 * row, so {@see columnsOf()} gives a service's whole list.
 *
 * There is no cross-service media-server group. Four unified `mediaserver_*` groups, taking
 * the winning row across all services ranked by `metadata.source_precedence`, were removed
 * on 2026-08-06 after measurement against the reference library, because they sit between the two
 * useful positions and hold neither.
 *
 * They pick a whole row rather than a field, so they never fill a gap from a
 * lower-precedence server. Where Plex was NULL and Jellyfin or Emby had a value, the unified
 * group showed NULL anyway, across 20,000 titles for `original_title` alone.
 *
 * The best available value across every source is what the canonical merge writes into
 * `media_titles`, per field and in precedence order, including Servarr and mediainfo. That
 * is the plain `title` group, and it is better at this job.
 *
 * What remained was whichever server ranks highest and has a row, which on a library where
 * one server is a superset is that server's group under another name: the unified group
 * matched `plex_title` for all but a few of 13,800 titles.
 *
 * Libraries split across servers with no overlap is the case that would justify them, and
 * the answer there is a per-field COALESCE across services rather than a whole-row winner.
 *
 * Everything here is a fold over compile-time constants and the connection type descriptors,
 * which come from code and are identical on every boot.
 * {@see \App\MediaTable\Fields\MediaColumnReferenceCatalog} consumes it and memoizes its catalog
 * for the life of the worker process, held to that by
 * {@see \Tests\PHPStan\Rules\ConstantFoldedCatalogMustStayPureRule}, so this class must
 * never grow a config, settings, database, clock or request read. Every group is scoped to
 * one service, so nothing here depends on `metadata.source_precedence`, which ranks sources
 * for the canonical merge alone.
 */
final class MediaServerColumnGroups
{
    /**
     * The four satellite grains, in catalog display order.
     *
     * `alias` is the per-grain suffix appended to a service's alias stem, the descriptor's
     * `tableAlias`, so Plex's title grain is `pt` and its volume grain `pvo`.
     *
     * @var array<string, array{table: string, label: string, alias: string}>
     */
    private const array GRAINS = [
        'title'  => ['table' => 'mediaserver_titles',  'label' => 'Title',            'alias' => 't'],
        'volume' => ['table' => 'mediaserver_volumes', 'label' => 'Season / Disc',    'alias' => 'vo'],
        'entry'  => ['table' => 'mediaserver_entries', 'label' => 'Episode / Track',  'alias' => 'e'],
        'file'   => ['table' => 'mediaserver_files',   'label' => 'File',             'alias' => 'f'],
    ];

    /**
     * The value of a title group's `linked` presence field for a title with an item of that
     * server that matched another work, see {@see MediaServerAnotherWork}.
     */
    public const string ANOTHER_WORK = 'another_work';

    /**
     * Field keys each grain exposes, shared by every service's group. They are views over
     * the same table, so a field that exists for one service exists for all, and a field only
     * one service fills is blank for the others, as `mediamanager_titles` does it. The one
     * exception is a field that reads no satellite column, which {@see serviceColumnsOf()} gives
     * the service it belongs to. A field reads the column
     * {@see \App\MediaTable\Fields\MediaFieldColumns} names for the grain's table.
     *
     * `library_title` on the title and file grains is a pseudo-column. It lists every
     * library of the title or file from `mediaserver_libraries`, see
     * {@see MediaServerWinningRow::titleLibrariesSubquery()}. `artist_title` and
     * `artist_remote_id` are the album-artist claim that feeds the canonical artist merge,
     * kept queryable on their own the way `mediamanager_title` exposes its own `artist_title`.
     *
     * @var array<string, string[]>
     */
    private const array GRAIN_COLUMNS = [
        'title'  => ['library_title', 'title', 'guid', 'remote_id', 'title_sort', 'original_title', 'artist_title', 'artist_remote_id', 'studio', 'content_rating', 'year', 'originally_available_at', 'summary', 'tagline', 'rating_critic', 'rating_audience', 'rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'genres', 'labels', 'collections', 'leaf_count', 'child_count', 'has_trailer', 'episode_order', 'remote_added_at'],
        'volume' => ['guid', 'volume_number', 'title', 'summary', 'remote_added_at'],
        'entry'  => ['guid', 'tvdb_id', 'tmdb_id', 'imdb_id', 'title', 'volume_number', 'entry_number', 'originally_available_at', 'rating_audience', 'summary', 'has_intro_marker', 'has_credits_marker', 'chapter_source', 'shown_episode', 'remote_added_at'],
        'file'   => ['library_title', 'edition_title', 'remote_id', 'file_exists', 'file_accessible', 'has_preview_thumbnails'],
    ];

    /**
     * The name of the column that says how a server shows a file wrong. It differs from each of its
     * values, so a rule reads `Episode Match = "Shows Another Episode"`. Its field key stays `shown_episode`.
     */
    public const string SHOWN_EPISODE_COLUMN = 'Episode Match';

    /**
     * The name the builders give each way a server shows a file wrong, keyed by its stored value.
     *
     * @return array<string, string>
     */
    public static function shownEpisodeLabels(): array
    {
        return ['another' => 'Shows Another Episode', 'unmatched' => 'Not Matched'];
    }

    /**
     * The grain keys in catalog display order.
     *
     * @return list<string>
     */
    public static function grains(): array
    {
        return array_keys(self::GRAINS);
    }

    /** @return string[] The field keys every service's group of one grain has, or empty for an unknown grain. */
    public static function columnsFor(string $grain): array
    {
        return self::GRAIN_COLUMNS[$grain] ?? [];
    }

    /** @return string[] The field keys of one service's group of one grain: the shared ones, then its own. */
    public static function columnsOf(MediaServerService $service, string $grain): array
    {
        return [...self::columnsFor($grain), ...self::serviceColumnsOf($service, $grain)];
    }

    /**
     * The field keys only this service's group of one grain has, which its descriptor names, such
     * as Plex's Not Sent by Tabularr columns of {@see \App\MediaTable\Fields\PlexNotSentFields}.
     *
     * @return list<string>
     */
    public static function serviceColumnsOf(MediaServerService $service, string $grain): array
    {
        return ConnectionTypes::find($service->value)->ownGroupFields[$grain] ?? [];
    }

    /** The catalog group key for a service and grain: `plex_title`, `jellyfin_entry`, … */
    public static function groupKey(MediaServerService $service, string $grain): string
    {
        return $service->value . '_' . $grain;
    }

    /**
     * The SQL alias for a group's satellite row: `pt` for Plex titles, `jvo` for Jellyfin
     * volumes, `ebe` for Emby entries, and so on.
     */
    public static function alias(MediaServerService $service, string $grain): string
    {
        $stem = $service->tableAlias();
        $suffix = self::GRAINS[$grain]['alias'] ?? '';

        return $stem === '' || $suffix === '' ? '' : $stem . $suffix;
    }

    /** The physical table behind a grain. */
    public static function tableFor(string $grain): string
    {
        return self::GRAINS[$grain]['table'] ?? '';
    }

    /**
     * The group heading a reader sees, such as "Plex Title", "Jellyfin Season / Disc" or
     * "Emby File". The column builder and the filter builder share it, and a consistency
     * test asserts they are equal, which generating both from here is what secures.
     */
    public static function label(MediaServerService $service, string $grain): string
    {
        $grainLabel = self::GRAINS[$grain]['label'] ?? '';
        if ($grainLabel === '') {
            return '';
        }

        return $service->label() . ' ' . $grainLabel;
    }

    /**
     * Splits a catalog group key back into its service and grain, or null when the key
     * is not a media-server group.
     *
     * @return array{service: MediaServerService, grain: string}|null
     */
    public static function parse(string $groupKey): ?array
    {
        $underscore = strpos($groupKey, '_');
        if ($underscore === false) {
            return null;
        }

        $grain = substr($groupKey, $underscore + 1);
        if (!isset(self::GRAINS[$grain])) {
            return null;
        }

        $service = MediaServerService::tryFrom(substr($groupKey, 0, $underscore));

        return $service === null ? null : ['service' => $service, 'grain' => $grain];
    }

    /**
     * Every group key this class owns, in catalog order: each service's four grains, in
     * the order of the connection types.
     *
     * A consumer that needs a map from group to something folds over this, so a new media
     * server type reaches every one of them without an edit. Coverage
     * tests enumerate this live registry rather than a copied list, because a fence anchored
     * on a copy never fires.
     *
     * @return list<array{key: string, service: MediaServerService, grain: string}>
     */
    public static function allGroups(): array
    {
        $groups = [];
        foreach (MediaServerService::cases() as $service) {
            foreach (self::grains() as $grain) {
                $groups[] = ['key' => self::groupKey($service, $grain), 'service' => $service, 'grain' => $grain];
            }
        }

        return $groups;
    }
}
