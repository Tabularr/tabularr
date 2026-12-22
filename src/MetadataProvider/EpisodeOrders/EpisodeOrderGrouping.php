<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Core\Utils\Json;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * The one statement that puts each series with files into its group of Metadata Matches'
 * Episode Matching area, first rule wins, which {@see EpisodeOrderGroupStore} runs for the series owed a
 * new grouping and a page of a group runs for the rows it shows. See docs/METADATA_PROVIDERS.md
 * "The Episode Matching area".
 *
 * The rules read the rows of TMDB and TVDB alike, because the area matches a series' files to
 * episodes in whichever order fits them, of either provider, and no rule reads what a media server
 * shows, which Media Server Matching judges.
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
     * {@see MetadataProviderNumberingRow} names, has every file at its episode number, whatever a
     * media server shows, because the area asks only about the order Tabularr numbers the series by,
     * and Media Server Matching asks about what each media server shows. Wrong Order, stored as
     * `switch`, holds a series that is not Matched but that an order of either provider fits, the
     * stored order of either row or any other order the provider offers, and No Match, stored as
     * `needs`, holds the rest. Episode: No Match lists both, with a switch between them.
     *
     * `ms` is the first item of a server that shows a series in an order chosen from a list, such
     * as Plex, whose types `:order_list_servers` binds as a JSON list. Jellyfin and Emby store the
     * orders they offer too, but they take each episode's number from its file, so a card shows them
     * in columns of their own. `library_episode_order` is the order of that item's library, which its
     * series follow when they set none. The row of a card reads both, and no rule does.
     *
     * `$where` is literal SQL over bound values, never a value.
     */
    public static function sql(string $where = ''): string
    {
        $holds = static fn(string $row): string => '(' . $row . '.episodes_fetched_at IS NOT NULL AND EXISTS (SELECT 1 FROM metadataprovider_entries e WHERE e.media_title_id = mt.id AND e.connection_id = ' . $row . '.connection_id))';
        $none = 'NOT ' . $holds('p') . ' AND NOT ' . $holds('v');
        $waits = static fn(string $row, string $choice): string => '(' . $row . '.id IS NOT NULL AND ' . $row . '.episodes_fetched_at IS NULL AND ' . $choice . '.not_on_provider_at IS NULL)';
        $byTvdb = MetadataProviderNumberingRow::byTvdbSql('p', 'v');
        $numbered = 'CASE WHEN ' . $byTvdb . ' THEN vm.episodes_fit ELSE pm.episodes_fit END = 1';
        $fits = 'o.media_title_id = mt.id AND ((o.service = :tmdb AND p.id IS NOT NULL) OR (o.service = :tvdb AND v.id IS NOT NULL))
                 AND o.at_number > 0 AND o.at_another = 0 AND o.needs_review = 0 AND o.without_match = 0';

        return "SELECT mt.id, mt.title, mt.release_year, mt.title_path, d.status,
                       p.connection_id, p.episode_order, p.episode_order_name, p.episode_order_request, p.episode_order_source, p.episode_order_fell_back, pm.episodes_fit, pm.episodes_at_number, pm.episodes_at_another, pm.episodes_at_special, pm.episodes_without_match, pm.episodes_to_review,
                       CASE WHEN " . $byTvdb . " THEN vm.newest_episode_fits ELSE pm.newest_episode_fits END AS newest_episode_fits, p.episode_lists_fetched_at, p.provider_id AS tmdb_provider_id, p.episodes_fetched_at,
                       v.episode_order AS tvdb_order, v.episode_order_name AS tvdb_order_name, v.provider_id AS tvdb_provider_id, vm.episodes_fit AS tvdb_fit, v.episode_lists_fetched_at AS tvdb_lists_fetched_at,
                       vm.episodes_at_number AS tvdb_at_number, vm.episodes_at_another AS tvdb_at_another, vm.episodes_at_special AS tvdb_at_special, vm.episodes_without_match AS tvdb_without_match, vm.episodes_to_review AS tvdb_to_review, v.order_randomized AS tvdb_randomized,
                       " . $byTvdb . " AS numbered_by_tvdb, v.episode_order_source AS tvdb_order_source, v.episode_order_request AS tvdb_order_request, v.episode_order_fell_back AS tvdb_order_fell_back,
                       COALESCE(p.failure, p.episodes_failure, v.failure, v.episodes_failure) AS fetch_failure, c.not_on_provider_at, cv.not_on_provider_at AS tvdb_not_on_provider_at,
                       ms.remote_episode_order, ms.remote_episode_order_name, ms.remote_episode_orders_json, ms.episode_order_read_at, ms.service AS server_service,
                       (SELECT l.episode_order FROM mediaserver_libraries l WHERE l.connection_id = ms.connection_id AND l.remote_library_id = ms.remote_library_id) AS library_episode_order,
                       CASE
                           WHEN c.episode_orders_hidden_at IS NOT NULL OR cv.episode_orders_hidden_at IS NOT NULL THEN 'hidden'
                           WHEN " . $none . ' AND (' . $waits('p', 'c') . ' OR ' . $waits('v', 'cv') . ") THEN 'unfetched'
                           WHEN " . $none . " AND (c.not_on_provider_at IS NOT NULL OR cv.not_on_provider_at IS NOT NULL OR p.episodes_fetched_at IS NOT NULL OR v.episodes_fetched_at IS NOT NULL) THEN 'not'
                           WHEN " . $none . " THEN 'unmatched'
                           WHEN pm.episodes_fit IS NULL AND vm.episodes_fit IS NULL THEN 'uncounted'
                           WHEN " . $numbered . " THEN 'fits'
                           WHEN pm.episodes_fit = 1 OR vm.episodes_fit = 1 OR EXISTS (SELECT 1 FROM metadataprovider_episode_orders o WHERE " . $fits . ") THEN 'switch'
                           ELSE 'needs'
                       END AS grp
                  FROM media_titles mt
                  LEFT JOIN media_title_details d ON d.media_title_id = mt.id
                  LEFT JOIN metadataprovider_titles p ON p.id = " . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tmdb') . '
                  LEFT JOIN metadataprovider_titles v ON v.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tvdb')
                  . EpisodeMapTitles::joinSql('p', 'pm') . EpisodeMapTitles::joinSql('v', 'vm') . '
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
