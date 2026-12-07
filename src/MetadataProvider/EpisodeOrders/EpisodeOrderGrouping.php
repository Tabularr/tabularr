<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * The one statement that puts each series with files into its group of Metadata Matches'
 * Episode Matching area, first rule wins, which {@see EpisodeOrderGroupStore} runs for the series owed a
 * new grouping and a page of a group runs for the rows it shows. See docs/METADATA_PROVIDERS.md
 * "The Episode Matching area".
 *
 * A change to the rules changes what every stored group should be, so it comes with a schema
 * step that marks every series as owed, and `cache_episode_order_groups` names each table and
 * column the rules read in the triggers of {@see \App\Core\Database\Schema\CurrentSchema::episodeOrderGroupStatements()},
 * which a rule that reads a new one adds to.
 */
final class EpisodeOrderGrouping
{
    /** The groups the statement gives, as `grp`. Metadata Matches names each one in `EpisodeOrderGroup`. */
    public const array GROUPS = ['hidden', 'not', 'unmatched', 'unfetched', 'uncounted', 'fits', 'switch', 'ended', 'needs'];

    /**
     * Every series with files and its group, first rule wins, narrowed by `$where`, a condition
     * on `mt` that starts with ` AND `. `p` and `v` are the rows the episode map reads, the lowest
     * connection that holds episodes. `ms` is the item of a media server that offers episode
     * orders, which Plex alone does, and `library_episode_order` the order of its library, which its
     * series follow when they set none. A series is left on TheTVDB only where TheTVDB's episodes fit
     * its files and the server's ids could show one wrong and show none. Whether a server shows
     * one of its files wrong is asked of the series alone, through its entries, so grouping a few
     * series reads only theirs.
     *
     * `$where` is literal SQL over bound values, never a value.
     */
    public static function sql(string $where = ''): string
    {
        $fits = 'o.media_title_id = mt.id AND o.service = :tmdb AND o.at_number > 0 AND o.at_another = 0 AND o.needs_review = 0 AND o.without_match = 0';

        return "SELECT mt.id, mt.title, mt.release_year, mt.title_path, d.status,
                       p.connection_id, p.episode_order, p.episode_order_name, p.episode_order_request, p.episode_order_source, p.episode_order_fell_back, p.episodes_fit, p.episodes_at_number, p.episodes_at_another, p.episodes_without_match, p.episodes_to_review,
                       p.newest_episode_fits, p.episode_lists_fetched_at, p.provider_id AS tmdb_provider_id, p.episodes_fetched_at,
                       v.episode_order AS tvdb_order, v.episode_order_name AS tvdb_order_name, v.provider_id AS tvdb_provider_id, v.episodes_fit AS tvdb_fit,
                       v.episodes_at_number AS tvdb_at_number, v.episodes_at_another AS tvdb_at_another, v.episodes_without_match AS tvdb_without_match, v.episodes_to_review AS tvdb_to_review, v.order_randomized AS tvdb_randomized,
                       COALESCE(p.failure, p.episodes_failure) AS fetch_failure, c.not_on_provider_at,
                       ms.remote_episode_order, ms.remote_episode_order_name, ms.remote_episode_orders_json, ms.episode_order_read_at, ms.service AS server_service,
                       (SELECT l.episode_order FROM mediaserver_libraries l WHERE l.connection_id = ms.connection_id AND l.remote_library_id = ms.remote_library_id) AS library_episode_order,
                       CASE
                           WHEN c.episode_orders_hidden_at IS NOT NULL THEN 'hidden'
                           WHEN p.episodes_fetched_at IS NULL AND c.not_on_provider_at IS NOT NULL THEN 'not'
                           WHEN p.id IS NULL THEN 'unmatched'
                           WHEN p.episodes_fetched_at IS NULL THEN 'unfetched'
                           WHEN NOT EXISTS (SELECT 1 FROM metadataprovider_entries e WHERE e.media_title_id = mt.id AND e.connection_id = p.connection_id) THEN 'not'
                           WHEN p.episodes_fit IS NULL THEN 'uncounted'
                           WHEN (p.episode_order = 'aired' AND p.episodes_fit = 1)
                                OR EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE " . $fits . " AND ((o.episode_order = 'aired' AND o.order_id = '') OR o.order_id = ms.episode_order_group)) THEN 'fits'
                           WHEN p.episodes_fit = 1 OR EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE " . $fits . ") THEN 'switch'
                           WHEN d.status = 'ended' AND ms.id IS NOT NULL AND EXISTS (SELECT 1 FROM connections c WHERE c.id = ms.connection_id AND " . ShownEpisodeRepository::JUDGED . ") AND v.episodes_fit = 1
                                AND NOT EXISTS (SELECT 1 FROM media_entries wme CROSS JOIN mediaserver_entries wse ON wse.media_entry_id = wme.id AND wse.shown_episode IS NOT NULL
                                                  JOIN connections c ON c.id = wse.connection_id AND " . ShownEpisodeRepository::JUDGED . "
                                                 WHERE wme.media_title_id = mt.id)
                                AND NOT EXISTS (SELECT 1 FROM mediaserver_titles x WHERE x.media_title_id = mt.id AND x.remote_episode_order LIKE 'tmdb%'" . MediaServerWinningRow::inUsePredicate('x') . ")
                                AND EXISTS (SELECT 1 FROM media_entries me JOIN mediaserver_entries se ON se.media_entry_id = me.id AND se.connection_id = ms.connection_id" . MediaServerWinningRow::inUsePredicate('se') . "
                                             WHERE me.media_title_id = mt.id AND (se.tmdb_id IS NOT NULL OR se.tvdb_id IS NOT NULL)) THEN 'ended'
                           ELSE 'needs'
                       END AS grp
                  FROM media_titles mt
                  LEFT JOIN media_title_details d ON d.media_title_id = mt.id
                  LEFT JOIN metadataprovider_titles p ON p.id = " . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tmdb') . "
                  LEFT JOIN metadataprovider_titles v ON v.id = " . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tvdb') . "
                  LEFT JOIN mediaserver_titles ms ON ms.id = (SELECT x.id FROM mediaserver_titles x WHERE x.media_title_id = mt.id AND x.remote_episode_orders_json IS NOT NULL AND x.matched_another_work = 0" . MediaServerWinningRow::inUsePredicate('x') . " ORDER BY x.connection_id, x.id LIMIT 1)" . MediaServerWinningRow::inUsePredicate('ms') . "
                  LEFT JOIN metadataprovider_title_choices c ON c.media_title_id = mt.id AND c.service = :tmdb
                 WHERE mt.kind = :kind" . $where . '
                   AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL WHERE mi.media_title_id = mt.id)';
    }

    /**
     * The values {@see sql()} binds: the provider types of TMDB and TheTVDB and the title kind of a series.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function bindings(string $tmdb, string $tvdb): array
    {
        return [':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT], ':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]];
    }
}
