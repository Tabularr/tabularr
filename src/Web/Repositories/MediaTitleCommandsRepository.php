<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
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

/**
 * Reads what the title commands and the right-click Copy submenu say about a title: how many
 * files its folder holds, and the title, year, episode and IDs behind a set of rows.
 *
 * A row is a file by its id or a folder by its path. A folder belongs to the title whose
 * folder it is or sits inside, found through `media_titles.title_path`, so the answer does not
 * depend on how the libraries are configured.
 */
final class MediaTitleCommandsRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $factory, LoggerInterface $logger)
    {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The live files under a title's folder, and the volumes the title's files there fall in.
     * A film kept loose in a movie path has its own file as its title path, so the file stored at
     * exactly that path counts too.
     *
     * The file count covers every file, as the folder commands do. The path range names its
     * index, because the planner otherwise reads every live row through `deleted_at`: 250 ms
     * against 0.4 ms on the reference library for a title of 19 files.
     *
     * @return Result<array{files: int, volumes: int}>
     */
    public function folderCounts(int $titleId, string $titlePath): Result
    {
        $path = PathNormalizer::normalize($titlePath);
        if ($titleId < 1 || $path === '') {
            return Result::successWithArray(['files' => 0, 'volumes' => 0], 'No title folder to count.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        [$lo, $hi] = PathNormalizer::prefixRange($path);
        $row = $this->runner->fetchOne(
            'SELECT
                (SELECT COUNT(*) FROM media_files INDEXED BY idx_media_files_path_range
                  WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi)
                + (SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND file_path = :path) AS files,
                (SELECT COUNT(DISTINCT me.media_volume_id)
                   FROM media_items mi
                   JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                   JOIN media_entry_items mei ON mei.media_item_id = mi.id
                   JOIN media_entries me ON me.id = mei.media_entry_id
                  WHERE mi.media_title_id = :title_id
                    AND (mf.file_path = :path OR (mf.file_path >= :lo AND mf.file_path < :hi))
                    AND me.media_volume_id IS NOT NULL) AS volumes',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT], ':path' => [$path, SQLITE3_TEXT], ':title_id' => [$titleId, SQLITE3_INTEGER]],
            'folderCounts',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue();

        return Result::successWithArray([
            'files' => RowCast::int($value['files'] ?? 0),
            'volumes' => RowCast::int($value['volumes'] ?? 0),
        ]);
    }

    /**
     * Each file's title and the episode or track it holds, with a track's MusicBrainz track, in
     * the order given. A file with no title is left out.
     *
     * @param list<int> $fileIds
     * @return Result<list<MediaCopyRow>>
     */
    public function fileRows(array $fileIds): Result
    {
        $titles = [];
        $entries = [];
        $trackIds = [];
        foreach (array_chunk($fileIds, SettingsRegistry::MEDIA_COPY_VALUES_ID_CHUNK) as $chunk) {
            $in = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator('file'), SQLITE3_INTEGER);
            $rows = $this->runner->fetchAll(
                'SELECT mf.id, mi.media_title_id
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE mf.id IN (' . $in->sql . ') AND mi.media_title_id IS NOT NULL',
                $in->bindings,
                'fileRows:titles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titles[RowCast::int($row['id'] ?? 0)] = RowCast::int($row['media_title_id'] ?? 0);
            }
            $rows = $this->runner->fetchAll(
                "SELECT mf.id, mv.number AS volume_number, me.number AS entry_number, COALESCE(me.name, '') AS entry_name,
                        COALESCE(me.musicbrainz_track_id, '') AS musicbrainz_track_id
                   FROM media_files mf
                   JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
                   JOIN media_entries me ON me.id = mei.media_entry_id
                   LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id
                  WHERE mf.id IN (" . $in->sql . ')
                  ORDER BY mf.id, mei.position, me.number',
                $in->bindings,
                'fileRows:entries',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $trackId = trim(RowCast::string($row['musicbrainz_track_id'] ?? null));
                if ($trackId !== '') {
                    $trackIds[RowCast::int($row['id'] ?? 0)][] = $trackId;
                }
                $number = RowCast::nullableInt($row['entry_number'] ?? null);
                if ($number !== null) {
                    $entries[RowCast::int($row['id'] ?? 0)][] = [
                        'volume' => RowCast::nullableInt($row['volume_number'] ?? null),
                        'number' => $number,
                        'name' => trim(RowCast::string($row['entry_name'] ?? null)),
                    ];
                }
            }
        }

        $list = [];
        foreach ($fileIds as $id) {
            if (($titles[$id] ?? 0) > 0) {
                $list[] = new MediaCopyRow('file:' . $id, $titles[$id], $entries[$id] ?? [], $trackIds[$id] ?? []);
            }
        }

        return Result::successWithArray($list);
    }

    /**
     * Each folder's title, the one whose folder it is or sits inside, in the order given. A
     * folder outside every title is left out.
     *
     * @param list<string> $folderPaths
     * @return Result<list<MediaCopyRow>>
     */
    public function folderRows(array $folderPaths): Result
    {
        $candidates = [];
        foreach ($folderPaths as $folderPath) {
            $path = PathNormalizer::normalize($folderPath);
            while ($path !== '' && $path !== '/' && $path !== '.') {
                $candidates[$path] = true;
                $parent = dirname($path);
                $path = $parent === $path ? '' : $parent;
            }
        }
        if ($candidates === []) {
            return Result::successWithArray([]);
        }

        $byPath = [];
        foreach (array_chunk(array_keys($candidates), SettingsRegistry::MEDIA_COPY_VALUES_ID_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders(array_map('strval', $chunk), new SqlPlaceholderAllocator('path'), SQLITE3_TEXT);
            $rows = $this->runner->fetchAll(
                'SELECT id, title_path FROM media_titles WHERE title_path IN (' . $in->sql . ')',
                $in->bindings,
                'folderRows',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $byPath[RowCast::string($row['title_path'] ?? null)] = RowCast::int($row['id'] ?? 0);
            }
        }

        $list = [];
        foreach ($folderPaths as $folderPath) {
            // The nearest title folder wins, which is the folder's own title.
            $path = PathNormalizer::normalize($folderPath);
            while ($path !== '' && $path !== '/' && $path !== '.' && !isset($byPath[$path])) {
                $parent = dirname($path);
                $path = $parent === $path ? '' : $parent;
            }
            if (isset($byPath[$path])) {
                $list[] = new MediaCopyRow('folder:' . $folderPath, $byPath[$path], []);
            }
        }

        return Result::successWithArray($list);
    }

    /**
     * The titles behind a set of rows, keyed by id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, MediaCopyTitle>>
     */
    public function titles(array $titleIds): Result
    {
        $titles = [];
        foreach (array_chunk($titleIds, SettingsRegistry::MEDIA_COPY_VALUES_ID_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator('title'), SQLITE3_INTEGER);
            $rows = $this->runner->fetchAll(
                "SELECT id, COALESCE(title, '') AS title, release_year, COALESCE(kind, '') AS kind, title_path,
                        tvdb_id, tmdb_id, COALESCE(imdb_id, '') AS imdb_id, musicbrainz_artist_id,
                        musicbrainz_release_group_id, musicbrainz_release_id
                   FROM media_titles WHERE id IN (" . $in->sql . ')',
                $in->bindings,
                'titles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? 0);
                $titles[$id] = new MediaCopyTitle(
                    id: $id,
                    title: trim(RowCast::string($row['title'] ?? null)),
                    year: RowCast::nullableInt($row['release_year'] ?? null) ?? 0,
                    kind: RowCast::string($row['kind'] ?? null),
                    path: RowCast::string($row['title_path'] ?? null),
                    tvdbId: self::externalId($row['tvdb_id'] ?? null),
                    tmdbId: self::externalId($row['tmdb_id'] ?? null),
                    imdbId: trim(RowCast::string($row['imdb_id'] ?? null)),
                    musicBrainzArtistId: trim(RowCast::string($row['musicbrainz_artist_id'] ?? null)),
                    musicBrainzReleaseGroupId: trim(RowCast::string($row['musicbrainz_release_group_id'] ?? null)),
                    musicBrainzReleaseId: trim(RowCast::string($row['musicbrainz_release_id'] ?? null)),
                );
            }
        }

        return Result::successWithArray($titles);
    }

    /** A numeric site ID as text, or empty when it is missing or zero. */
    private static function externalId(mixed $value): string
    {
        $id = RowCast::nullableInt($value);

        return $id !== null && $id > 0 ? (string) $id : '';
    }
}
