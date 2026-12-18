<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Extensions\FileTypeService;
use App\Library\Identity\MediaItemKind;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGrouping;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupSnapshot;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupStore;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Services\MediaServerOrderAnswer;

/**
 * Reads the series of Metadata Matches' Episode Orders view by group. A series whose files have not
 * been counted yet is in none. See docs/METADATA_PROVIDERS.md "The Episode Matching area".
 */
class EpisodeOrderReviewRepository
{
    /**
     * The start of the key {@see serverGroups()} keeps the halves under. It names the rule the
     * halves were split by, so halves a worker stored under an earlier rule, which judged a server
     * by one library and took an order not read yet for one that lacks files, are never read again,
     * and their row ages out of `runtime.cache_shared_counts`.
     */
    public const string SERVER_GROUPS_KEY = 'server-order-groups-by-library:';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory, private readonly EpisodeOrderGroupStore $store, private readonly SharedCounts $kept, private readonly TaskRegistry $tasks)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * What a read of the stored groups adds to them, which a request reads once and hands to each
     * call below, so the counts, the series a media server shows wrong, and a page agree.
     *
     * @return Result<EpisodeOrderGroupSnapshot>
     */
    public function snapshot(): Result
    {
        return $this->store->snapshot();
    }

    /**
     * The group of each of these series that is in one, by the series' ID.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>>
     */
    public function groupsOf(EpisodeOrderGroupSnapshot $snapshot, array $titleIds): Result
    {
        return $this->store->groupsOf($snapshot, $titleIds);
    }

    /**
     * The title, the year, and the TMDB and TheTVDB IDs of each of these series, by the series' ID,
     * which a link to the series' card on Episode Matching searches by.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{title: string, year: int|null, tmdb: string, tvdb: string}>>
     */
    public function searchIds(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series to look up.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* sql-identifier: the id list is bound */
            'SELECT id, title, release_year, tmdb_id, tvdb_id FROM media_titles WHERE ' . $in->sql,
            $in->bindings,
            'series search IDs',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $found = [];
        foreach ($rows->getValue() as $row) {
            $found[RowCast::int($row['id'] ?? null)] = [
                'title' => RowCast::string($row['title'] ?? null),
                'year'  => RowCast::nullableInt($row['release_year'] ?? null),
                'tmdb'  => trim(RowCast::string($row['tmdb_id'] ?? null)),
                'tvdb'  => trim(RowCast::string($row['tvdb_id'] ?? null)),
            ];
        }

        return Result::successWithArray($found, 'Series IDs read.', LogLevel::Debug);
    }

    /**
     * How many series each group holds, from the stored groups, which an index counts, so the top
     * bar and the overview never group the library.
     *
     * @return Result<array<string, int>> Keyed by group.
     */
    public function counts(EpisodeOrderGroupSnapshot $snapshot): Result
    {
        return $this->store->counts($snapshot);
    }

    /**
     * The half of Media Server: No Match each series a media server shows a file of as the wrong
     * episode is in, `switch` for Wrong Order and `needs` for the other, keyed by the series' id,
     * which {@see \App\Web\Services\MediaServerOrderAnswer} decides from {@see serverOrderFacts()}.
     * The Matches list counts it on every page of Metadata Matches, so it is kept until a table it
     * read changes, with the kinds that are on in its key, see {@see SERVER_GROUPS_KEY}.
     *
     * @param list<string> $kinds The kinds of wrong file that are on, as `shown_episode` holds them.
     * @param list<string> $orderListServers The media server types that show a series in an order chosen from a list.
     * @return Result<array<int, string>>
     */
    public function serverGroups(array $kinds, string $tmdb, string $tvdb, array $orderListServers): Result
    {
        $read = $this->kept->remember(self::SERVER_GROUPS_KEY . implode(',', $kinds), function () use ($kinds, $tmdb, $tvdb, $orderListServers): Result {
            $facts = $this->serverOrderFacts($kinds, $tmdb, $tvdb);
            if ($facts->isFailure()) {
                return $facts;
            }
            $groups = [];
            foreach ($facts->getValue() as $titleId => $fact) {
                $groups[$titleId] = MediaServerOrderAnswer::group($fact['fitting'], $fact['servers'], $fact['tmdbGroups'], $orderListServers);
            }

            return Result::successWithArray($groups, 'Media Server: No Match split.', LogLevel::Debug);
        });
        if ($read->isFailure()) {
            return $read;
        }
        $groups = [];
        foreach ($read->getValue() as $titleId => $group) {
            $groups[(int) $titleId] = RowCast::string($group);
        }

        return Result::successWithArray($groups, 'Media Server: No Match split read.', LogLevel::Debug);
    }

    /**
     * What Media Server: No Match splits its series by: each series a media server shows a file of
     * as the wrong episode, of the kinds that are on, hidden files and servers that are off left out,
     * with each such server's order in each library that holds the series, the orders it offers, and
     * the provider it reads the episodes from, whether one of its wrong files is no special, every order of TMDB and TVDB that has every
     * file of the series at its episode number, and how many episode groups of each kind TMDB has
     * for the series. {@see \App\Web\Services\MediaServerOrderAnswer} decides the half from it.
     *
     * Every column it reads has a change count, so {@see serverGroups()} keeps the halves.
     *
     * @param list<string> $kinds The kinds of wrong file that are on, as `shown_episode` holds them.
     * @return Result<array<int, array{servers: list<array{connectionId: int, service: string, own: string, kind: string, library: string, list: string, readsFrom: string, regular: bool}>, fitting: list<array{provider: string, kind: string, group: string}>, tmdbGroups: array<string, int>}>>
     */
    public function serverOrderFacts(array $kinds, string $tmdb, string $tvdb): Result
    {
        if ($kinds === []) {
            return Result::successWithArray([], 'No kind of wrong file is on.', LogLevel::Debug);
        }
        $on = SqlFragment::inList('s.shown_episode', $kinds, new SqlPlaceholderAllocator());
        $wrong = $this->runner->fetchAll(
            /* sql-identifier: ShownEpisodeRepository::judged() gives static SQL over a literal alias, and the kinds are a bound list */
            'SELECT /* bulk-read-allow: one row per series and media server that shows a file of it wrong, about 370 series on the reference library */ me.media_title_id AS title_id, s.connection_id,
                    MAX(CASE WHEN mv.number IS 0 THEN 0 ELSE 1 END) AS regular
               FROM mediaserver_entries s INDEXED BY idx_mediaserver_entries_shown_episode
               CROSS JOIN media_entries me ON me.id = s.media_entry_id
               LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
               JOIN connections c ON c.id = s.connection_id AND ' . ShownEpisodeRepository::judged() . '
              WHERE s.shown_episode IS NOT NULL AND ' . $on->sql . ' AND s.shown_episode_hidden_at IS NULL
              GROUP BY me.media_title_id, s.connection_id',
            $on->bindings,
            'media servers that show a series wrong',
            LogCategory::forClass(self::class),
        );
        if ($wrong->isFailure()) {
            return $wrong;
        }
        $regular = [];
        foreach ($wrong->getValue() as $row) {
            $regular[RowCast::int($row['title_id'] ?? null)][RowCast::int($row['connection_id'] ?? null)] = RowCast::int($row['regular'] ?? null) === 1;
        }
        $facts = [];
        foreach (array_chunk(array_keys($regular), 500) as $ids) {
            $read = $this->orderFactsOf($ids, $regular, $tmdb, $tvdb);
            if ($read->isFailure()) {
                return $read;
            }
            $facts += $read->getValue();
        }

        return Result::successWithArray($facts, 'What the media servers show wrong read.', LogLevel::Debug);
    }

    /**
     * {@see serverOrderFacts()} for one batch of series.
     *
     * @param non-empty-list<int> $ids
     * @param array<int, array<int, bool>> $regular Whether a server shows a file of the series that is no special wrong, by series and connection.
     * @return Result<array<int, array{servers: list<array{connectionId: int, service: string, own: string, kind: string, library: string, list: string, readsFrom: string, regular: bool}>, fitting: list<array{provider: string, kind: string, group: string}>, tmdbGroups: array<string, int>}>>
     */
    private function orderFactsOf(array $ids, array $regular, string $tmdb, string $tvdb): Result
    {
        $of = SqlBoundList::in('s.media_title_id', $ids, new SqlPlaceholderAllocator());
        /* sql-identifier: the in-use predicates are literal SQL over literal aliases */
        $servers = $this->runner->fetchAll(
            'SELECT s.media_title_id, s.connection_id, s.service, s.episode_order, s.remote_episode_order, s.remote_episode_orders_json,
                    (SELECT l.episode_order FROM mediaserver_libraries l WHERE l.connection_id = s.connection_id AND l.remote_library_id = s.remote_library_id) AS library_order,
                    CASE WHEN EXISTS (SELECT 1 FROM media_entries me JOIN mediaserver_entries e ON e.media_entry_id = me.id AND e.connection_id = s.connection_id AND ' . ConnectionInUseSql::predicate('e.connection_id') . ' WHERE me.media_title_id = s.media_title_id AND e.tmdb_id IS NOT NULL) THEN \'TMDB\'
                         WHEN EXISTS (SELECT 1 FROM media_entries me JOIN mediaserver_entries e ON e.media_entry_id = me.id AND e.connection_id = s.connection_id AND ' . ConnectionInUseSql::predicate('e.connection_id') . ' WHERE me.media_title_id = s.media_title_id AND e.tvdb_id IS NOT NULL) THEN \'TVDB\'
                         ELSE \'\' END AS reads_from
               FROM mediaserver_titles s
              WHERE ' . $of->sql . ' AND s.matched_another_work = 0' . MediaServerWinningRow::inUsePredicate('s') . '
              ORDER BY s.media_title_id, s.connection_id, s.id',
            $of->bindings,
            'episode orders of the media servers that show a series wrong',
            LogCategory::forClass(self::class),
        );
        if ($servers->isFailure()) {
            return $servers;
        }
        $fits = $this->fittingOf($ids, $tmdb, $tvdb);
        if ($fits->isFailure()) {
            return $fits;
        }
        ['fitting' => $fitting, 'tmdbGroups' => $tmdbGroups] = $fits->getValue();
        $shownBy = [];
        $held = [];
        foreach ($servers->getValue() as $row) {
            $id = RowCast::int($row['media_title_id'] ?? null);
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            if (!isset($regular[$id][$connectionId])) {
                continue;
            }
            $held[$id][$connectionId] = true;
            $shownBy[$id][] = [
                'connectionId' => $connectionId,
                'service'   => RowCast::string($row['service'] ?? null),
                'own'       => RowCast::string($row['remote_episode_order'] ?? null),
                'kind'      => RowCast::string($row['episode_order'] ?? null),
                'library'   => RowCast::string($row['library_order'] ?? null),
                'list'      => RowCast::string($row['remote_episode_orders_json'] ?? null),
                'readsFrom' => RowCast::string($row['reads_from'] ?? null),
                'regular'   => $regular[$id][$connectionId],
            ];
        }
        $facts = [];
        foreach ($ids as $id) {
            // A server that shows a file of the series wrong but holds no item of it Tabularr reads still shows the series, with no order it offers.
            foreach (array_diff_key($regular[$id] ?? [], $held[$id] ?? []) as $connectionId => $special) {
                $shownBy[$id][] = ['connectionId' => $connectionId, 'service' => '', 'own' => '', 'kind' => '', 'library' => '', 'list' => '', 'readsFrom' => '', 'regular' => $special];
            }
            $facts[$id] = ['servers' => $shownBy[$id] ?? [], 'fitting' => $fitting[$id] ?? [], 'tmdbGroups' => $tmdbGroups[$id] ?? []];
        }

        return Result::successWithArray($facts, 'What the media servers show wrong read.', LogLevel::Debug);
    }

    /**
     * The orders of TMDB and TVDB that have every file of each series at its episode number, the
     * stored order of each provider's row as the grouping reads the row and each other stored order
     * of a provider that holds the series, and how many episode groups of each kind TMDB has for
     * each series. It reads counted columns alone, so the halves are kept.
     *
     * @param non-empty-list<int> $ids
     * @return Result<array{fitting: array<int, list<array{provider: string, kind: string, group: string}>>, tmdbGroups: array<int, array<string, int>>}>
     */
    private function fittingOf(array $ids, string $tmdb, string $tvdb): Result
    {
        $titles = SqlBoundList::in('mt.id', $ids, new SqlPlaceholderAllocator());
        /* sql-identifier: episodesFirstRowIdSql() is literal SQL over the literal alias mt and bound service placeholders */
        $rows = $this->runner->fetchAll(
            'SELECT mt.id, p.service, p.episodes_fit, p.episode_order, p.episode_order_request, p.episode_order_fell_back
               FROM media_titles mt
               JOIN metadataprovider_titles p ON p.id IN (' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tmdb') . ', ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tvdb') . ')
              WHERE ' . $titles->sql,
            $titles->bindings + [':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT]],
            'stored episode orders of the series a media server shows wrong',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $in = SqlBoundList::in('o.media_title_id', $ids, new SqlPlaceholderAllocator());
        $orders = $this->runner->fetchAll(
            'SELECT o.media_title_id, o.service, o.episode_order, o.order_id,
                    o.at_number > 0 AND o.at_another = 0 AND o.needs_review = 0 AND o.without_match = 0 AS fits
               FROM metadataprovider_episode_orders o
              WHERE ' . $in->sql . ' AND o.service IN (:tmdb, :tvdb)',
            $in->bindings + [':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT]],
            'episode orders of the series a media server shows wrong',
            LogCategory::forClass(self::class),
        );
        if ($orders->isFailure()) {
            return $orders;
        }
        $fitting = [];
        $tmdbGroups = [];
        $held = [];
        foreach ($rows->getValue() as $row) {
            $id = RowCast::int($row['id'] ?? null);
            $provider = RowCast::string($row['service'] ?? null) === $tmdb ? 'tmdb' : 'tvdb';
            $held[$id][$provider] = true;
            if (RowCast::int($row['episodes_fit'] ?? null) !== 1) {
                continue;
            }
            $request = RowCast::string($row['episode_order_request'] ?? null);
            $group = $provider === 'tmdb' && str_starts_with($request, 'id:') && RowCast::int($row['episode_order_fell_back'] ?? null) === 0 ? substr($request, 3) : '';
            $fitting[$id][] = ['provider' => $provider, 'kind' => RowCast::string($row['episode_order'] ?? null), 'group' => $group];
        }
        foreach ($orders->getValue() as $row) {
            $id = RowCast::int($row['media_title_id'] ?? null);
            $provider = RowCast::string($row['service'] ?? null) === $tmdb ? 'tmdb' : 'tvdb';
            $kind = RowCast::string($row['episode_order'] ?? null);
            $group = RowCast::string($row['order_id'] ?? null);
            if (!($held[$id][$provider] ?? false)) {
                continue;
            }
            if ($provider === 'tmdb' && $group !== '') {
                $tmdbGroups[$id][$kind] = ($tmdbGroups[$id][$kind] ?? 0) + 1;
            }
            if (RowCast::int($row['fits'] ?? null) === 1) {
                $fitting[$id][] = ['provider' => $provider, 'kind' => $kind, 'group' => $group];
            }
        }

        return Result::successWithArray(['fitting' => $fitting, 'tmdbGroups' => $tmdbGroups], 'Fitting orders read.', LogLevel::Debug);
    }

    /**
     * How many series of a group a search finds by name, year, folder, or ID.
     *
     * @return Result<int>
     */
    public function searchedCount(EpisodeOrderGroupSnapshot $snapshot, EpisodeOrderGroup $group, TitleSearch $search): Result
    {
        return $this->store->count($snapshot, $group->value, $search);
    }

    /**
     * One page of a group by title. A negative limit reads them all. A search keeps the series
     * the search finds by name, year, folder, or ID.
     *
     * The stored groups name the series of the page through an index, and only their rows are
     * read, 500 at a time for a whole group, which Export Table as CSV and a group's titles read.
     * A series a write moved to another group since the snapshot was read is left out, but while the
     * snapshot did not work out every owed series, the page lists the series the stored groups put
     * in the group, as the counts count them, until the background runner has stored the new groups.
     *
     * @param list<string> $orderListServers The media server types that show a series in an order chosen from a list, as {@see EpisodeOrderGrouping::bindings()} takes them.
     * @return Result<list<array<string, mixed>>>
     */
    public function page(EpisodeOrderGroupSnapshot $snapshot, string $tmdb, string $tvdb, array $orderListServers, EpisodeOrderGroup $group, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $ids = $this->store->ids($snapshot, $group->value, $limit < 0 ? -1 : $limit, $offset, $search);
        if ($ids->isFailure()) {
            return $ids;
        }
        $read = $this->rowsOf($ids->getValue(), $tmdb, $tvdb, $orderListServers);
        if ($read->isFailure()) {
            return $read;
        }
        $page = [];
        foreach ($read->getValue() as $row) {
            if (!$snapshot->complete || RowCast::string($row['grp'] ?? null) === $group->value) {
                $page[] = $row;
            }
        }

        return Result::successWithArray($page, 'Episode order group page read.', LogLevel::Debug);
    }

    /**
     * The rows of these series in the order given, each with the group it is in now, 500 series a
     * statement. A title that is no series with files is left out.
     *
     * @param list<int> $titleIds
     * @param list<string> $orderListServers The media server types that show a series in an order chosen from a list.
     * @return Result<list<array<string, mixed>>>
     */
    public function rowsOf(array $titleIds, string $tmdb, string $tvdb, array $orderListServers): Result
    {
        $page = [];
        foreach (array_chunk($titleIds, 500) as $shown) {
            $in = SqlFragment::inList('mt.id', $shown, new SqlPlaceholderAllocator());
            /* sql-identifier: EpisodeOrderGrouping::sql() is literal SQL, and the id list is bound */
            $read = $this->runner->fetchAll(
                EpisodeOrderGrouping::sql(' AND ' . $in->sql),
                EpisodeOrderGrouping::bindings($tmdb, $tvdb, $orderListServers) + $in->bindings,
                'episode order group page',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            $rows = [];
            foreach ($read->getValue() as $row) {
                $rows[RowCast::int($row['id'] ?? null)] = $row;
            }
            foreach ($shown as $id) {
                if (isset($rows[$id])) {
                    $page[] = $rows[$id];
                }
            }
        }

        return Result::successWithArray($page, 'Episode order rows read.', LogLevel::Debug);
    }

    /**
     * Every live video or audio file of a series on a line that links no episode, because a scan
     * read no episode from the file's name, with the series' ID and the file's path, the series in
     * the order of their names. A file whose name holds a number that names no episode, such as
     * S08E00, is among them, so {@see \App\Web\Services\EpisodeOrderReview::filesWithoutEpisodeNumber()}
     * reads each name again and keeps those that hold no episode number. The list is kept until a
     * table it read changes, because the Matches list and the top bar read it on every page, and a
     * library holds few such files.
     *
     * @return Result<list<array{title: int, id: int, path: string}>>
     */
    public function unplacedSeriesFiles(): Result
    {
        $extensions = SqlFragment::inList('lower(mf.file_extension)', FileTypeService::primaryMediaExtensions(), new SqlPlaceholderAllocator());
        $read = $this->kept->remember('series-unplaced-files', fn(): Result => $this->runner->fetchAll(
            /* sql-identifier: the kind constants are literal, and the extension list is bound */
            "SELECT /* bulk-read-allow: one row per series file a scan placed on no episode, one on the reference library */ mt.id AS title, mf.id, mf.file_path AS path
               FROM media_titles mt
               JOIN media_items mi ON mi.media_title_id = mt.id AND mi.kind = '" . MediaItemKind::MEDIA . "'
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              WHERE mt.kind = '" . MediaKind::Series->titleKind() . "'
                AND (mf.file_extension = '' OR " . $extensions->sql . ")
                AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id)
                AND NOT (mt.title_path <> '' AND mt.title_path = mf.file_path)
              ORDER BY mt.title COLLATE NOCASE, mt.id, mf.file_path",
            $extensions->bindings,
            'series files on no episode',
            LogCategory::forClass(self::class),
        ));
        if ($read->isFailure()) {
            return $read;
        }
        $files = [];
        foreach ($read->getValue() as $row) {
            $files[] = ['title' => RowCast::int($row['title'] ?? null), 'id' => RowCast::int($row['id'] ?? null), 'path' => RowCast::string($row['path'] ?? null)];
        }

        return Result::successWithArray($files, 'Series files on no episode read.', LogLevel::Debug);
    }

    /**
     * The series among these that a search finds by name, year, folder, or ID, in the order of
     * their names. A negative limit reads them all.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function seriesAmong(array $titleIds, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series to look among.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('mt.id', $titleIds, new SqlPlaceholderAllocator());
        $searched = $search?->condition('mt', ':search');
        /* sql-identifier: the id list and the search are bound */
        $read = $this->runner->fetchColumnList(
            'SELECT mt.id FROM media_titles mt WHERE ' . $in->sql . ($searched === null ? '' : ' AND ' . $searched->sql)
                . ' ORDER BY mt.title COLLATE NOCASE, mt.id LIMIT :limit OFFSET :offset',
            $in->bindings + ($searched === null ? [] : $searched->bindings) + [':limit' => [$limit < 0 ? -1 : $limit, SQLITE3_INTEGER], ':offset' => [max(0, $offset), SQLITE3_INTEGER]],
            'series among',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray(array_map(RowCast::int(...), $read->getValue()), 'Series among read.', LogLevel::Debug);
    }

    /**
     * One series' row, or null for a title that is no series with files.
     *
     * @param list<string> $orderListServers The media server types that show a series in an order chosen from a list.
     * @return Result<array<string, mixed>|null>
     */
    public function find(string $tmdb, string $tvdb, array $orderListServers, int $titleId): Result
    {
        /* sql-identifier: EpisodeOrderGrouping::sql() is literal SQL */
        return $this->runner->fetchOne(
            EpisodeOrderGrouping::sql(' AND mt.id = :title_id'),
            EpisodeOrderGrouping::bindings($tmdb, $tvdb, $orderListServers) + [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'episode order title',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many files on disk of each of these series, the specials left out, have a match of each
     * provider that waits for a person to check it. A file to review stands nowhere for sure in any
     * order of that provider, even where it stands at its own number, so no order of the provider
     * has every file at its own number while one waits.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array<string, int>>> By series, then by provider type.
     */
    public function filesToReview(array $titleIds): Result
    {
        $in = SqlBoundList::in('me.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: MediaItemKind::holdsItsEntriesSql() is literal SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            "SELECT me.media_title_id, m.service, COUNT(DISTINCT me.id) AS files
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id AND mv.number <> 0
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.state = 'review'
              WHERE " . $in->sql . ' AND EXISTS (SELECT 1 FROM media_entry_items mei JOIN media_items hi ON hi.id = mei.media_item_id AND ' . MediaItemKind::holdsItsEntriesSql('hi') . '
                                                  JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                                                  WHERE mei.media_entry_id = me.id)
              GROUP BY me.media_title_id, m.service',
            $in->bindings,
            'episode order files to review',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $toReview = [];
        foreach ($rows->getValue() as $row) {
            $toReview[RowCast::int($row['media_title_id'] ?? null)][RowCast::string($row['service'] ?? null)] = RowCast::int($row['files'] ?? null);
        }

        return Result::successWithArray($toReview, 'Files to review counted.', LogLevel::Debug);
    }

    /**
     * How many files on disk of each of these series, the specials left out, have a match of each
     * provider that waits for a person while only the file's episode number speaks for it: the match
     * holds the Number proof and no name, similar name, date, or converted ID, see
     * {@see EpisodeProof::identifies()}, and nothing contradicts it. These are the files that wait
     * because TheTVDB marks the series' order as randomized, so its numbers prove nothing.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array<string, int>>> By series, then by provider type.
     */
    public function filesKnownByNumberAlone(array $titleIds): Result
    {
        $in = SqlBoundList::in('me.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $proof = static fn(EpisodeProof $proof): array => ['"' . $proof->label() . '"', SQLITE3_TEXT];
        /* sql-identifier: MediaItemKind::holdsItsEntriesSql() is literal SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            "SELECT me.media_title_id, m.service, COUNT(DISTINCT me.id) AS files
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id AND mv.number <> 0
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.state = 'review'
                AND instr(COALESCE(m.proofs_json, ''), :by_number) > 0
                AND instr(COALESCE(m.proofs_json, ''), :by_name) = 0 AND instr(COALESCE(m.proofs_json, ''), :by_similar) = 0
                AND instr(COALESCE(m.proofs_json, ''), :by_date) = 0 AND instr(COALESCE(m.proofs_json, ''), :by_converted) = 0
                AND instr(COALESCE(m.proofs_json, ''), :by_conflict) = 0
              WHERE " . $in->sql . ' AND EXISTS (SELECT 1 FROM media_entry_items mei JOIN media_items hi ON hi.id = mei.media_item_id AND ' . MediaItemKind::holdsItsEntriesSql('hi') . '
                                                  JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                                                  WHERE mei.media_entry_id = me.id)
              GROUP BY me.media_title_id, m.service',
            $in->bindings + [
                ':by_number'    => $proof(EpisodeProof::Number),
                ':by_name'      => $proof(EpisodeProof::Name),
                ':by_similar'   => $proof(EpisodeProof::Similar),
                ':by_date'      => $proof(EpisodeProof::Date),
                ':by_converted' => $proof(EpisodeProof::ConvertedId),
                ':by_conflict'  => $proof(EpisodeProof::Conflict),
            ],
            'episode order files known by number alone',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $known = [];
        foreach ($rows->getValue() as $row) {
            $known[RowCast::int($row['media_title_id'] ?? null)][RowCast::string($row['service'] ?? null)] = RowCast::int($row['files'] ?? null);
        }

        return Result::successWithArray($known, 'Files known by number alone counted.', LogLevel::Debug);
    }

    /**
     * The files of these series by season, and how many of a provider's episodes each season of the
     * order its rows hold lists.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array{files: array<int, int>, listed: array<string, array<int, int>>}>>
     */
    public function seasons(array $titleIds): Result
    {
        $in = SqlBoundList::in('me.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: MediaItemKind::holdsItsEntriesSql() is literal SQL over a literal alias */
        $files = $this->runner->fetchAll(
            "SELECT me.media_title_id, mv.number AS season, COUNT(*) AS episodes, '' AS service
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE " . $in->sql . ' AND EXISTS (SELECT 1 FROM media_entry_items mei JOIN media_items hi ON hi.id = mei.media_item_id AND ' . MediaItemKind::holdsItsEntriesSql('hi') . '
                                                  JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                                                  WHERE mei.media_entry_id = me.id)
              GROUP BY me.media_title_id, mv.number',
            $in->bindings,
            'episode order seasons on disk',
            LogCategory::forClass(self::class),
        );
        $of = SqlFragment::inList('e.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the rule's fragments are literal SQL over literal columns */
        $listed = $this->runner->fetchAll(
            'SELECT e.media_title_id, e.season_number AS season, COUNT(*) AS episodes, e.service
               FROM metadataprovider_entries e
              WHERE ' . $of->sql . ' AND e.connection_id = (SELECT MIN(x.connection_id) FROM metadataprovider_titles x
                                                             WHERE x.media_title_id = e.media_title_id AND x.service = e.service AND x.episodes_fetched_at IS NOT NULL
                                                               AND ' . MetadataProviderWinningRow::connectionIsOn('x.connection_id') . ')
              GROUP BY e.media_title_id, e.service, e.season_number',
            $of->bindings,
            'episode order seasons listed',
            LogCategory::forClass(self::class),
        );
        if ($files->isFailure()) {
            return $files;
        }
        if ($listed->isFailure()) {
            return $listed;
        }
        $seasons = [];
        foreach ([...$files->getValue(), ...$listed->getValue()] as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $service = RowCast::string($row['service'] ?? null);
            $seasons[$titleId] ??= ['files' => [], 'listed' => []];
            if ($service === '') {
                $seasons[$titleId]['files'][RowCast::int($row['season'] ?? null)] = RowCast::int($row['episodes'] ?? null);
            } else {
                $seasons[$titleId]['listed'][$service][RowCast::int($row['season'] ?? null)] = RowCast::int($row['episodes'] ?? null);
            }
        }

        return Result::successWithArray($seasons, 'Seasons read.', LogLevel::Debug);
    }

    /**
     * The orders the apps that hold these series number or show them in, which the Used By column
     * of a season table marks: the episode order and its name that the winning media manager row
     * stores, and for each media server in use that holds a series, the order its show sets, its
     * name and kind, the order of its library, the orders the server lists for the show, whether its
     * library reads NFO files, the provider it reads the show's episodes from, TMDB when one of its
     * episodes carries a TMDB ID, else TVDB when one carries a TheTVDB ID, else '', and the newest
     * Set Episode Order run that sets it there. A server that holds a series in two libraries
     * answers once, for the library that Media Server: No Match judges it by, which
     * {@see MediaServerOrderAnswer::judgedRow()} picks, so the card names the order that puts the
     * series in its half. `tabularr` holds, for TMDB and for TheTVDB by provider type, when a
     * person last set the series' order of that provider and when its rows of that provider last
     * changed, which tells a fetch that failed from one that waits. A
     * series no app holds is left out.
     *
     * @param non-empty-list<int> $titleIds
     * @param string $tmdb The provider type of TMDB.
     * @param string $tvdb The provider type of TheTVDB.
     * @param string $setOrderTask The task key of Set Episode Order in Media Servers.
     * @param list<string> $orderListServers The media server types that show a series in an order chosen from a list, such as Plex.
     * @return Result<array<int, array{manager?: array{service: string, order: string, name: string, connectionId: int, slug: string, connectionName: string}, servers?: list<array{connectionId: int, name: string, service: string, own: string, ownName: string, kind: string, library: string, list: string, readsNfo: bool, readsFrom: string, key: string, remoteId: string, run?: array{status: string, wish: string, error: string}}>, tabularr?: array<string, array{chosenAt: string, changedAt: string}>}>>
     */
    public function appOrders(array $titleIds, string $tmdb, string $tvdb, string $setOrderTask, array $orderListServers = []): Result
    {
        $in = SqlBoundList::in('mt.id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the winning row subquery is a literal built from constants */
        $managers = $this->runner->fetchAll(
            'SELECT mt.id AS media_title_id, st.service, st.episode_order, st.episode_order_name, st.connection_id, st.slug,
                    (SELECT c.name FROM connections c WHERE c.id = st.connection_id) AS connection_name
               FROM media_titles mt
               JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
              WHERE ' . $in->sql . "
                -- A row without the manager's id of the series holds only what its lookup knows of a series it does not hold.
                AND st.remote_id IS NOT NULL AND st.remote_id <> ''",
            $in->bindings,
            'episode order of the media manager',
            LogCategory::forClass(self::class),
        );
        if ($managers->isFailure()) {
            return $managers;
        }
        $of = SqlBoundList::in('s.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the in-use predicate is literal SQL over a literal alias */
        $servers = $this->runner->fetchAll(
            'SELECT s.media_title_id, s.connection_id, c.name, c.config_key, s.service, s.remote_id, s.episode_order, s.remote_episode_order, s.remote_episode_order_name, s.remote_episode_orders_json,
                    (SELECT l.episode_order FROM mediaserver_libraries l WHERE l.connection_id = s.connection_id AND l.remote_library_id = s.remote_library_id) AS library_order,
                    (SELECT l.reads_nfo FROM mediaserver_libraries l WHERE l.connection_id = s.connection_id AND l.remote_library_id = s.remote_library_id) AS reads_nfo,
                    CASE WHEN EXISTS (SELECT 1 FROM media_entries me JOIN mediaserver_entries e ON e.media_entry_id = me.id AND e.connection_id = s.connection_id AND ' . ConnectionInUseSql::predicate('e.connection_id') . ' WHERE me.media_title_id = s.media_title_id AND e.tmdb_id IS NOT NULL) THEN \'TMDB\'
                         WHEN EXISTS (SELECT 1 FROM media_entries me JOIN mediaserver_entries e ON e.media_entry_id = me.id AND e.connection_id = s.connection_id AND ' . ConnectionInUseSql::predicate('e.connection_id') . ' WHERE me.media_title_id = s.media_title_id AND e.tvdb_id IS NOT NULL) THEN \'TVDB\'
                         ELSE \'\' END AS reads_from
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id
              WHERE ' . $of->sql . ' AND s.matched_another_work = 0' . MediaServerWinningRow::inUsePredicate('s') . '
              ORDER BY s.media_title_id, s.connection_id, s.id',
            $of->bindings,
            'episode orders of the media servers',
            LogCategory::forClass(self::class),
        );
        if ($servers->isFailure()) {
            return $servers;
        }
        $at = SqlBoundList::in('p.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $tabularr = $this->runner->fetchAll(
            'SELECT p.media_title_id, p.service, MAX(p.updated_at) AS changed_at,
                    (SELECT c.episode_order_chosen_at FROM metadataprovider_title_choices c WHERE c.media_title_id = p.media_title_id AND c.service = p.service) AS chosen_at
               FROM metadataprovider_titles p
              WHERE ' . $at->sql . ' AND p.service IN (:tmdb, :tvdb)
              GROUP BY p.media_title_id, p.service',
            $at->bindings + [':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT]],
            'when the TMDB and TVDB orders of the series were set and fetched',
            LogCategory::forClass(self::class),
        );
        if ($tabularr->isFailure()) {
            return $tabularr;
        }
        $runs = $this->plexOrderRuns($setOrderTask);
        if ($runs->isFailure()) {
            return $runs;
        }
        $out = [];
        foreach ($tabularr->getValue() as $row) {
            $out[RowCast::int($row['media_title_id'] ?? null)]['tabularr'][RowCast::string($row['service'] ?? null)] = [
                'chosenAt'  => RowCast::string($row['chosen_at'] ?? null),
                'changedAt' => RowCast::string($row['changed_at'] ?? null),
            ];
        }
        foreach ($managers->getValue() as $row) {
            $out[RowCast::int($row['media_title_id'] ?? null)]['manager'] = [
                'service' => RowCast::string($row['service'] ?? null),
                'order'   => RowCast::string($row['episode_order'] ?? null),
                'name'    => RowCast::string($row['episode_order_name'] ?? null),
                'connectionId' => RowCast::int($row['connection_id'] ?? null),
                'slug'    => RowCast::string($row['slug'] ?? null),
                'connectionName' => RowCast::string($row['connection_name'] ?? null),
            ];
        }
        $items = [];
        foreach ($servers->getValue() as $row) {
            $items[RowCast::int($row['media_title_id'] ?? null)][RowCast::int($row['connection_id'] ?? null)][] = $row;
        }
        $judged = $this->judgedItems($items, $tmdb, $tvdb, $orderListServers);
        if ($judged->isFailure()) {
            return $judged;
        }
        foreach ($judged->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            $out[$titleId]['servers'][] = [
                'connectionId' => $connectionId,
                'name'         => RowCast::string($row['name'] ?? null),
                'service'      => RowCast::string($row['service'] ?? null),
                'own'          => RowCast::string($row['remote_episode_order'] ?? null),
                'ownName'      => RowCast::string($row['remote_episode_order_name'] ?? null),
                'kind'         => RowCast::string($row['episode_order'] ?? null),
                'library'      => RowCast::string($row['library_order'] ?? null),
                'list'         => RowCast::string($row['remote_episode_orders_json'] ?? null),
                'readsNfo'     => RowCast::int($row['reads_nfo'] ?? null) === 1,
                'readsFrom'    => RowCast::string($row['reads_from'] ?? null),
                'key'          => RowCast::string($row['config_key'] ?? null),
                'remoteId'     => RowCast::string($row['remote_id'] ?? null),
            ] + (isset($runs->getValue()[$titleId][$connectionId]) ? ['run' => $runs->getValue()[$titleId][$connectionId]] : []);
        }

        return Result::successWithArray($out, 'Orders of the apps read.', LogLevel::Debug);
    }

    /**
     * The one item of each server that holds a series, in the order read: the only one, or of a
     * server that holds the series in several libraries, the one {@see MediaServerOrderAnswer::judgedRow()}
     * judges the series by, which reads the orders that have every file of those series alone.
     *
     * @param array<int, array<int, non-empty-list<array<string, mixed>>>> $items The rows read, by series and connection.
     * @param list<string> $orderListServers
     * @return Result<list<array<string, mixed>>>
     */
    private function judgedItems(array $items, string $tmdb, string $tvdb, array $orderListServers): Result
    {
        $several = array_keys(array_filter($items, static fn(array $byServer): bool => array_any($byServer, static fn(array $rows): bool => count($rows) > 1)));
        $fits = $several === [] ? Result::successWithArray(['fitting' => [], 'tmdbGroups' => []]) : $this->fittingOf($several, $tmdb, $tvdb);
        if ($fits->isFailure()) {
            return $fits;
        }
        ['fitting' => $fitting, 'tmdbGroups' => $tmdbGroups] = $fits->getValue();
        $out = [];
        foreach ($items as $titleId => $byServer) {
            foreach ($byServer as $rows) {
                $shapes = array_map(static fn(array $row): array => [
                    'service'   => RowCast::string($row['service'] ?? null),
                    'own'       => RowCast::string($row['remote_episode_order'] ?? null),
                    'kind'      => RowCast::string($row['episode_order'] ?? null),
                    'library'   => RowCast::string($row['library_order'] ?? null),
                    'list'      => RowCast::string($row['remote_episode_orders_json'] ?? null),
                    'readsFrom' => RowCast::string($row['reads_from'] ?? null),
                ], $rows);
                $out[] = $rows[count($rows) > 1 ? MediaServerOrderAnswer::judgedRow($shapes, $fitting[$titleId] ?? [], $tmdbGroups[$titleId] ?? [], $orderListServers) : 0];
            }
        }

        return Result::successWithArray($out, 'Items of the servers picked.', LogLevel::Debug);
    }

    /** The newest runs of Set Episode Order in Media Servers read, which only a Set this many runs back can be missed by. */
    private const int ORDER_RUNS_READ = 200;

    /**
     * The newest run of Set Episode Order in Media Servers that sets each series on each connection, by
     * title and connection: its status, the order it asks for, and why it failed. A preview changes
     * nothing, so a dry run is left out. The newest runs are read, because a run older than they
     * are no longer stands for what is being set.
     *
     * @return Result<array<int, array<int, array{status: string, wish: string, error: string}>>>
     */
    private function plexOrderRuns(string $taskKey): Result
    {
        $runs = $this->runner->fetchAll(
            'SELECT status, options_json, error_message FROM jobs WHERE task_key = :task_key ORDER BY id DESC LIMIT :limit',
            [':task_key' => [$taskKey, SQLITE3_TEXT], ':limit' => [self::ORDER_RUNS_READ, SQLITE3_INTEGER]],
            'the newest runs of Set Episode Order in Media Servers',
            LogCategory::forClass(self::class),
        );
        if ($runs->isFailure()) {
            return $runs;
        }
        $out = [];
        foreach ($runs->getValue() as $row) {
            $options = SavedTaskOptions::asRan($this->tasks->get($taskKey), Cast::toStringKeyedArray(Json::decodeArrayOrEmpty(RowCast::string($row['options_json'] ?? null))));
            if (($options['dry_run'] ?? false) !== false) {
                continue;
            }
            foreach (Cast::toUniquePositiveIntList($options['connection_ids'] ?? null) as $connectionId) {
                foreach (Cast::toStringList($options['series'] ?? null) as $pair) {
                    [$titleId, $wish] = [...explode('=', $pair, 2), ''];
                    $out[(int) $titleId][$connectionId] ??= [
                        'status' => RowCast::string($row['status'] ?? null),
                        'wish'   => $wish,
                        'error'  => RowCast::string($row['error_message'] ?? null),
                    ];
                }
            }
        }

        return Result::successWithArray($out, 'Runs of Set Episode Order in Media Servers read.', LogLevel::Debug);
    }

    /**
     * Hides a series from the view on the row of a person's choices of `$service`, or shows it
     * again by clearing the hide on the row of every provider, because the grouping hides a series
     * that any provider's row hides.
     *
     * @return Result<int>
     */
    public function setHidden(int $titleId, string $service, bool $hidden): Result
    {
        if (!$hidden) {
            return $this->runner->execute(
                'UPDATE metadataprovider_title_choices SET episode_orders_hidden_at = NULL WHERE media_title_id = :media_title_id AND episode_orders_hidden_at IS NOT NULL',
                [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
                'episode orders unhide',
                LogCategory::forClass(self::class),
            );
        }

        return $this->runner->execute(
            'INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_orders_hidden_at)
             VALUES (:media_title_id, :service, :hidden_at)
             ON CONFLICT(media_title_id, service) DO UPDATE SET episode_orders_hidden_at = excluded.episode_orders_hidden_at',
            [
                ':media_title_id' => [$titleId, SQLITE3_INTEGER],
                ':service'        => [$service, SQLITE3_TEXT],
                ':hidden_at'      => [DbClock::now(), SQLITE3_TEXT],
            ],
            'episode orders hide',
            LogCategory::forClass(self::class),
        );
    }
}
