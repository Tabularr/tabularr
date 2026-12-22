<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleYear;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\ReleaseSampleRule;
use App\MediaManager\MediaManagerWinningRow;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/** Reads what a `.plexmatch` is planned from: the series, its videos, and its items on the media servers. */
class PlexmatchSeriesRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly EpisodeParserFactory $parsers,
        private readonly LibraryOptionsFactory $options,
        private readonly ShownEpisodeRepository $shown,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The series of a title folder, or null for one that is none.
     *
     * @return Result<PlexmatchSeries|null>
     */
    public function atPath(string $titlePath, string $tmdb, string $tvdb): Result
    {
        return $this->series('mt.title_path = :value', [$titlePath, SQLITE3_TEXT], $tmdb, $tvdb);
    }

    /** @return Result<PlexmatchSeries|null> */
    public function find(int $titleId, string $tmdb, string $tvdb): Result
    {
        return $this->series('mt.id = :value', [$titleId, SQLITE3_INTEGER], $tmdb, $tvdb);
    }

    /**
     * What the enabled media servers call the series, where they matched it to this work.
     *
     * @return Result<list<array{connection: string, remote_id: string}>>
     */
    public function items(int $titleId): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            "SELECT DISTINCT c.config_key, s.remote_id
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND " . ConnectionInUseSql::row('c') . "
              WHERE s.media_title_id = :media_title_id AND s.matched_another_work = 0 AND s.remote_id IS NOT NULL AND s.remote_id <> ''
              ORDER BY c.config_key, s.remote_id",
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'plexmatch items',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'connection' => RowCast::string($row['config_key'] ?? null),
            'remote_id'  => RowCast::string($row['remote_id'] ?? null),
        ], $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The media servers whose last sync found the series matched to another work, by the key of
     * the connection.
     *
     * @return Result<list<string>>
     */
    public function matchedToAnotherWork(int $titleId): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT c.config_key
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND ' . ConnectionInUseSql::row('c') . '
              WHERE s.media_title_id = :media_title_id AND s.matched_another_work = 1
              ORDER BY c.config_key',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'plexmatch matched to another work',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['config_key'] ?? null), $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The libraries of a media server that a sync has read in full, by the server's own key, so a
     * series that none of them listed then is one the server did not hold.
     *
     * @return Result<list<string>>
     */
    public function readLibraries(string $connectionKey): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            "SELECT l.remote_library_id
               FROM mediaserver_libraries l
               JOIN connections c ON c.id = l.connection_id AND " . ConnectionInUseSql::row('c') . "
              WHERE c.config_key = :connection AND l.last_walked_at <> ''
              ORDER BY l.remote_library_id",
            [':connection' => [$connectionKey, SQLITE3_TEXT]],
            'plexmatch libraries read',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['remote_library_id'] ?? null), $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * What the last sync of a media server stored of each of its episodes of the series: the number
     * at which the server lists it, in the order it showed the series in then, its GUID, title, date,
     * and provider IDs, whether the wrong episode guard marks it as shown wrong, and the file it
     * holds, by its path on this machine. With them comes that order, the show's own or else its
     * library's, as the server names it, '' where none was stored.
     *
     * @return Result<array{order: string, episodes: list<array{remoteId: string, season: int, number: int, guid: string, title: string, date: string|null, ids: array<string, list<string>>, wrong: bool, path: string}>}>
     */
    public function listedOn(int $titleId, string $connectionKey): Result
    {
        $order = $this->runner->fetchOne(
            "SELECT MIN(COALESCE(NULLIF(s.remote_episode_order, ''),
                    (SELECT l.episode_order FROM mediaserver_libraries l WHERE l.connection_id = s.connection_id AND l.remote_library_id = s.remote_library_id), '')) AS shown_order,
                    COUNT(DISTINCT COALESCE(NULLIF(s.remote_episode_order, ''),
                    (SELECT l.episode_order FROM mediaserver_libraries l WHERE l.connection_id = s.connection_id AND l.remote_library_id = s.remote_library_id), '')) AS orders
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND c.config_key = :connection
              WHERE s.media_title_id = :media_title_id AND s.matched_another_work = 0",
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection' => [$connectionKey, SQLITE3_TEXT]],
            'plexmatch stored order',
            LogCategory::forClass(self::class),
        );
        if ($order->isFailure()) {
            return $order;
        }
        $rows = $this->runner->fetchAll(
            "SELECT s.remote_id, s.volume_number, s.entry_number, s.guid, s.title, s.originally_available_at, s.tmdb_id, s.tvdb_id, s.imdb_id, s.shown_episode, mf.file_path
               FROM media_entries me
              CROSS JOIN mediaserver_entries s ON s.media_entry_id = me.id
               JOIN connections c ON c.id = s.connection_id AND c.config_key = :connection
               JOIN mediaserver_files f ON f.connection_id = s.connection_id AND f.remote_id = s.remote_id
               JOIN media_files mf ON mf.id = f.media_file_id
              WHERE me.media_title_id = :media_title_id AND s.volume_number IS NOT NULL AND s.entry_number IS NOT NULL
              ORDER BY s.volume_number, s.entry_number, s.remote_id, mf.file_path",
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection' => [$connectionKey, SQLITE3_TEXT]],
            'plexmatch stored episodes',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $id = static fn(mixed $value): array => RowCast::string($value) === '' ? [] : [RowCast::string($value)];
        $stored = $order->getValue();
        // A series whose items show two orders has no one order the episodes were listed in.
        $shown = RowCast::int($stored['orders'] ?? null) === 1 ? RowCast::string($stored['shown_order'] ?? null) : '';

        return Result::successWithArray(['order' => $shown, 'episodes' => array_map(static fn(array $row): array => [
            'remoteId' => RowCast::string($row['remote_id'] ?? null),
            'season'   => RowCast::int($row['volume_number'] ?? null),
            'number'   => RowCast::int($row['entry_number'] ?? null),
            'guid'     => RowCast::string($row['guid'] ?? null),
            'title'    => RowCast::string($row['title'] ?? null),
            'date'     => RowCast::nullableString($row['originally_available_at'] ?? null),
            'ids'      => array_filter(['tmdb' => $id($row['tmdb_id'] ?? null), 'tvdb' => $id($row['tvdb_id'] ?? null), 'imdb' => $id($row['imdb_id'] ?? null)], static fn(array $ids): bool => $ids !== []),
            'wrong'    => ShownEpisodeKind::tryFrom(RowCast::string($row['shown_episode'] ?? null)) !== null,
            'path'     => RowCast::string($row['file_path'] ?? null),
        ], $rows->getValue())], '', LogLevel::Debug);
    }

    /**
     * The other media servers that hold the series, with the order each last read stored that it
     * shows the series in: the show's own order, or its library's where the show sets none, as the
     * server names it. A server read before any order was stored says ''.
     *
     * @param string $exceptConnection The key of the connection left out.
     * @return Result<list<array{connection: string, name: string, type: string, order: string}>>
     */
    public function ordersElsewhere(int $titleId, string $exceptConnection): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            "SELECT c.config_key, c.name, c.type, MIN(COALESCE(NULLIF(s.remote_episode_order, ''),
                    (SELECT l.episode_order FROM mediaserver_libraries l WHERE l.connection_id = s.connection_id AND l.remote_library_id = s.remote_library_id), '')) AS shown_order
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND " . ConnectionInUseSql::row('c') . "
              WHERE s.media_title_id = :media_title_id AND s.matched_another_work = 0 AND c.config_key <> :except
              GROUP BY c.config_key, c.name, c.type
              ORDER BY c.name COLLATE NOCASE, c.config_key",
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':except' => [$exceptConnection, SQLITE3_TEXT]],
            'plexmatch readers elsewhere',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'connection' => RowCast::string($row['config_key'] ?? null),
            'name'       => RowCast::string($row['name'] ?? null),
            'type'       => RowCast::string($row['type'] ?? null),
            'order'      => RowCast::string($row['shown_order'] ?? null),
        ], $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The series among these folders a run may change, as the enabled media servers call them: the
     * ones that have a file of the app's, the ones whose files do not fit TMDB's Aired order, and the
     * ones a media server shows a file of as the wrong episode.
     *
     * @param list<string> $titlePaths
     * @return Result<array<string, array<string, string>>> the title's name by connection and the server's id of it
     */
    public function remoteTitles(array $titlePaths): Result
    {
        $titles = [];
        foreach (array_chunk($titlePaths, 500) as $chunk) {
            $in = SqlFragment::inList('mt.title_path', $chunk, new SqlPlaceholderAllocator());
            /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
            $rows = $this->runner->fetchAll(
                "SELECT /* bulk-read-allow: one row per server item of the 500 series of a chunk */ DISTINCT c.config_key, s.remote_id, mt.title, mt.release_year
                   FROM media_titles mt
                   JOIN mediaserver_titles s ON s.media_title_id = mt.id AND s.matched_another_work = 0 AND s.remote_id IS NOT NULL AND s.remote_id <> ''
                   JOIN connections c ON c.id = s.connection_id AND " . ConnectionInUseSql::row('c') . "
                  WHERE " . $in->sql . " AND mt.kind = :kind
                    AND (EXISTS (SELECT 1 FROM plexmatch_files f WHERE f.folder_path = mt.title_path OR f.media_title_id = mt.id)
                         OR EXISTS (SELECT 1 FROM metadataprovider_titles p JOIN " . EpisodeMapTitles::TABLE . " m ON m.provider_title_id = p.id WHERE p.media_title_id = mt.id AND m.episodes_fit IS NOT NULL AND NOT (p.episode_order = 'aired' AND m.episodes_fit = 1))
                         OR EXISTS (SELECT 1 FROM media_entries me CROSS JOIN mediaserver_entries se ON se.media_entry_id = me.id WHERE me.media_title_id = mt.id AND se.shown_episode IS NOT NULL AND +se.connection_id IN " . ConnectionInUseSql::IN_USE_IDS . "))",
                $in->bindings + [':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
                'plexmatch run titles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $year = RowCast::int($row['release_year'] ?? null);
                $titles[RowCast::string($row['config_key'] ?? null)][RowCast::string($row['remote_id'] ?? null)] = TitleYear::name(RowCast::string($row['title'] ?? null), $year);
            }
        }

        return Result::successWithArray($titles, '', LogLevel::Debug);
    }

    /**
     * The series' videos on disk that hold episodes, with the numbers their names state and the
     * lengths MediaInfo read of them.
     *
     * @return Result<list<PlexmatchSourceFile>> By path.
     */
    public function files(PlexmatchSeries $series): Result
    {
        /* sql-identifier: listsFile() is literal SQL over a column of this statement */
        $rows = $this->runner->fetchAll(
            "SELECT mf.file_path, mf.file_extension, mei.media_entry_id, mv.number AS season, me.number, g.duration, " . MediaManagerWinningRow::listsFile('mf.id') . " AS listed
               FROM media_items mi
              CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               LEFT JOIN mediainfo_general_tracks g ON g.media_file_id = mf.id
               JOIN media_entry_items mei ON mei.media_item_id = mi.id
               JOIN media_entries me ON me.id = mei.media_entry_id
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE mi.media_title_id = :media_title_id
              ORDER BY mf.file_path, mei.position",
            [':media_title_id' => [$series->id, SQLITE3_INTEGER]],
            'plexmatch videos',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $primary = array_fill_keys(FileTypeService::primaryMediaExtensions(), true);
        /** @var array<string, array{entries: list<int>, places: list<string>, listed: bool, sample: bool, seconds: float|null}> $byPath */
        $byPath = [];
        foreach ($rows->getValue() as $row) {
            $filePath = RowCast::string($row['file_path'] ?? null);
            $path = self::below($series->titlePath, $filePath);
            if ($path !== '' && isset($primary[strtolower(RowCast::string($row['file_extension'] ?? null))])) {
                $listed = RowCast::int($row['listed'] ?? null) === 1;
                $byPath[$path] ??= ['entries' => [], 'places' => [], 'listed' => $listed, 'sample' => !$listed && ReleaseSampleRule::isNamedOrFiledAsSampleIn($filePath, $series->titlePath), 'seconds' => RowCast::nullableFloat($row['duration'] ?? null)];
                $byPath[$path]['entries'][] = RowCast::int($row['media_entry_id'] ?? null);
                $season = RowCast::nullableInt($row['season'] ?? null);
                if ($season !== null) {
                    $byPath[$path]['places'][] = $season . ':' . RowCast::int($row['number'] ?? null);
                }
            }
        }
        $parser = $this->parsers->create($this->options->create()->getEpisodeRangePattern());
        $files = [];
        foreach ($byPath as $path => $held) {
            $read = $parser->parse(basename((string) $path));
            $named = array_map(static fn(int $episode): string => $read->getSeason() . ':' . $episode, $read->getSeason() === null ? [] : $read->getEpisodes());
            $files[] = new PlexmatchSourceFile((string) $path, $held['entries'], $named !== [] ? $named : $held['places'], $named !== [], $held['listed'], $held['sample'], $held['seconds']);
        }

        return Result::successWithArray($files, '', LogLevel::Debug);
    }

    /**
     * Whether the library holds a video in a folder or below it, as of its last scan. A scan says that
     * a file is gone only where its disk is there.
     *
     * @return Result<bool>
     */
    public function holdsVideo(string $folder): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange(rtrim(PathNormalizer::normalize($folder), '/'));
        $of = SqlFragment::inList('file_extension', FileTypeService::extensionsIn(FileTypeService::CATEGORY_VIDEO), new SqlPlaceholderAllocator());
        $found = $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_files WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi AND ' . $of->sql . ')',
            $of->bindings + [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'plexmatch videos below a folder',
            LogCategory::forClass(self::class),
        );

        return $found->isFailure() ? $found : Result::successWithBool($found->getValue() === 1, '', LogLevel::Debug);
    }

    /** A file's path in the series folder with forward slashes, '' when it lies elsewhere. */
    public static function below(string $titlePath, string $filePath): string
    {
        $folder = PathNormalizer::normalize($titlePath) . '/';
        $file = PathNormalizer::toUnix($filePath);
        $head = substr($file, 0, strlen($folder));

        return $head === $folder || PathNormalizer::equalsOnDisk($head, $folder) ? substr($file, strlen($folder)) : '';
    }

    /**
     * @param array{0: int|string, 1: int} $value
     * @return Result<PlexmatchSeries|null>
     */
    private function series(string $where, array $value, string $tmdb, string $tvdb): Result
    {
        /* sql-identifier: $where is one of two literals of this class, and the winning rows are MetadataProviderWinningRow's literals */
        $row = $this->runner->fetchOne(
            'SELECT mt.id, mt.title, mt.title_path, d.status, p.episode_order AS tmdb_order, pm.episodes_fit AS tmdb_fit, v.episode_order AS tvdb_order, vm.episodes_fit AS tvdb_fit,
                    NOT EXISTS (SELECT 1 FROM metadataprovider_titles r WHERE r.media_title_id = mt.id) AS read_by_no_scan
               FROM media_titles mt
               LEFT JOIN media_title_details d ON d.media_title_id = mt.id
               LEFT JOIN metadataprovider_titles p ON p.id = ' . MetadataProviderWinningRow::rowIdSql('mt.id', ':tmdb') . '
               LEFT JOIN metadataprovider_titles v ON v.id = ' . MetadataProviderWinningRow::rowIdSql('mt.id', ':tvdb')
               . EpisodeMapTitles::joinSql('p', 'pm') . EpisodeMapTitles::joinSql('v', 'vm') . '
              WHERE mt.kind = :kind AND ' . $where,
            [':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT], ':value' => $value, ':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT]],
            'plexmatch series',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        if (!is_array($row->getValue())) {
            /** @var Result<PlexmatchSeries|null> */
            return Result::success('No series there.', LogLevel::Debug);
        }
        $series = PlexmatchSeries::fromRow($row->getValue());
        $marked = $this->shownWrong($series->id);
        if ($marked->isFailure()) {
            return $marked;
        }
        $shown = $this->shown->seriesOnServers([$series->id]);
        if ($shown->isFailure()) {
            return $shown;
        }
        // The cells of the series' Episode Matching card count the same files, so the task never skips what
        // the card offers it for. A special counts only where the guard marks it.
        $wrong = $marked->getValue();
        $notKnown = [];
        foreach ($shown->getValue()[$series->id] ?? [] as $server) {
            $wrong[$server['key']] = max($wrong[$server['key']] ?? 0, $server['another'] + $server['unmatched']);
            $notKnown[$server['key']] = $server['unknown'];
        }

        return Result::successWithObject($series->withShownWrong(array_filter($wrong), $notKnown), '', LogLevel::Debug);
    }

    /**
     * How many of the series' files each enabled media server showed as the wrong episode or as no
     * episode at its last sync, by the key of the server's connection.
     *
     * @return Result<array<string, int>>
     */
    private function shownWrong(int $titleId): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            "SELECT c.config_key, COUNT(*) AS files
               FROM media_entries me
              CROSS JOIN mediaserver_entries se ON se.media_entry_id = me.id
               JOIN connections c ON c.id = se.connection_id AND " . ConnectionInUseSql::row('c') . "
              WHERE me.media_title_id = :media_title_id AND se.shown_episode IS NOT NULL AND +se.connection_id IN " . ConnectionInUseSql::IN_USE_IDS . "
              GROUP BY c.config_key",
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'plexmatch files shown wrong',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $counts = [];
        foreach ($rows->getValue() as $row) {
            $counts[RowCast::string($row['config_key'] ?? null)] = RowCast::int($row['files'] ?? null);
        }

        return Result::successWithArray($counts, '', LogLevel::Debug);
    }
}
