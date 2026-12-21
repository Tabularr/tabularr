<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;
use App\Core\Files\FileTypeService;
use App\MediaManager\MediaManagerWinningRow;
use App\Config\Model\MediaKind;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * The reads {@see AirDateFilePlacer} places a file named by its air date with: the video files of a
 * series no Sonarr manages that stand on no episode, and the episodes of some air dates in the order
 * Tabularr numbers the series by.
 */
class AirDateFileRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The live video files of these series that stand on no episode, where no media manager in use
     * manages the series, by series, each with its path and its series' folder. A file a media
     * manager lists is left out too, because that manager places it.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array{folder: string, files: array<int, string>}>> The paths by file.
     */
    public function filesOnNoEpisode(array $titleIds): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $titles = SqlBoundList::in('mt.id', $titleIds, $allocator);
        $extensions = SqlBoundList::in('lower(mf.file_extension)', FileTypeService::primaryMediaExtensions(), $allocator);
        // CROSS JOIN keeps the read inside the series. Without it the planner may start at the live files.
        /* sql-identifier: the bound lists are placeholder lists of this method, and the kinds, the winning row, and listsFile() are literal SQL */
        $rows = $this->runner->fetchAll(
            "SELECT /* bulk-read-allow: the files of one chunk of series that stand on no episode */ mt.id AS title, mt.title_path, mf.id, mf.file_path
               FROM media_titles mt
              CROSS JOIN media_items mi ON mi.media_title_id = mt.id AND mi.kind = '" . MediaItemKind::MEDIA . "'
              CROSS JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
              WHERE " . $titles->sql . " AND mt.kind = '" . MediaKind::Series->titleKind() . "' AND " . $extensions->sql . "
                AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id)
                AND NOT (mt.title_path <> '' AND mt.title_path = mf.file_path)
                AND " . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . ' IS NULL
                AND NOT ' . MediaManagerWinningRow::listsFile('mf.id') . '
              ORDER BY mt.id, mf.file_path',
            $titles->bindings + $extensions->bindings,
            'series files on no episode to place by their air date',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $files = [];
        foreach ($rows->getValue() as $row) {
            $title = RowCast::int($row['title'] ?? null);
            $files[$title]['folder'] = RowCast::string($row['title_path'] ?? null);
            $files[$title]['files'][RowCast::int($row['id'] ?? null)] = RowCast::string($row['file_path'] ?? null);
        }

        return Result::successWithArray($files, 'Series files on no episode read.', LogLevel::Debug);
    }

    /**
     * The episodes of these air dates in the order Tabularr numbers the series by, TMDB's row `$tmdb` or
     * TheTVDB's row `$tvdb` as {@see MetadataProviderNumberingRow} names it, by date, each episode once,
     * the numbered seasons first and then the specials, each in the order of its numbers. An episode the
     * order lists twice is listed at its first place. Whether that order is an absolute one comes along,
     * because the episodes then also take their absolute numbers.
     *
     * @param non-empty-list<string> $dates
     * @return Result<array{absolute: bool, episodes: array<string, list<MetadataProviderEpisode>>}>
     */
    public function episodesOn(int $titleId, string $tmdb, string $tvdb, array $dates): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $days = SqlBoundList::in('e.air_date', $dates, $allocator);
        $numbering = 'CASE WHEN ' . MetadataProviderNumberingRow::byTvdbSql('p', 'v') . ' THEN v.id ELSE p.id END';
        /* sql-identifier: the winning rows and the numbering rule are literal SQL over literal aliases, and the date list is bound */
        $rows = $this->runner->fetchAll(
            'SELECT e.season_number, e.episode_number, e.absolute_number, e.provider_id, e.name, e.air_date, n.episode_order
               FROM media_titles mt
               LEFT JOIN metadataprovider_titles p ON p.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tmdb') . '
               LEFT JOIN metadataprovider_titles v ON v.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tvdb') . '
              CROSS JOIN metadataprovider_titles n ON n.id = ' . $numbering . ' AND n.episodes_fetched = 1
              CROSS JOIN metadataprovider_entries e ON e.media_title_id = mt.id AND e.connection_id = n.connection_id AND e.service = n.service
              WHERE mt.id = :media_title_id AND ' . $days->sql . '
              ORDER BY e.season_number < 1, e.season_number, e.episode_number, e.position, e.id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT]] + $days->bindings,
            'episodes of some air dates in the order a series is numbered by',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $absolute = false;
        $episodes = [];
        $seen = [];
        foreach ($rows->getValue() as $row) {
            $absolute = RowCast::string($row['episode_order'] ?? null) === EpisodeOrder::Absolute->value;
            $providerId = RowCast::string($row['provider_id'] ?? null);
            if ($providerId !== '' && isset($seen[$providerId])) {
                continue;
            }
            $seen[$providerId] = true;
            $date = RowCast::string($row['air_date'] ?? null);
            $episodes[$date][] = new MetadataProviderEpisode(
                RowCast::int($row['season_number'] ?? null),
                RowCast::int($row['episode_number'] ?? null),
                RowCast::nullableInt($row['absolute_number'] ?? null),
                $providerId,
                RowCast::string($row['name'] ?? null),
                $date,
                null,
            );
        }

        return Result::successWithArray(['absolute' => $absolute, 'episodes' => $episodes], 'Episodes of the air dates read.', LogLevel::Debug);
    }

    /**
     * The episodes among these numbers of one season of a series that hold a live video file.
     *
     * @param non-empty-list<int> $numbers
     * @return Result<list<int>> Their numbers.
     */
    public function numbersHoldingAVideo(int $titleId, int $season, array $numbers): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlBoundList::in('me.number', $numbers, $allocator);
        $extensions = SqlBoundList::in('lower(mf.file_extension)', FileTypeService::primaryMediaExtensions(), $allocator);
        /* sql-identifier: the bound lists are placeholder lists of this method */
        $read = $this->runner->fetchColumnList(
            'SELECT DISTINCT me.number
               FROM media_volumes mv
              CROSS JOIN media_entries me ON me.media_volume_id = mv.id
              CROSS JOIN media_entry_items mei ON mei.media_entry_id = me.id
              CROSS JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
              WHERE mv.media_title_id = :media_title_id AND mv.number = :season AND ' . $in->sql . ' AND ' . $extensions->sql,
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':season' => [$season, SQLITE3_INTEGER]] + $in->bindings + $extensions->bindings,
            'episodes of an air date that hold a video',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithArray(array_map(RowCast::int(...), $read->getValue()), 'Episodes holding a video read.', LogLevel::Debug);
    }
}
