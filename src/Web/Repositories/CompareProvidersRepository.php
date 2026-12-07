<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderMatchState;
use App\Web\Presenters\CompareSide;

/**
 * The queries of Compare Providers, one for each view, each asked for one side: what TheTVDB has
 * and TMDB lacks, or what TMDB has and TheTVDB lacks. Every query reads only what a scan already
 * keeps, so the page makes no request to either site.
 *
 * A title is on a site when the site's first usable connection holds a row with its id for it,
 * because a provider type has one connection in practice. Each query takes that connection of
 * each site, and the side says which of the two has the thing listed and which lacks it.
 *
 * - Only on TVDB or TMDB: a movie or series the having site holds a fetched record of, and the lacking
 *   site holds no record of, because the lacking site's last search found nothing for it or a
 *   person marked it as not on that site. A title that waits under Potential Match for the lacking site
 *   is counted apart, because a search found candidates for it.
 * - Unlinked Records: a title both sites hold a fetched record of, whose record on the lacking
 *   site names no record of the having site, or names another one.
 * - Different Seasons: a series both sites list seasons for, where the seasons of TheTVDB's order
 *   and of TMDB's order hold different numbers of episodes. Specials and seasons with no episodes
 *   are left out, because an announced season with no episodes yet says nothing about how the
 *   episodes are split. On the TheTVDB side a series is listed only when no TMDB order Tabularr
 *   keeps splits it as TheTVDB does, because such an order already gives a person what they need.
 *
 * A search keeps the titles it finds by name, year, folder, or ID, and a search of digits also
 * keeps the titles whose record on either site has that number as its ID.
 */
class CompareProvidersRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * One page of Only on TVDB or TMDB, the best known first by the having site's count of votes, which
     * only TMDB keeps, then by title. Each row names the media manager in use that names the
     * title's id on the lacking site, if one does, with the id, the manager's connection, and the
     * word the manager names the title by in its addresses, which its link to the title needs,
     * and carries the having site's count of votes, null where Tabularr keeps none.
     *
     * @return Result<list<array{id: int, kind: ?MediaKind, title: string, year: ?int, path: string, hasId: string, markedNotOn: bool, namedBy: string, namedId: string, namedConnection: ?int, namedSlug: string, votes: ?int}>>
     */
    public function titlesPage(CompareSide $side, CompareSites $sites, ?TitleSearch $search, int $limit, int $offset): Result
    {
        $where = $this->missing($side, $sites, $search, MetadataProviderMatchState::NotFound);
        $named = self::idColumn($side->lacks());
        /* sql-identifier: $named is a literal column of idColumn(), the in-use predicate is literal SQL, and the fragment is literal SQL over bound values */
        $rows = $this->runner->fetchAll(
            'SELECT mt.id, mt.kind, mt.title, mt.release_year, mt.title_path, h.provider_id AS has_id, h.vote_count, c.not_on_provider_at,
                    (SELECT mm.service || char(31) || mm.' . $named . ' || char(31) || mm.connection_id || char(31) || COALESCE(mm.slug, \'\') FROM mediamanager_titles mm
                      WHERE mm.media_title_id = mt.id AND COALESCE(mm.' . $named . ', 0) <> 0 AND ' . ConnectionInUseSql::predicate('mm.connection_id') . '
                      ORDER BY mm.connection_id LIMIT 1) AS named
               FROM media_titles mt ' . $where->sql . '
              ORDER BY COALESCE(h.vote_count, -1) DESC, mt.title COLLATE NOCASE, mt.id
              LIMIT :limit OFFSET :offset',
            [...$where->bindings, ':limit' => [$limit, SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER]],
            'compare providers missing titles page',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            // The four parts are joined by the unit separator, which no service name, id, or slug holds.
            [$namedBy, $namedId, $namedConnection, $namedSlug] = array_pad(explode("\x1F", RowCast::string($row['named'] ?? null), 4), 4, '');
            $out[] = [
                'id'          => RowCast::int($row['id'] ?? null),
                'kind'        => MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null)),
                'title'       => RowCast::string($row['title'] ?? null),
                'year'        => RowCast::nullableInt($row['release_year'] ?? null),
                'path'        => RowCast::string($row['title_path'] ?? null),
                'hasId'       => RowCast::string($row['has_id'] ?? null),
                'markedNotOn' => RowCast::nullableString($row['not_on_provider_at'] ?? null) !== null,
                'namedBy'     => $namedBy,
                'namedId'     => $namedId,
                'namedConnection' => $namedConnection === '' ? null : (int) $namedConnection,
                'namedSlug'   => $namedSlug,
                'votes'       => RowCast::nullableInt($row['vote_count'] ?? null),
            ];
        }

        return Result::successWithArray($out, 'Missing titles of one site read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many titles Only on TVDB or TMDB lists, and with `$state` Review, how many titles the having
     * site holds that wait under Potential Match for the lacking site instead.
     *
     * @return Result<int>
     */
    public function titlesCount(CompareSide $side, CompareSites $sites, ?TitleSearch $search = null, MetadataProviderMatchState $state = MetadataProviderMatchState::NotFound): Result
    {
        $where = $this->missing($side, $sites, $search, $state);

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_titles mt ' . $where->sql,
            $where->bindings,
            $state === MetadataProviderMatchState::NotFound ? 'compare providers missing titles count' : 'compare providers titles to decide count',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * One page of Unlinked Records, each with both ids and what each site's record names of the
     * other. `$names` keeps the records that name another record (`other`), none (`none`), or
     * either (`''`).
     *
     * The records that name another record come first, because such a record is a mistake to
     * correct rather than a gap to fill, and those that name none follow. In each of the two parts
     * the records that the having site's record names in return come first, because both sites
     * then already agree on one side of the link, and titles that tie are listed by name.
     *
     * @return Result<list<array{id: int, kind: ?MediaKind, title: string, year: ?int, path: string, hasId: string, hasNames: string, lacksId: string, lacksNames: string, lacksSlug: string}>>
     */
    public function recordsPage(CompareSide $side, CompareSites $sites, string $names, ?TitleSearch $search, int $limit, int $offset): Result
    {
        $where = $this->unlinked($side, $sites, $names, $search);
        $hasNames = self::idColumn($side->lacks());
        $lacksNames = self::idColumn($side->has());
        /* sql-identifier: both columns are literals of idColumn(), and the fragment is literal SQL over bound values */
        $rows = $this->runner->fetchAll(
            'SELECT mt.id, mt.kind, mt.title, mt.release_year, mt.title_path, h.provider_id AS has_id, h.' . $hasNames . ' AS has_names,
                    l.provider_id AS lacks_id, l.' . $lacksNames . ' AS lacks_names, l.slug AS lacks_slug
               FROM media_titles mt ' . $where->sql . '
              ORDER BY COALESCE(l.' . $lacksNames . ', 0) <> 0 DESC,
                       (COALESCE(h.' . $hasNames . ', 0) <> 0 AND CAST(h.' . $hasNames . ' AS TEXT) = l.provider_id) DESC,
                       mt.title COLLATE NOCASE, mt.id
              LIMIT :limit OFFSET :offset',
            [...$where->bindings, ':limit' => [$limit, SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER]],
            'compare providers unlinked records page',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[] = [
                'id'         => RowCast::int($row['id'] ?? null),
                'kind'       => MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null)),
                'title'      => RowCast::string($row['title'] ?? null),
                'year'       => RowCast::nullableInt($row['release_year'] ?? null),
                'path'       => RowCast::string($row['title_path'] ?? null),
                'hasId'      => RowCast::string($row['has_id'] ?? null),
                'hasNames'   => self::idText($row['has_names'] ?? null),
                'lacksId'    => RowCast::string($row['lacks_id'] ?? null),
                'lacksNames' => self::idText($row['lacks_names'] ?? null),
                'lacksSlug'  => RowCast::string($row['lacks_slug'] ?? null),
            ];
        }

        return Result::successWithArray($out, 'Unlinked records read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many records Unlinked Records lists, split by whether each names another record or
     * none.
     *
     * @return Result<array{other: int, none: int}>
     */
    public function recordsCounts(CompareSide $side, CompareSites $sites, ?TitleSearch $search = null): Result
    {
        $where = $this->unlinked($side, $sites, '', $search);
        $named = self::idColumn($side->has());
        /* sql-identifier: $named is a literal column of idColumn(), and the fragment is literal SQL over bound values */
        $row = $this->runner->fetchOne(
            'SELECT COALESCE(SUM(COALESCE(l.' . $named . ', 0) <> 0), 0) AS other, COALESCE(SUM(COALESCE(l.' . $named . ', 0) = 0), 0) AS none
               FROM media_titles mt ' . $where->sql,
            $where->bindings,
            'compare providers unlinked records count',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $counts = $row->getValue() ?? [];

        return Result::successWithArray(
            ['other' => RowCast::int($counts['other'] ?? null), 'none' => RowCast::int($counts['none'] ?? null)],
            'Unlinked records counted.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many series both sites split in seasons differently, and how many of them no TMDB order
     * Tabularr keeps splits as TheTVDB does, which are the counts of Different Seasons on the TMDB
     * side and on the TheTVDB side. Measured at 57 ms over the 10,848 series of a large library.
     *
     * @return Result<array{differ: int, noOrder: int}>
     */
    public function seasonsCounts(CompareSites $sites, ?TitleSearch $search = null): Result
    {
        $from = $this->splits($sites, $search);
        /* sql-identifier: orderSplitsAsTvdb() is literal SQL of this class, and the fragment is literal SQL over bound values */
        $row = $this->runner->fetchOne(
            'SELECT COUNT(*) AS differ, COALESCE(SUM(NOT ' . self::orderSplitsAsTvdb() . '), 0) AS no_order ' . $from->sql,
            $from->bindings,
            'compare providers different seasons count',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $counts = $row->getValue() ?? [];

        return Result::successWithArray(
            ['differ' => RowCast::int($counts['differ'] ?? null), 'noOrder' => RowCast::int($counts['no_order'] ?? null)],
            'Series split differently counted.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of Different Seasons by title, each with both ids. Compare Providers reads every
     * series of the view at once and ranks them itself, because the count it orders them by
     * depends on which TMDB order fits best, which {@see \App\Web\Presenters\CompareSeasonsRow}
     * decides.
     *
     * @return Result<list<array{id: int, title: string, year: ?int, path: string, tvdbId: string, tmdbId: string}>>
     */
    public function seasonsPage(CompareSide $side, CompareSites $sites, ?TitleSearch $search, int $limit, int $offset): Result
    {
        $from = $this->splits($sites, $search);
        /* sql-identifier: orderSplitsAsTvdb() is literal SQL of this class, and the fragment is literal SQL over bound values */
        $rows = $this->runner->fetchAll(
            'SELECT mt.id, mt.title, mt.release_year, mt.title_path,
                    (SELECT x.provider_id FROM metadataprovider_titles x WHERE x.media_title_id = mt.id AND x.connection_id = :page_tvdb) AS tvdb_id,
                    (SELECT x.provider_id FROM metadataprovider_titles x WHERE x.media_title_id = mt.id AND x.connection_id = :page_tmdb) AS tmdb_id '
                . $from->sql . ($side === CompareSide::Tvdb ? ' AND NOT ' . self::orderSplitsAsTvdb() : '') . '
              ORDER BY mt.title COLLATE NOCASE, mt.id
              LIMIT :limit OFFSET :offset',
            [
                ...$from->bindings,
                ':page_tvdb' => [$sites->tvdb, SQLITE3_INTEGER],
                ':page_tmdb' => [$sites->tmdb, SQLITE3_INTEGER],
                ':limit'     => [$limit, SQLITE3_INTEGER],
                ':offset'    => [$offset, SQLITE3_INTEGER],
            ],
            'compare providers different seasons page',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id'     => RowCast::int($row['id'] ?? null),
            'title'  => RowCast::string($row['title'] ?? null),
            'year'   => RowCast::nullableInt($row['release_year'] ?? null),
            'path'   => RowCast::string($row['title_path'] ?? null),
            'tvdbId' => RowCast::string($row['tvdb_id'] ?? null),
            'tmdbId' => RowCast::string($row['tmdb_id'] ?? null),
        ], $rows->getValue()), 'Series split differently read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The seasons of these series as each site lists them in the order Tabularr uses for it,
     * specials as season 0, with the name of that order, and each TMDB order Tabularr keeps for
     * them with its name, its seasons, and how many files sit at their number in it.
     *
     * `tvdbSlug` is the word TheTVDB names the series by in its addresses, which names the series
     * page its seasons link opens, or '' where Tabularr keeps none.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array{tvdb: array<int, int>, tmdb: array<int, int>, tvdbOrder: string, tmdbOrder: string, tvdbSlug: string, orders: list<array{name: string, seasons: array<int, int>, atNumber: ?int}>}>>
     */
    public function seasonsOf(CompareSites $sites, array $titleIds): Result
    {
        $allocator = new SqlPlaceholderAllocator('seasons_of');
        $volumes = SqlFragment::inList('v.media_title_id', $titleIds, $allocator);
        $listed = $this->runner->fetchAll(
            'SELECT v.media_title_id, v.connection_id, v.season_number, v.episode_count FROM metadataprovider_volumes v
              WHERE ' . $volumes->sql . ' AND v.connection_id IN (:tvdb, :tmdb)',
            [...$volumes->bindings, ':tvdb' => [$sites->tvdb, SQLITE3_INTEGER], ':tmdb' => [$sites->tmdb, SQLITE3_INTEGER]],
            'compare providers seasons of series',
            LogCategory::forClass(self::class),
        );
        $titles = SqlFragment::inList('t.media_title_id', $titleIds, $allocator);
        $named = $this->runner->fetchAll(
            'SELECT t.media_title_id, t.connection_id, t.episode_order, t.episode_order_name, t.slug FROM metadataprovider_titles t
              WHERE ' . $titles->sql . ' AND t.connection_id IN (:tvdb, :tmdb)',
            [...$titles->bindings, ':tvdb' => [$sites->tvdb, SQLITE3_INTEGER], ':tmdb' => [$sites->tmdb, SQLITE3_INTEGER]],
            'compare providers order names of series',
            LogCategory::forClass(self::class),
        );
        $kept = SqlFragment::inList('o.media_title_id', $titleIds, $allocator);
        $orders = $this->runner->fetchAll(
            'SELECT o.media_title_id, o.episode_order, o.name, o.seasons_json, o.at_number FROM metadataprovider_episode_orders o
              WHERE ' . $kept->sql . ' AND o.connection_id = :tmdb ORDER BY o.media_title_id, o.at_number DESC, o.id',
            [...$kept->bindings, ':tmdb' => [$sites->tmdb, SQLITE3_INTEGER]],
            'compare providers kept orders of series',
            LogCategory::forClass(self::class),
        );
        if ($listed->isFailure()) {
            return $listed;
        }
        if ($named->isFailure()) {
            return $named;
        }
        if ($orders->isFailure()) {
            return $orders;
        }
        $counts = [];
        foreach ($listed->getValue() as $row) {
            $site = RowCast::int($row['connection_id'] ?? null) === $sites->tvdb ? 'tvdb' : 'tmdb';
            $counts[RowCast::int($row['media_title_id'] ?? null)][$site][RowCast::int($row['season_number'] ?? null)] = RowCast::int($row['episode_count'] ?? null);
        }
        $names = [];
        $slugs = [];
        foreach ($named->getValue() as $row) {
            $name = RowCast::string($row['episode_order_name'] ?? null);
            $site = RowCast::int($row['connection_id'] ?? null) === $sites->tvdb ? 'tvdb' : 'tmdb';
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $names[$titleId][$site] = $name !== '' ? $name : RowCast::string($row['episode_order'] ?? null);
            if ($site === 'tvdb') {
                $slugs[$titleId] = RowCast::string($row['slug'] ?? null);
            }
        }
        $kept = [];
        foreach ($orders->getValue() as $row) {
            $name = RowCast::string($row['name'] ?? null);
            $kept[RowCast::int($row['media_title_id'] ?? null)][] = [
                'name'     => $name !== '' ? $name : RowCast::string($row['episode_order'] ?? null),
                'seasons'  => self::seasonCounts(RowCast::string($row['seasons_json'] ?? null)),
                'atNumber' => RowCast::nullableInt($row['at_number'] ?? null),
            ];
        }
        $out = [];
        foreach ($titleIds as $titleId) {
            $tvdb = $counts[$titleId]['tvdb'] ?? [];
            $tmdb = $counts[$titleId]['tmdb'] ?? [];
            ksort($tvdb);
            ksort($tmdb);
            $out[$titleId] = [
                'tvdb'      => $tvdb,
                'tmdb'      => $tmdb,
                'tvdbOrder' => $names[$titleId]['tvdb'] ?? '',
                'tmdbOrder' => $names[$titleId]['tmdb'] ?? '',
                'tvdbSlug'  => $slugs[$titleId] ?? '',
                'orders'    => $kept[$titleId] ?? [],
            ];
        }

        return Result::successWithArray($out, 'Seasons of both sites read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The FROM and WHERE of Only on TVDB or TMDB from `media_titles mt`: the title's record on the
     * having site as `h`, the lacking site's attempt as `a`, and the person's choices for it as `c`.
     */
    private function missing(CompareSide $side, CompareSites $sites, ?TitleSearch $search, MetadataProviderMatchState $state): SqlFragment
    {
        $allocator = new SqlPlaceholderAllocator('compare_missing');
        $kinds = SqlFragment::inList('mt.kind', [MediaKind::Movie->titleKind(), MediaKind::Series->titleKind()], $allocator);
        $searched = self::searched($search, $allocator);
        $reason = $state === MetadataProviderMatchState::NotFound
            ? '(c.not_on_provider_at IS NOT NULL OR (a.state = :state AND c.confirmed_at IS NULL))'
            : '(a.state = :state AND c.not_on_provider_at IS NULL AND c.confirmed_at IS NULL)';
        // Every title the reason keeps has an attempt in that state or a mark that it is not on the
        // lacking site, so the few titles that do are read first, rather than every fetched title.
        $marked = $state === MetadataProviderMatchState::NotFound
            ? ' UNION SELECT media_title_id FROM metadataprovider_title_choices WHERE service = :lacks_service AND not_on_provider_at IS NOT NULL'
            : '';

        return new SqlFragment(
            'JOIN metadataprovider_titles h ON h.media_title_id = mt.id AND h.connection_id = :has AND h.fetched = 1 AND h.provider_id <> \'\'
             LEFT JOIN "runtime"."metadataprovider_match_attempts" a ON a.media_title_id = mt.id AND a.connection_id = :lacks
             LEFT JOIN metadataprovider_title_choices c ON c.media_title_id = mt.id AND c.service = :lacks_service
             WHERE mt.id IN (SELECT media_title_id FROM "runtime"."metadataprovider_match_attempts" WHERE connection_id = :lacks AND state = :state' . $marked . ')
               AND ' . $kinds->sql . '
               AND NOT EXISTS (SELECT 1 FROM metadataprovider_titles l WHERE l.media_title_id = mt.id AND l.connection_id = :lacks AND l.provider_id <> \'\')
               AND ' . $reason . ($searched === null ? '' : ' AND ' . $searched->sql),
            [
                ...$kinds->bindings,
                ...($searched->bindings ?? []),
                ':has'           => [$sites->of($side->has()), SQLITE3_INTEGER],
                ':lacks'         => [$sites->of($side->lacks()), SQLITE3_INTEGER],
                ':lacks_service' => [$sites->type($side->lacks()), SQLITE3_TEXT],
                ':state'         => [$state->value, SQLITE3_TEXT],
            ],
        );
    }

    /**
     * The FROM and WHERE of Unlinked Records from `media_titles mt`: the having site's record as
     * `h` and the lacking site's as `l`, both fetched.
     */
    private function unlinked(CompareSide $side, CompareSites $sites, string $names, ?TitleSearch $search): SqlFragment
    {
        $allocator = new SqlPlaceholderAllocator('compare_unlinked');
        $kinds = SqlFragment::inList('mt.kind', array_map(static fn(MediaKind $kind): string => $kind->titleKind(), $side->recordKinds()), $allocator);
        $searched = self::searched($search, $allocator);
        $named = 'l.' . self::idColumn($side->has());
        $which = match ($names) {
            'other' => 'COALESCE(' . $named . ', 0) <> 0 AND CAST(' . $named . ' AS TEXT) <> h.provider_id',
            'none'  => 'COALESCE(' . $named . ', 0) = 0',
            default => '(COALESCE(' . $named . ', 0) = 0 OR CAST(' . $named . ' AS TEXT) <> h.provider_id)',
        };

        return new SqlFragment(
            'JOIN metadataprovider_titles h ON h.media_title_id = mt.id AND h.connection_id = :has AND h.fetched = 1 AND h.provider_id <> \'\'
             JOIN metadataprovider_titles l ON l.media_title_id = mt.id AND l.connection_id = :lacks AND l.fetched = 1 AND l.provider_id <> \'\'
             WHERE ' . $kinds->sql . ' AND ' . $which . ($searched === null ? '' : ' AND ' . $searched->sql),
            [
                ...$kinds->bindings,
                ...($searched->bindings ?? []),
                ':has'   => [$sites->of($side->has()), SQLITE3_INTEGER],
                ':lacks' => [$sites->of($side->lacks()), SQLITE3_INTEGER],
            ],
        );
    }

    /**
     * The FROM and WHERE of Different Seasons: each series' seasons on both sites as one text per
     * site in `s`, such as `1:13,2:13`, kept where both sites list some and the two differ.
     */
    private function splits(CompareSites $sites, ?TitleSearch $search): SqlFragment
    {
        $allocator = new SqlPlaceholderAllocator('compare_splits');
        $searched = self::searched($search, $allocator);

        return new SqlFragment(
            "FROM (SELECT v.media_title_id,
                          group_concat(CASE WHEN v.connection_id = :tvdb THEN v.season_number || ':' || v.episode_count END, ',' ORDER BY v.season_number) AS tvdb,
                          group_concat(CASE WHEN v.connection_id = :tmdb THEN v.season_number || ':' || v.episode_count END, ',' ORDER BY v.season_number) AS tmdb
                     FROM metadataprovider_volumes v
                    WHERE v.connection_id IN (:tvdb, :tmdb) AND v.season_number > 0 AND v.episode_count > 0
                    GROUP BY v.media_title_id) s
             JOIN media_titles mt ON mt.id = s.media_title_id AND mt.kind = :series
            WHERE s.tvdb IS NOT NULL AND s.tmdb IS NOT NULL AND s.tvdb <> s.tmdb" . ($searched === null ? '' : ' AND ' . $searched->sql),
            [
                ...($searched->bindings ?? []),
                ':tvdb'   => [$sites->tvdb, SQLITE3_INTEGER],
                ':tmdb'   => [$sites->tmdb, SQLITE3_INTEGER],
                ':series' => [MediaKind::Series->titleKind(), SQLITE3_TEXT],
            ],
        );
    }

    /**
     * The condition that a TMDB order Tabularr keeps for series `s` splits its seasons as
     * TheTVDB's do, over the same text {@see self::splits()} builds.
     */
    private static function orderSplitsAsTvdb(): string
    {
        return "EXISTS (SELECT 1 FROM metadataprovider_episode_orders o
                         WHERE o.media_title_id = s.media_title_id AND o.connection_id = :tmdb
                           AND (SELECT group_concat(j.key || ':' || j.value, ',' ORDER BY CAST(j.key AS INTEGER)) FROM json_each(o.seasons_json) j
                                 WHERE CAST(j.key AS INTEGER) > 0 AND j.value > 0) = s.tvdb)";
    }

    /**
     * The search's condition on `mt`, and for a search of digits, also on the ids every site holds
     * for the title.
     */
    private static function searched(?TitleSearch $search, SqlPlaceholderAllocator $allocator): ?SqlFragment
    {
        if ($search === null) {
            return null;
        }
        $text = $allocator->next();
        $condition = $search->condition('mt', $text);
        if (!ctype_digit($search->text)) {
            return $condition;
        }
        $id = $allocator->next();

        return new SqlFragment(
            '(' . $condition->sql . ' OR EXISTS (SELECT 1 FROM metadataprovider_titles sx WHERE sx.media_title_id = mt.id AND sx.provider_id = ' . $id . '))',
            [...$condition->bindings, $id => [$search->text, SQLITE3_TEXT]],
        );
    }

    /**
     * The episodes of each season of a kept order, from its `seasons_json`, such as `{"1":12}`,
     * and none from text that is no such object.
     *
     * @return array<int, int>
     */
    private static function seasonCounts(string $json): array
    {
        $error = null;
        $decoded = Json::decodeValue($json, $error);
        $seasons = [];
        foreach (is_array($decoded) ? $decoded : [] as $season => $count) {
            if (is_numeric($season) && is_int($count)) {
                $seasons[(int) $season] = $count;
            }
        }
        ksort($seasons);

        return $seasons;
    }

    /** The column of a provider's row that holds a title's id on the site of a scheme. */
    private static function idColumn(ExternalIdScheme $scheme): string
    {
        return $scheme === ExternalIdScheme::Tvdb ? 'tvdb_id' : 'tmdb_id';
    }

    private static function idText(mixed $value): string
    {
        $id = RowCast::nullableInt($value);

        return $id === null || $id === 0 ? '' : (string) $id;
    }
}
