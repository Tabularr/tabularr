<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Core\Utils\Json;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * The one statement that puts each series with files into its group of Metadata Matches'
 * Episode Matching area, first rule wins, which {@see EpisodeOrderGroupStore} runs for the series owed a
 * new grouping and a page of a group runs for the rows it shows. See docs/METADATA_PROVIDERS.md
 * "The Episode Matching area".
 *
 * The rules read the rows of TMDB and TVDB alike and every media server alike, because the area
 * matches a series' files to episodes in whichever order fits them, of either provider.
 *
 * A change to the rules changes what every stored group should be, so it comes with a schema
 * step that marks every series as owed, and `cache_episode_order_groups` names each table and
 * column the rules read in the triggers of {@see \App\Core\Database\Schema\CurrentSchema::episodeOrderGroupStatements()},
 * which a rule that reads a new one adds to.
 */
final class EpisodeOrderGrouping
{
    /** The groups the statement gives, as `grp`. Metadata Matches names each one in `EpisodeOrderGroup`. */
    public const array GROUPS = ['hidden', 'not', 'unmatched', 'unfetched', 'uncounted', 'fits', 'switch', 'needs'];

    /**
     * Every series with files and its group, first rule wins, narrowed by `$where`, a condition
     * on `mt` that starts with ` AND `.
     *
     * `p` and `v` are the rows of TMDB and TVDB that the episode map reads, each from the lowest
     * connection that holds episodes, and `c` and `cv` the rows of a person's choices on each. A
     * provider holds the series' episodes when its row was fetched and lists at least one. A series
     * whose providers hold none is in Not Fetched while a row waits for its fetch, in No Episodes
     * when a provider lists none or a person marked the series as not on a provider, and in Missing
     * a Match when neither provider matched it.
     *
     * A series is Matched when the stored order of the row Tabularr numbers it by, which
     * {@see MetadataProviderNumberingRow} names, has every file at its episode number and no media
     * server whose rows Tabularr judges shows a file wrong, which leaves out a file a person hid
     * from Media Server Matching and a special, because no order fixes a special. Order Found holds a series that is not Matched but that an order
     * of either provider fits, the stored order of either row or any other order the provider
     * offers, because that order is not yet the one Tabularr numbers by or not yet the one each
     * media server shows. No Match holds the rest.
     *
     * Every media server is judged alike, Plex, Jellyfin, and Emby, through the files it shows
     * wrong, whatever order it shows the series in. `ms` is the first item of a server that shows a
     * series in an order chosen from a list, such as Plex, whose types `:order_list_servers` binds
     * as a JSON list. Jellyfin and Emby store the orders they offer too, but they take each episode's
     * number from its file, so a card shows them in columns of their own. `library_episode_order` is
     * the order of that item's library, which its series follow when they set none. The row of a
     * card reads both, and no rule does.
     *
     * `$where` is literal SQL over bound values, never a value.
     */
    public static function sql(string $where = ''): string
    {
        $holds = static fn(string $row): string => '(' . $row . '.episodes_fetched_at IS NOT NULL AND EXISTS (SELECT 1 FROM metadataprovider_entries e WHERE e.media_title_id = mt.id AND e.connection_id = ' . $row . '.connection_id))';
        $none = 'NOT ' . $holds('p') . ' AND NOT ' . $holds('v');
        $waits = static fn(string $row, string $choice): string => '(' . $row . '.id IS NOT NULL AND ' . $row . '.episodes_fetched_at IS NULL AND ' . $choice . '.not_on_provider_at IS NULL)';
        $byTvdb = MetadataProviderNumberingRow::byTvdbSql('p', 'v');
        $numbered = 'CASE WHEN ' . $byTvdb . ' THEN v.episodes_fit ELSE p.episodes_fit END = 1';
        // A special a server shows wrong keeps its series Matched, because no episode order counts a
        // special, so no order fixes it, and it is listed under Wrong Episodes.
        $shownWrong = 'EXISTS (SELECT 1 FROM media_entries wme CROSS JOIN mediaserver_entries wse ON wse.media_entry_id = wme.id AND wse.shown_episode IS NOT NULL AND wse.shown_episode_hidden_at IS NULL
                                 JOIN connections c ON c.id = wse.connection_id AND ' . ShownEpisodeRepository::JUDGED . '
                                 JOIN media_volumes wmv ON wmv.id = wme.media_volume_id AND wmv.number IS NOT 0
                                WHERE wme.media_title_id = mt.id)';
        $fits = 'o.media_title_id = mt.id AND ((o.service = :tmdb AND p.id IS NOT NULL) OR (o.service = :tvdb AND v.id IS NOT NULL))
                 AND o.at_number > 0 AND o.at_another = 0 AND o.needs_review = 0 AND o.without_match = 0';

