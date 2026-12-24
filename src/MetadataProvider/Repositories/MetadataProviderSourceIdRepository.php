<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderTitleSources;

/**
 * Reads the movie and series titles a metadata provider pass covers, with the ids their media
 * manager and media server satellites hold and the media manager's name and year.
 *
 * Each source answers through its winning row, so a media server item that repeats an NFO file
 * Tabularr wrote names no id. Music titles are left out, because no metadata provider serves albums.
 *
 * The ids that anchor a title's match are read from every connection, a connection that is off among
 * them, unlike the values the merge reads. An id is evidence of which work a title is, and a title
 * whose anchor went away is searched again by its name, so turning a media manager off would send
 * every title it anchored to a search that may match another work or none.
 */
class MetadataProviderSourceIdRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The given titles that are movies or series, with each source's ids, keyed by title id.
     *
     * @param list<int> $titleIds
     * @param list<string> $sourceOrder `MetadataSource` values, the order the ids are listed in.
     * @return Result<array<int, MetadataProviderTitleSources>>
     */
    public function sourcesFor(array $titleIds, array $sourceOrder): Result
    {
        $services = MediaServerService::cases();
        $select = ['mt.id AS title_id', 'mt.kind', 'mt.title_path', 'st.tmdb_id AS servarr_tmdb', 'st.tvdb_id AS servarr_tvdb', 'st.imdb_id AS servarr_imdb', 'st.title AS servarr_title', 'st.year AS servarr_year', 'st.id AS servarr_row', 'st.connection_id AS servarr_connection', 'st.remote_id AS servarr_remote'];
        $joins = ['LEFT JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id', everyConnection: true)];
        foreach ($services as $service) {
            $alias = $service->tableAlias() . 't';
            foreach (ExternalIdScheme::cases() as $scheme) {
                $select[] = $alias . '.' . $scheme->value . '_id AS ' . $service->value . '_' . $scheme->value;
            }
            $joins[] = 'LEFT JOIN mediaserver_titles ' . $alias . ' ON ' . $alias . '.id = ' . MediaServerWinningRow::titleWinningIdSubquery('mt.id', $service, withEchoes: false, everyConnection: true);
        }

        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 400) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('mt.id', $chunk, $allocator);
            $kinds = SqlFragment::inList('mt.kind', [MediaKind::Movie->titleKind(), MediaKind::Series->titleKind()], $allocator);
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the select list and joins are literals built from enum cases above */
                'SELECT ' . implode(', ', $select) . ' FROM media_titles mt ' . implode(' ', $joins)
                . ' WHERE ' . $in->sql . ' AND ' . $kinds->sql,
                [...$in->bindings, ...$kinds->bindings],
                'metadata provider source ids',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $kind = MediaKind::fromTitleKind(RowCast::nullableString($row['kind'] ?? null));
                if ($kind === null) {
                    continue;
                }
                $ids = [];
                foreach ($sourceOrder as $source) {
                    $held = self::idsOf($row, $source);
                    if ($held !== []) {
                        $ids[$source] = $held;
                    }
                }
                $titleId = RowCast::int($row['title_id'] ?? null);
                $year = RowCast::nullableInt($row['servarr_year'] ?? null);
                $out[$titleId] = new MetadataProviderTitleSources(
                    $titleId,
                    $kind,
                    RowCast::string($row['title_path'] ?? null),
                    $ids,
                    trim(RowCast::string($row['servarr_title'] ?? null)),
                    $year !== null && $year > 0 ? $year : null,
                    self::managerKey($row),
                );
            }
        }

        return Result::successWithArray($out, 'Source IDs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The episode orders the media manager and media servers name for the given series, with
     * each title's path, keyed by title id. The media manager answers through its winning row,
     * and the media servers through the lowest connection whose row names an order, and within
     * it the row {@see MediaServerWinningRow::titleOrderBy()} ranks first. `mediaServerName` is
     * '' for an order the server names only by its id, and `mediaServerGroup` the TMDB episode
     * group that order is, or ''. `nfoGroup` is the active group of the NFO file that speaks for the title,
     * or '' where `$readsNfo` answers that its folder reads none.
     *
     * @param list<int> $titleIds
     * @param \Closure(string): bool $readsNfo
     * @return Result<array<int, array{path: string, mediaManager: string, mediaManagerName: string, mediaServer: string, mediaServerName: string, mediaServerGroup: string, nfoGroup: string, nfoGroupName: string}>>
     */
    public function episodeOrderSources(array $titleIds, \Closure $readsNfo): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 400) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('mt.id', $chunk, $allocator);
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the winning row subquery is a literal built from constants */
                'SELECT mt.id AS title_id, mt.title_path, st.episode_order AS mm_order, st.episode_order_name AS mm_name,
                        mso.episode_order AS ms_order, NULLIF(mso.remote_episode_order_name, mso.remote_episode_order) AS ms_name, mso.episode_order_group AS ms_group,
                        nfo.episode_group AS nfo_group, nfo.episode_group_name AS nfo_name, nfof.file_path AS nfo_path
                   FROM media_titles mt
                   LEFT JOIN nfo_titles nfo ON nfo.media_title_id = mt.id AND nfo.is_winner = 1 AND nfo.episode_group IS NOT NULL
                   LEFT JOIN nfo_files nfof ON nfof.id = nfo.nfo_file_id AND nfof.deleted_at IS NULL
                   LEFT JOIN mediaserver_titles mso ON mso.id =
                        (SELECT ms.id FROM mediaserver_titles ms JOIN media_titles msk ON msk.id = ms.media_title_id
                          WHERE ms.media_title_id = mt.id AND ms.episode_order IS NOT NULL AND ms.matched_another_work = 0' . MediaServerWinningRow::inUsePredicate('ms') . '
                          ORDER BY ' . MediaServerWinningRow::titleOrderBy('ms', 'msk.kind') . ' LIMIT 1)' . MediaServerWinningRow::inUsePredicate('mso') . '
                   LEFT JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
                  WHERE ' . $in->sql,
                $in->bindings,
                'metadata provider episode order sources',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $nfoPath = RowCast::string($row['nfo_path'] ?? null);
                $readsIt = $nfoPath !== '' && $readsNfo($nfoPath);
                $out[RowCast::int($row['title_id'] ?? null)] = [
                    'path'             => RowCast::string($row['title_path'] ?? null),
                    'mediaManager'     => RowCast::string($row['mm_order'] ?? null),
                    'mediaManagerName' => RowCast::string($row['mm_name'] ?? null),
                    'mediaServer'      => RowCast::string($row['ms_order'] ?? null),
                    'mediaServerName'  => RowCast::string($row['ms_name'] ?? null),
                    'mediaServerGroup' => RowCast::string($row['ms_group'] ?? null),
                    'nfoGroup'         => $readsIt ? RowCast::string($row['nfo_group'] ?? null) : '',
                    'nfoGroupName'     => $readsIt ? RowCast::string($row['nfo_name'] ?? null) : '',
                ];
            }
        }

        return Result::successWithArray($out, 'Episode order sources read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every movie and series title in the library, for a pass with no directories.
     *
     * @return Result<list<int>>
     */
    public function allTitleIds(): Result
    {
        $kinds = SqlFragment::inList('kind', [MediaKind::Movie->titleKind(), MediaKind::Series->titleKind()], new SqlPlaceholderAllocator());
        $ids = $this->runner->fetchColumnList(
            /* bulk-read-allow: one int per movie and series title, tens of thousands on a large library */
            'SELECT id FROM media_titles WHERE ' . $kinds->sql . ' ORDER BY id',
            $kinds->bindings,
            'metadata provider titles in every library',
            LogCategory::forClass(self::class),
        );
        if ($ids->isFailure()) {
            return $ids;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $ids->getValue()), 'Titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Which sources have answered for each given title: the connections in use whose media manager
     * or media server holds a row for it, and whether a media manager was asked and found nothing,
     * keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{connections: list<int>, probed: bool}>>
     */
    public function answeredFor(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('mt.id', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: ConnectionInUseSql and the winning row builders give static SQL over literal aliases */
            $rows = $this->runner->fetchAll(
                'SELECT mt.id,
                        (SELECT group_concat(connection_id) FROM (
                            SELECT connection_id FROM mediamanager_titles WHERE media_title_id = mt.id AND ' . ConnectionInUseSql::predicate('connection_id') . '
                            UNION SELECT connection_id FROM mediaserver_titles WHERE media_title_id = mt.id AND ' . ConnectionInUseSql::predicate('connection_id') . ')) AS connections,
                        EXISTS (SELECT 1 FROM mediamanager_title_absences p WHERE p.media_title_id = mt.id) AS probed
                   FROM media_titles mt WHERE ' . $in->sql,
                $in->bindings,
                'sources that answered for metadata provider titles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $connections = RowCast::string($row['connections'] ?? null);
                $out[RowCast::int($row['id'] ?? null)] = [
                    'connections' => $connections === '' ? [] : array_map(intval(...), explode(',', $connections)),
                    'probed'      => RowCast::int($row['probed'] ?? null) === 1,
                ];
            }
        }

        return Result::successWithArray($out, 'Answered sources read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The ids a source holds in a row whose columns are named `<source>_<scheme>`, each kept
     * only in its scheme's shape.
     *
     * @param array<string, mixed> $row
     * @return array<value-of<ExternalIdScheme>, string>
     */
    public static function idsOf(array $row, string $source): array
    {
        if ($source !== MetadataSource::SERVARR && MediaServerService::tryFrom($source) === null) {
            return [];
        }
        $ids = [];
        foreach (ExternalIdScheme::cases() as $scheme) {
            $value = trim(RowCast::string($row[$source . '_' . $scheme->value] ?? null));
            if ($scheme === ExternalIdScheme::Imdb ? preg_match('/^tt\d+$/', $value) === 1 : preg_match('/^[1-9]\d*$/', $value) === 1) {
                $ids[$scheme->value] = $value;
            }
        }

        return $ids;
    }

    /**
     * The media manager's entry the title stands on, its connection and remote id, or its row
     * when the manager gave no remote id. '' when no media manager holds the title. It reads the
     * row's `servarr_row`, `servarr_connection` and `servarr_remote` columns.
     *
     * @param array<string, mixed> $row
     */
    public static function managerKey(array $row): string
    {
        $rowId = RowCast::nullableInt($row['servarr_row'] ?? null);
        if ($rowId === null) {
            return '';
        }
        $remote = trim(RowCast::string($row['servarr_remote'] ?? null));

        return $remote === '' ? 'row:' . $rowId : RowCast::int($row['servarr_connection'] ?? null) . ':' . $remote;
    }
}
