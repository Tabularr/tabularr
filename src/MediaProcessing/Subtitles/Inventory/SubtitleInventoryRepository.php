<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaInfo\Models\MediaInfoText;

/**
 * The database reads behind the subtitle inventory: the videos of a scope, their episode
 * identity, their stored text tracks and runtimes, and the subtitle files the library
 * indexed. Every read is bounded by an id list, a folder list or a limit.
 */
final class SubtitleInventoryRepository
{
    /** Ids per statement, well under SQLite's bound parameter limit. */
    private const int CHUNK = 500;

    /** The most indexed subtitle rows one read returns, far above any folder's count. */
    private const int INDEXED_SUBTITLE_LIMIT = 20_000;

    private const string CATEGORY = self::class;

    private const string TEXT_TRACK_COLUMNS = 'media_file_id, stream_order, stream_kind_order, track_id, unique_id,'
        . ' format, codec_id, element_count, title, language, language_normalized, service_kind, "default", "forced"';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The live videos among `$ids`, by path.
     *
     * @param list<int> $ids
     * @param list<string> $videoExtensions lower case, without dots
     * @return Result<list<InventoryVideoRow>>
     */
    public function findVideosByIds(array $ids, array $videoExtensions): Result
    {
        $videos = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $names = new SqlPlaceholderAllocator();
            $idRun = SqlBoundValues::of($chunk, $names, SQLITE3_INTEGER);
            $extensionIn = SqlFragment::inList('LOWER(mf.file_extension)', $videoExtensions, $names);

            $result = $this->runner->fetchAll(
                'SELECT mf.id, mf.file_path, mf.filename, mf.file_size, mf.file_mtime, COALESCE(mt.title, \'\') AS title
                 FROM media_files mf
                 LEFT JOIN media_items mi ON mi.id = mf.media_item_id
                 LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
                 WHERE mf.id IN (' . $idRun->sql . ') AND mf.deleted_at IS NULL
                   AND ' . $extensionIn->sql,
                $idRun->bindings + $extensionIn->bindings,
                'findVideosByIds',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($result->isFailure()) {
                return $result;
            }
            foreach ($result->getValue() as $row) {
                $videos[] = InventoryVideoRow::fromRow($row);
            }
        }

        usort($videos, static fn(InventoryVideoRow $left, InventoryVideoRow $right): int => strnatcasecmp($left->filePath, $right->filePath));

        return Result::successWithArray($videos, count($videos) . ' videos read by ID.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The live videos under a folder, at any depth, by path, at most `$limit` of them.
     *
     * @param list<string> $videoExtensions lower case, without dots
     * @return Result<list<InventoryVideoRow>>
     */
    public function findVideosUnderFolder(string $folder, array $videoExtensions, int $limit): Result
    {
        $names = new SqlPlaceholderAllocator();
        $scope = PathScopeCondition::directoryFragment($folder, $names);
        if ($scope === null) {
            return Result::invalidArgumentFailure('No folder was given.', LogLevel::Error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $extensionIn = SqlFragment::inList('LOWER(mf.file_extension)', $videoExtensions, $names);

        $result = $this->runner->fetchAll(
            'SELECT mf.id, mf.file_path, mf.filename, mf.file_size, mf.file_mtime, COALESCE(mt.title, \'\') AS title
             FROM media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . '
             LEFT JOIN media_items mi ON mi.id = mf.media_item_id
             LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
             WHERE mf.deleted_at IS NULL AND ' . $scope->sql . '
               AND ' . $extensionIn->sql . '
             ORDER BY mf.file_path
             LIMIT :limit',
            $scope->bindings + $extensionIn->bindings + [':limit' => [$limit, SQLITE3_INTEGER]],
            'findVideosUnderFolder',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $videos = array_map(InventoryVideoRow::fromRow(...), $result->getValue());
        usort($videos, static fn(InventoryVideoRow $left, InventoryVideoRow $right): int => strnatcasecmp($left->filePath, $right->filePath));

        return Result::successWithArray($videos, count($videos) . ' videos read under ' . LogText::path($folder) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Each video's episodes from the identity chain, in entry position order.
     *
     * @param list<int> $ids
     * @return Result<array<int, list<array{season: int|null, episode: int, name: string}>>>
     */
    public function findEpisodes(array $ids): Result
    {
        $episodes = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $idRun = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $result = $this->runner->fetchAll(
                'SELECT mf.id AS media_file_id, mv.number AS season, me.number AS episode, COALESCE(me.name, \'\') AS name
                 FROM media_files mf
                 JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
                 JOIN media_entries me ON me.id = mei.media_entry_id
                 JOIN media_volumes mv ON mv.id = me.media_volume_id
                 WHERE mf.id IN (' . $idRun->sql . ')
                 ORDER BY mf.id, mei.position',
                $idRun->bindings,
                'findEpisodes',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($result->isFailure()) {
                return $result;
            }
            foreach ($result->getValue() as $row) {
                $episodes[RowCast::int($row['media_file_id'] ?? null)][] = [
                    'season' => RowCast::nullableInt($row['season'] ?? null),
                    'episode' => RowCast::int($row['episode'] ?? null),
                    'name' => RowCast::string($row['name'] ?? null),
                ];
            }
        }

        return Result::successWithArray($episodes, 'Episodes read for ' . count($episodes) . ' videos.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The title of a video's episodes, which joins the titles of several with a plus sign, as Sonarr does in a file name.
     *
     * @param list<array{season: int|null, episode: int, name: string}> $episodes One video's of {@see findEpisodes()}.
     */
    public static function titleOf(array $episodes): string
    {
        return implode(' + ', array_unique(array_filter(array_column($episodes, 'name'), static fn(string $name): bool => $name !== '')));
    }

    /**
     * Each video's stored text tracks, in stream order.
     *
     * @param list<int> $ids
     * @return Result<array<int, list<MediaInfoText>>>
     */
    public function findTextTracks(array $ids): Result
    {
        $tracks = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $idRun = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $result = $this->runner->fetchAll(
                'SELECT ' . self::TEXT_TRACK_COLUMNS . '
                 FROM mediainfo_text_tracks
                 WHERE media_file_id IN (' . $idRun->sql . ')
                 ORDER BY media_file_id, stream_order, id',
                $idRun->bindings,
                'findTextTracks',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($result->isFailure()) {
                return $result;
            }
            foreach ($result->getValue() as $row) {
                $decoded = MediaInfoText::fromRow($row)->log($this->resultHandler, __METHOD__);
                if ($decoded->isFailure()) {
                    return $decoded;
                }
                $track = $decoded->getValue();
                $tracks[$track->mediaFileId][] = $track;
            }
        }

        return Result::successWithArray($tracks, 'Text tracks read for ' . count($tracks) . ' videos.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Each video's runtime in seconds, from its stored General track.
     *
     * @param list<int> $ids
     * @return Result<array<int, float>>
     */
    public function findRuntimes(array $ids): Result
    {
        $runtimes = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $idRun = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $result = $this->runner->fetchAll(
                'SELECT media_file_id, duration FROM mediainfo_general_tracks
                 WHERE media_file_id IN (' . $idRun->sql . ') AND duration IS NOT NULL',
                $idRun->bindings,
                'findRuntimes',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($result->isFailure()) {
                return $result;
            }
            foreach ($result->getValue() as $row) {
                $runtimes[RowCast::int($row['media_file_id'] ?? null)] = RowCast::float($row['duration'] ?? null);
            }
        }

        return Result::successWithArray($runtimes, 'Runtimes read for ' . count($runtimes) . ' videos.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The live subtitle files the library indexed directly inside `$folders`.
     *
     * The `directory` column compares without case, so a row is kept only when its folder
     * is spelled exactly as asked.
     *
     * @param list<string> $folders
     * @param list<string> $extensions lower case, without dots
     * @return Result<list<array{id: int, file_path: string}>>
     */
    public function findIndexedSubtitles(array $folders, array $extensions): Result
    {
        if ($folders === []) {
            return Result::successWithArray([], 'No folders to read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $wanted = array_fill_keys($folders, true);
        $files = [];
        foreach (array_chunk(array_values(array_unique($folders)), self::CHUNK) as $chunk) {
            $names = new SqlPlaceholderAllocator();
            $folderRun = SqlFragment::placeholders($chunk, $names, SQLITE3_TEXT);
            $extensionIn = SqlFragment::inList('LOWER(file_extension)', $extensions, $names);

            $result = $this->runner->fetchAll(
                'SELECT id, file_path, directory FROM media_files
                 WHERE deleted_at IS NULL AND directory IN (' . $folderRun->sql . ')
                   AND ' . $extensionIn->sql . '
                 LIMIT ' . self::INDEXED_SUBTITLE_LIMIT,
                $folderRun->bindings + $extensionIn->bindings,
                'findIndexedSubtitles',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($result->isFailure()) {
                return $result;
            }
            foreach ($result->getValue() as $row) {
                if (!isset($wanted[RowCast::string($row['directory'] ?? null)])) {
                    continue;
                }
                $files[] = ['id' => RowCast::int($row['id'] ?? null), 'file_path' => RowCast::string($row['file_path'] ?? null)];
            }
        }

        return Result::successWithArray($files, count($files) . ' indexed subtitle files read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