        return "SELECT mt.id, mt.title, mt.release_year, mt.title_path, d.status,
                       p.connection_id, p.episode_order, p.episode_order_name, p.episode_order_request, p.episode_order_source, p.episode_order_fell_back, p.episodes_fit, p.episodes_at_number, p.episodes_at_another, p.episodes_at_special, p.episodes_without_match, p.episodes_to_review,
                       CASE WHEN " . $byTvdb . " THEN v.newest_episode_fits ELSE p.newest_episode_fits END AS newest_episode_fits, p.episode_lists_fetched_at, p.provider_id AS tmdb_provider_id, p.episodes_fetched_at,
                       v.episode_order AS tvdb_order, v.episode_order_name AS tvdb_order_name, v.provider_id AS tvdb_provider_id, v.episodes_fit AS tvdb_fit, v.episode_lists_fetched_at AS tvdb_lists_fetched_at,
                       v.episodes_at_number AS tvdb_at_number, v.episodes_at_another AS tvdb_at_another, v.episodes_at_special AS tvdb_at_special, v.episodes_without_match AS tvdb_without_match, v.episodes_to_review AS tvdb_to_review, v.order_randomized AS tvdb_randomized,
                       " . $byTvdb . " AS numbered_by_tvdb, v.episode_order_source AS tvdb_order_source, v.episode_order_request AS tvdb_order_request, v.episode_order_fell_back AS tvdb_order_fell_back,
                       COALESCE(p.failure, p.episodes_failure, v.failure, v.episodes_failure) AS fetch_failure, c.not_on_provider_at, cv.not_on_provider_at AS tvdb_not_on_provider_at,
                       ms.remote_episode_order, ms.remote_episode_order_name, ms.remote_episode_orders_json, ms.episode_order_read_at, ms.service AS server_service,
                       (SELECT l.episode_order FROM mediaserver_libraries l WHERE l.connection_id = ms.connection_id AND l.remote_library_id = ms.remote_library_id) AS library_episode_order,
                       CASE
                           WHEN c.episode_orders_hidden_at IS NOT NULL OR cv.episode_orders_hidden_at IS NOT NULL THEN 'hidden'
                           WHEN " . $none . ' AND (' . $waits('p', 'c') . ' OR ' . $waits('v', 'cv') . ") THEN 'unfetched'
                           WHEN " . $none . " AND (c.not_on_provider_at IS NOT NULL OR cv.not_on_provider_at IS NOT NULL OR p.episodes_fetched_at IS NOT NULL OR v.episodes_fetched_at IS NOT NULL) THEN 'not'
                           WHEN " . $none . " THEN 'unmatched'
                           WHEN p.episodes_fit IS NULL AND v.episodes_fit IS NULL THEN 'uncounted'
                           WHEN (" . $numbered . ') AND NOT ' . $shownWrong . " THEN 'fits'
                           WHEN p.episodes_fit = 1 OR v.episodes_fit = 1 OR EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE " . $fits . ") THEN 'switch'
                           ELSE 'needs'
                       END AS grp
                  FROM media_titles mt
                  LEFT JOIN media_title_details d ON d.media_title_id = mt.id
                  LEFT JOIN metadataprovider_titles p ON p.id = " . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tmdb') . '
                  LEFT JOIN metadataprovider_titles v ON v.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tvdb') . '
                  LEFT JOIN mediaserver_titles ms ON ms.id = (SELECT x.id FROM mediaserver_titles x WHERE x.media_title_id = mt.id AND x.service IN (SELECT value FROM json_each(:order_list_servers)) AND x.remote_episode_orders_json IS NOT NULL AND x.matched_another_work = 0' . MediaServerWinningRow::inUsePredicate('x') . ' ORDER BY x.connection_id, x.id LIMIT 1)' . MediaServerWinningRow::inUsePredicate('ms') . '
                  LEFT JOIN metadataprovider_title_choices c ON c.media_title_id = mt.id AND c.service = :tmdb
                  LEFT JOIN metadataprovider_title_choices cv ON cv.media_title_id = mt.id AND cv.service = :tvdb
                 WHERE mt.kind = :kind' . $where . '
                   AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL WHERE mi.media_title_id = mt.id)';
    }

    /**
     * The values {@see sql()} binds: the provider types of TMDB and TheTVDB, the title kind of a
     * series, and the types of the media servers whose item `ms` may be, which a caller that reads
     * no server column leaves empty.
     *
     * @param list<string> $orderListServers The media server types that show a series in an order chosen from a list.
     * @return array<string, array{0: string, 1: int}>
     */
    public static function bindings(string $tmdb, string $tvdb, array $orderListServers = []): array
    {
        return [
            ':tmdb' => [$tmdb, SQLITE3_TEXT],
            ':tvdb' => [$tvdb, SQLITE3_TEXT],
            ':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT],
            ':order_list_servers' => [Json::encodeValue(array_values($orderListServers)) ?? '[]', SQLITE3_TEXT],
        ];
    }
}
