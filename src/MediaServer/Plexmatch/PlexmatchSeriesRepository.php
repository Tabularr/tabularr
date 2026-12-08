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
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleYear;
use App\Library\Extensions\FileTypeService;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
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
        $rows = $this->runner->fetchAll(
            "SELECT DISTINCT c.config_key, s.remote_id
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND c.enabled = 1 AND c.deleted_at IS NULL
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
            $rows = $this->runner->fetchAll(
                "SELECT /* bulk-read-allow: one row per server item of the 500 series of a chunk */ DISTINCT c.config_key, s.remote_id, mt.title, mt.release_year
                   FROM media_titles mt
                   JOIN mediaserver_titles s ON s.media_title_id = mt.id AND s.matched_another_work = 0 AND s.remote_id IS NOT NULL AND s.remote_id <> ''
                   JOIN connections c ON c.id = s.connection_id AND c.enabled = 1 AND c.deleted_at IS NULL
                  WHERE " . $in->sql . " AND mt.kind = :kind
                    AND (EXISTS (SELECT 1 FROM plexmatch_files f WHERE f.folder_path = mt.title_path OR f.media_title_id = mt.id)
                         OR EXISTS (SELECT 1 FROM metadataprovider_titles p WHERE p.media_title_id = mt.id AND p.episodes_fit IS NOT NULL AND NOT (p.episode_order = 'aired' AND p.episodes_fit = 1))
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
     * The series' videos on disk that hold episodes, with the numbers their names state.
     *
     * @return Result<list<PlexmatchSourceFile>> By path.
     */
    public function files(PlexmatchSeries $series): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT mf.file_path, mf.file_extension, mei.media_entry_id, mv.number AS season, me.number
               FROM media_items mi
              CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               JOIN media_entry_items mei ON mei.media_item_id = mi.id
               JOIN media_entries me ON me.id = mei.media_entry_id
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE mi.media_title_id = :media_title_id AND mi.kind = 'entry'
              ORDER BY mf.file_path, mei.position",
            [':media_title_id' => [$series->id, SQLITE3_INTEGER]],
            'plexmatch videos',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $primary = array_fill_keys(FileTypeService::primaryMediaExtensions(), true);
        /** @var array<string, array{entries: list<int>, places: list<string>}> $byPath */
        $byPath = [];
        foreach ($rows->getValue() as $row) {
            $path = self::below($series->titlePath, RowCast::string($row['file_path'] ?? null));
            if ($path !== '' && isset($primary[strtolower(RowCast::string($row['file_extension'] ?? null))])) {
                $byPath[$path] ??= ['entries' => [], 'places' => []];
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
            $files[] = new PlexmatchSourceFile((string) $path, $held['entries'], $named !== [] ? $named : $held['places'], $named !== []);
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
            'SELECT mt.id, mt.title, mt.title_path, d.status, p.episode_order AS tmdb_order, p.episodes_fit AS tmdb_fit, v.episode_order AS tvdb_order, v.episodes_fit AS tvdb_fit
               FROM media_titles mt
               LEFT JOIN media_title_details d ON d.media_title_id = mt.id
               LEFT JOIN metadataprovider_titles p ON p.id = ' . MetadataProviderWinningRow::rowIdSql('mt.id', ':tmdb') . '
               LEFT JOIN metadataprovider_titles v ON v.id = ' . MetadataProviderWinningRow::rowIdSql('mt.id', ':tvdb') . '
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
        $wrong = $this->shownWrong($series->id);

        return $wrong->isFailure() ? $wrong : Result::successWithObject($series->withShownWrong($wrong->getValue()), '', LogLevel::Debug);
    }

    /**
     * How many of the series' files each enabled media server showed as the wrong episode or as no
     * episode at its last sync, by the key of the server's connection.
     *
     * @return Result<array<string, int>>
     */
    private function shownWrong(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT c.config_key, COUNT(*) AS files
               FROM media_entries me
              CROSS JOIN mediaserver_entries se ON se.media_entry_id = me.id
               JOIN connections c ON c.id = se.connection_id AND c.enabled = 1 AND c.deleted_at IS NULL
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
