<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\SameIdentitySql;
use App\Library\Models\MediaFile;

/**
 * Reads media_files rows one file or one id set at a time: by path, by id, by item or title,
 * the change-detection candidates a scan matches against, and a title's companion files.
 *
 * A file record is transient, where the identity chain it links to is durable. See
 * {@see MediaIdentityRepository} and `docs/MEDIA_IDENTITY.md`. {@see MediaFileLifecycleRepository}
 * writes one file's transitions, {@see MediaFileScopeRepository} reads over a path or folder
 * scope, and {@see MediaFileRemovalRepository} removes rows in bulk.
 */
class MediaFileRepository
{
    /**
     * The most rows {@see findDeletedBetween()} reads. A restore sets aside a video's parts and
     * their few files, and a range that holds more is a purge, which no restore brings back.
     */
    private const int DELETED_BETWEEN_LIMIT = 1000;

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
    }

    /**
     * The self-write custody fingerprint for a path: the file_size and file_mtime this app
     * recorded when it last produced the file living there, or null when the newest live row at
     * that path was not produced by this app.
     *
     * The evidence is `media_file_events`. Every disposition that changed a file writes a
     * `media_file_events` row whose `new_media_file_id` points at the resulting row, through
     * {@see \App\Tasks\Execution\History\TaskRunHistory::recordDurableDisposition()}, on both
     * the job-scoped and the job-less branch. The presence of such an event is therefore the
     * durable record of authorship, so no column on `media_files` is needed and none may be
     * added. See
     * {@see \App\Core\Database\Schema\CurrentSchema::mediaFilesColumnSql()}.
     *
     * The fingerprint is already on the produced row, because the producing inserts in
     * {@see MediaFileLifecycleRepository::replaceProcessedFile()} and
     * {@see MediaFileLifecycleRepository::registerProducedFile()} `stat()` the final path after
     * the rename, and `rename()` preserves mtime, so the stored pair equals what a later
     * `filemtime()` and `filesize()` return for an untouched file.
     *
     * The caller compares this against the live stat and treats only an exact match as custody.
     * See {@see \App\Library\FileUse\Probes\MtimeRecencyProbe}. Provenance alone is never
     * sufficient, because it says this app wrote the file at some point rather than that the
     * bytes are still this app's.
     *
     * @return Result<array{file_size: int, file_mtime: int}|array{}> An empty array means there
     *         is no custody, because no produced row sits at this path. `Result` has no
     *         nullable-array factory, and empty meaning none is the convention the other
     *         array-valued reads on this path use.
     */
    public function findProducedFingerprintByPath(string $path): Result
    {
        if ($path === '') {
            return Result::successWithArray([], 'findProducedFingerprintByPath: empty path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT mf.file_size, mf.file_mtime
             FROM media_files mf
             WHERE mf.file_path = :file_path
               AND mf.deleted_at IS NULL
               AND EXISTS (SELECT 1 FROM media_file_events e WHERE e.new_media_file_id = mf.id)
             ORDER BY mf.id DESC',
            [':file_path' => [$path, SQLITE3_TEXT]],
            'findProducedFingerprintByPath',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithArray([], 'No produced row for path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([
            'file_size'  => RowCast::int($row['file_size'] ?? null),
            'file_mtime' => RowCast::int($row['file_mtime'] ?? null),
        ], 'Produced fingerprint loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a live row with a matching path, size and mtime exists and its current
     * media_title.title_path matches the expected title_path.
     *
     * The title_path guard catches a config change, such as a corrected title_depth, so the
     * scanner reassigns a file whose title_path has drifted.
     */
    public function hasLiveExactPathSizeMtime(string $path, int $fileSize, int $fileMtime, string $titlePath): bool
    {
        $result = $this->sqliteStatementRunner->exists(
            'SELECT 1
             FROM media_files mf
             JOIN media_items mi ON mi.id = mf.media_item_id
             JOIN media_titles mt ON mt.id = mi.media_title_id
             WHERE mf.deleted_at IS NULL
               AND mf.file_path = :file_path
               AND mf.file_size = :file_size
               AND mf.file_mtime = :file_mtime
               AND mt.title_path = :title_path',
            [
                ':file_path'  => [$path, SQLITE3_TEXT],
                ':file_size'  => [$fileSize, SQLITE3_INTEGER],
                ':file_mtime' => [$fileMtime, SQLITE3_INTEGER],
                ':title_path' => [$titlePath, SQLITE3_TEXT],
            ],
            'hasLiveExactPathSizeMtime',
            LogCategory::forClass(self::class),
        );
        return !$result->isFailure() && $result->getValue();
    }

    /**
     * Which of these paths name a file the library has recorded, deleted or not, in the spelling
     * and the order given. A path that names none is a folder, or something the library never held.
     *
     * @param list<string> $paths
     * @return Result<list<string>>
     */
    public function findRecordedFilePaths(array $paths): Result
    {
        /** @var array<string, string> $byNormalized */
        $byNormalized = [];
        foreach ($paths as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized !== '') {
                $byNormalized[$normalized] ??= $path;
            }
        }

        $recorded = [];
        foreach (array_chunk(array_keys($byNormalized), SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_TEXT);
            $result = $this->sqliteStatementRunner->fetchAll(
                'SELECT DISTINCT file_path FROM media_files WHERE file_path IN (' . $in->sql . ')',
                $in->bindings,
                'findRecordedFilePaths',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return Result::databaseFailure($result->getMessage());
            }
            foreach ($result->getValue() as $row) {
                $recorded[RowCast::string($row['file_path'] ?? null)] = true;
            }
        }

        return Result::successWithArray(array_values(array_intersect_key($byNormalized, $recorded)));
    }

    /**
     * The id of the live file the library holds at each of these paths, keyed by the path in the
     * spelling given. A path the library holds no live file at, because the file was deleted or
     * the path names a folder, is left out.
     *
     * @param list<string> $paths
     * @return Result<array<string, int>>
     */
    public function findLiveFileIdsByPaths(array $paths): Result
    {
        /** @var array<string, list<string>> $givenByNormalized */
        $givenByNormalized = [];
        foreach ($paths as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized !== '') {
                $givenByNormalized[$normalized][] = $path;
            }
        }

        $ids = [];
        foreach (array_chunk(array_keys($givenByNormalized), SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_TEXT);
            $result = $this->sqliteStatementRunner->fetchAll(
                'SELECT id, file_path FROM media_files WHERE file_path IN (' . $in->sql . ') AND deleted_at IS NULL',
                $in->bindings,
                'findLiveFileIdsByPaths',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return Result::databaseFailure($result->getMessage());
            }
            foreach ($result->getValue() as $row) {
                foreach ($givenByNormalized[RowCast::string($row['file_path'] ?? null)] ?? [] as $given) {
                    $ids[$given] = RowCast::int($row['id'] ?? null);
                }
            }
        }

        return Result::successWithArray($ids);
    }

    /**
     * Whether a live row without a title sits at `$path` with this size and mtime, and no title
     * holds `$titlePath`. It is the fast path of a file without a title, beside
     * {@see hasLiveExactPathSizeMtime()}.
     */
    public function hasLiveExactPathSizeMtimeWithoutTitle(string $path, int $fileSize, int $fileMtime, string $titlePath): bool
    {
        $result = $this->sqliteStatementRunner->exists(
            'SELECT 1
             FROM media_files mf
             WHERE mf.deleted_at IS NULL
               AND mf.file_path = :file_path
               AND mf.file_size = :file_size
               AND mf.file_mtime = :file_mtime
               AND mf.media_item_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM media_titles mt WHERE mt.title_path = :title_path)',
            [
                ':file_path'  => [$path, SQLITE3_TEXT],
                ':file_size'  => [$fileSize, SQLITE3_INTEGER],
                ':file_mtime' => [$fileMtime, SQLITE3_INTEGER],
                ':title_path' => [$titlePath, SQLITE3_TEXT],
            ],
            'hasLiveExactPathSizeMtimeWithoutTitle',
            LogCategory::forClass(self::class),
        );
        return !$result->isFailure() && $result->getValue();
    }

    /**
     * The id, line, and title of the live row at `$path`, in the form
     * {@see MediaFileLifecycleRepository::insertMediaFile()} stores, or null when no live row lists the
     * path. It is the one seek on the live path index a new file's insert makes first, so a file that
     * a task and a library scan both write lands once. A file without a title has a null line and
     * title. A read the database did not answer is a failure.
     *
     * @return Result<array{media_file_id: int, media_item_id: int|null, media_title_id: int|null}|null>
     */
    public function liveRowOfPath(string $path): Result
    {
        /** @var Result<array{media_file_id: int, media_item_id: int|null, media_title_id: int|null}|null> */
        return $this->sqliteStatementRunner->fetchOne(
            'SELECT mf.id AS media_file_id, mf.media_item_id, mi.media_title_id
               FROM media_files mf
               LEFT JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE mf.deleted_at IS NULL AND mf.file_path = :file_path',
            [':file_path' => [PathNormalizer::normalize($path), SQLITE3_TEXT]],
            'liveRowOfPath',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The live row at `$path`, in the form {@see MediaFileLifecycleRepository::insertMediaFile()}
     * stores, so a task's own spelling finds the row its move just wrote. A file without a title
     * is found too, with a null `media_item_id` and `title_path`. Null means no live row lists the
     * path, and a read the database did not answer is a failure, so no caller takes it for a file
     * the library does not hold.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function findLiveFileByPath(string $path): Result
    {
        $path = PathNormalizer::normalize($path);
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT mf.id AS media_file_id, mf.library_id, mf.file_path, mf.media_item_id,
                    mf.file_size, mf.file_mtime,
                    COALESCE((SELECT json_group_array(x) FROM (SELECT mei.media_entry_id AS x FROM media_entry_items mei WHERE mei.media_item_id = mi.id ORDER BY mei.position)), \'[]\') AS media_entry_ids,
                    (SELECT mei.media_entry_id FROM media_entry_items mei WHERE mei.media_item_id = mi.id AND mei.position = 1 LIMIT 1) AS primary_media_entry_id,
                    mt.title_path
             FROM media_files mf
             LEFT JOIN media_items mi ON mi.id = mf.media_item_id
             LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
             WHERE mf.deleted_at IS NULL AND mf.file_path = :file_path',
            [':file_path' => [$path, SQLITE3_TEXT]],
            'findLiveFileByPath',
            LogCategory::forClass(self::class),
        );

        return $fetchResult;
    }

    /**
     * A media_files row by id in any state, soft-deleted included, or null when no row has the
     * id. StaleTargetResolver uses it to walk an identity chain, and the subtitle upload to check
     * that a video is still where it was. It is a lightweight typed read, and the casting lives
     * here through RowCast so a call site reads typed values. A read the database did not answer
     * is a failure, so no caller takes it for a row that is gone.
     *
     * @return Result<array{id: int, media_item_id: int, file_path: string, deleted_at: string|null, deleted_reason?: string, edge_hash?: string, file_size?: int, file_extension?: string}|null>
     */
    public function findMediaFileById(int $mediaFileId): Result
    {
        if ($mediaFileId < 1) {
            return Result::success();
        }
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, media_item_id, file_path, deleted_at, deleted_reason, edge_hash, file_size, file_extension
             FROM media_files
             WHERE id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findMediaFileById',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::success();
        }
        return Result::successWithArray([
            'id'            => RowCast::int($row['id'] ?? 0),
            'media_item_id' => RowCast::int($row['media_item_id'] ?? 0),
            'file_path'     => RowCast::string($row['file_path'] ?? ''),
            'deleted_at'    => RowCast::nullableString($row['deleted_at'] ?? null),
            ...self::contentFacts($row),
        ]);
    }

    /**
     * What tells a file's content from another's, and why its row left, for a caller that follows a
     * file to where it is now.
     *
     * @param array<string, mixed> $row
     * @return array{deleted_reason: string, edge_hash: string, file_size: int, file_extension: string}
     */
    private static function contentFacts(array $row): array
    {
        return [
            'deleted_reason' => RowCast::string($row['deleted_reason'] ?? ''),
            'edge_hash'      => RowCast::string($row['edge_hash'] ?? ''),
            'file_size'      => RowCast::int($row['file_size'] ?? 0),
            'file_extension' => strtolower(RowCast::string($row['file_extension'] ?? '')),
        ];
    }

    /**
     * The durable identity of a stored path, its row id and media_item_id, in any state
     * including soft-deleted, or null when the database has never seen the path. A read the
     * database did not answer is a failure, so no caller takes it for a path never seen. It is
     * the entry point for {@see \App\Tasks\Execution\Support\StaleTargetResolver}, and the
     * casts live here so the resolver reads typed values.
     *
     * @return Result<array{id: int, media_item_id: int, deleted_at?: string|null, deleted_reason?: string, edge_hash?: string, file_size?: int, file_extension?: string}|null>
     */
    public function findMediaFileIdentityByPath(string $path): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id, media_item_id, deleted_at, deleted_reason, edge_hash, file_size, file_extension
             FROM media_files
             WHERE file_path = :file_path
             ORDER BY id DESC',
            [':file_path' => [$path, SQLITE3_TEXT]],
            'findMediaFileIdentityByPath',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::success('No row lists the path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray([
            'id'            => RowCast::int($row['id'] ?? 0),
            'media_item_id' => RowCast::int($row['media_item_id'] ?? 0),
            'deleted_at'    => RowCast::nullableString($row['deleted_at'] ?? null),
            ...self::contentFacts($row),
        ], '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why the newest deleted row at a stored path was deleted, or null when no deleted row lists
     * the path. A read the database did not answer is a failure.
     *
     * @return Result<string|null>
     */
    public function findLastDeletedReasonByPath(string $path): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT deleted_reason
             FROM media_files
             WHERE file_path = :file_path AND deleted_at IS NOT NULL
             ORDER BY id DESC',
            [':file_path' => [$path, SQLITE3_TEXT]],
            'findLastDeletedReasonByPath',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $reason = RowCast::nullableString($fetchResult->getValue()['deleted_reason'] ?? null);

        return $reason === null ? Result::success() : Result::successWithString($reason);
    }

    /**
     * The id of the newest row a move closed at `$path`, or null when none did. A read the database did
     * not answer is a failure.
     *
     * @return Result<int|null>
     */
    public function findIdOfMovedFile(string $path): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT id FROM media_files
             WHERE file_path = :file_path AND deleted_at IS NOT NULL AND deleted_reason = :moved
             ORDER BY id DESC',
            [':file_path' => [$path, SQLITE3_TEXT], ':moved' => [DeleteReason::MOVED, SQLITE3_TEXT]],
            'findIdOfMovedFile',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();

        return $row === null
            ? Result::success('No move closed a row at the path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithInt(RowCast::int($row['id'] ?? 0));
    }

    /**
     * The modified time of the newest row that a move out of every library, or to another folder, closed
     * at `$path` for a file of this size and edge hash, or null when none did. A read the database did
     * not answer is a failure.
     *
     * @return Result<int|null>
     */
    public function findMtimeOfMovedFile(string $path, int $fileSize, string $edgeHash): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT file_mtime
             FROM media_files
             WHERE file_path = :file_path AND deleted_at IS NOT NULL AND deleted_reason = :moved
               AND file_size = :file_size AND edge_hash = :edge_hash
             ORDER BY id DESC',
            [
                ':file_path' => [$path, SQLITE3_TEXT],
                ':moved'     => [DeleteReason::MOVED, SQLITE3_TEXT],
                ':file_size' => [$fileSize, SQLITE3_INTEGER],
                ':edge_hash' => [$edgeHash, SQLITE3_BLOB],
            ],
            'findMtimeOfMovedFile',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();

        return $row === null
            ? Result::success('No move closed a row of this file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithInt(RowCast::int($row['file_mtime'] ?? 0));
    }

    /**
     * The path of every row of one line by its id, live or deleted, and, for a side file's line, of
     * the line of the video it names, newest first, so the versions of a side file's video are read
     * from the side file's own line. A read the database did not answer is a failure, so no caller
     * takes it for a line without rows.
     *
     * @return Result<array<int, string>>
     */
    public function findVersionPathsWithTheirVideo(int $mediaItemId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, file_path
             FROM media_files
             WHERE media_item_id IN (SELECT :mid UNION ALL SELECT video_item_id FROM media_items WHERE id = :mid AND video_item_id IS NOT NULL)
             ORDER BY id DESC',
            [':mid' => [$mediaItemId, SQLITE3_INTEGER]],
            'findVersionPathsWithTheirVideo',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $paths = [];
        foreach ($fetchResult->getValue() as $row) {
            $paths[RowCast::int($row['id'] ?? null)] = RowCast::string($row['file_path'] ?? null);
        }

        return Result::successWithArray($paths);
    }

    /**
     * The paths of the live files of every line that holds an episode or a track of line
     * `$mediaItemId`, or its film or extra, that line included, newest first: the copies of its
     * episodes, a file that holds one of them alone or beside others, their side files, and the line's
     * own file, as {@see \App\Library\Identity\SameIdentitySql::itemIdsOfItsEntries()} finds them. Each has
     * the IDs of the line's entries that it holds too.
     *
     * @return Result<list<array{id: int, file_path: string, entry_ids: list<int>}>>
     */
    public function findLiveFilesOfIdentity(int $mediaItemId): Result
    {
        if ($mediaItemId < 1) {
            return Result::successWithArray([]);
        }
        $rows = $this->sqliteStatementRunner->fetchAll(
            'SELECT mf.id, mf.file_path,
                    (SELECT GROUP_CONCAT(own.media_entry_id) FROM media_entry_items own JOIN media_entry_items held ON held.media_entry_id = own.media_entry_id
                      WHERE own.media_item_id = i.id AND held.media_item_id = mf.media_item_id) AS entry_ids
               FROM media_items i
              CROSS JOIN media_files mf INDEXED BY idx_media_files_media_item_id ON mf.media_item_id IN (' . SameIdentitySql::itemIdsOfItsEntries('i')->sql . ')
              WHERE i.id = :item AND mf.deleted_at IS NULL
              ORDER BY mf.id DESC',
            [':item' => [$mediaItemId, SQLITE3_INTEGER]],
            'findLiveFilesOfIdentity',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'id'        => RowCast::int($row['id'] ?? null),
            'file_path' => RowCast::string($row['file_path'] ?? null),
            'entry_ids' => ($row['entry_ids'] ?? null) === null ? [] : array_map(intval(...), explode(',', RowCast::string($row['entry_ids']))),
        ], $rows->getValue()));
    }

    /**
     * The live media_files rows for one media_item, newest first, each with its path, when it was
     * first found, and what tells its content from another's. StaleTargetResolver's per-item
     * fallback uses it.
     *
     * @return list<array{id: int, file_path: string, created_at?: string, deleted_reason?: string, edge_hash?: string, file_size?: int, file_extension?: string}>
     */
    public function findLiveFilesByMediaItemId(int $mediaItemId): array
    {
        if ($mediaItemId < 1) {
            return [];
        }
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, file_path, edge_hash, file_size, file_extension, created_at
             FROM media_files
             WHERE media_item_id = :mid AND deleted_at IS NULL
             ORDER BY id DESC',
            [':mid' => [$mediaItemId, SQLITE3_INTEGER]],
            'findLiveFilesByMediaItemId',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return [];
        }

        $rows = [];
        foreach ($fetchResult->getValue() as $row) {
            $rows[] = [
                'id'        => RowCast::int($row['id'] ?? 0),
                'file_path' => RowCast::string($row['file_path'] ?? ''),
                'created_at' => RowCast::string($row['created_at'] ?? ''),
                ...self::contentFacts($row),
            ];
        }
        return $rows;
    }

    /**
     * The live rows whose content signature matches, oldest id first. Rename and move detection
     * asks for candidates rather than for one row.
     *
     * A content signature is not a key. Identical bytes legitimately live at several paths, as
     * the same cover art in two album folders, a Special that duplicates its episode and a
     * `.balance` twin of an mkv all do, and every zero-byte file in the library shares one hash
     * and size. Returning the first row the index yielded made the caller's test of whether the
     * source is still on disk examine that row alone, so one still-present copy hid a sibling
     * that had vanished, and the vanished one's identity was dropped at best and another copy's
     * identity adopted at worst. The caller needs the whole equivalence class to pick the member
     * that moved. See
     * {@see \App\Library\Scanner\FileChangeClassifier::selectVanishedSource()}.
     *
     * `ORDER BY mf.id` is free, because the partial index's entries are already the edge hash,
     * the file size and the rowid, and `id` is the rowid, so the planner reads it in id order
     * without a sort. That is measured: an identical query plan and no temp B-tree. It buys a
     * deterministic, oldest-first candidate order, which is what makes a folder of identical
     * files pair up one to one with their sources rather than resolving by index luck.
     * {@see SettingsRegistry::MOVE_SOURCE_CANDIDATE_LIMIT} says how far the list reaches.
     *
     * An empty list means no live row carries the signature, and a read the database did not
     * answer is a failure, because the scan would otherwise register a moved file as new and
     * leave its history on a row that no file holds.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function findLiveFileCandidatesByEdgeHashAndSize(string $edgeHashBinary, int $fileSize): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT mf.id AS media_file_id, mf.file_path, mf.file_mtime, mf.media_item_id, mf.edge_hash, mi.media_title_id, mt.title_path
             FROM media_files mf
             INNER JOIN media_items mi ON mi.id = mf.media_item_id
             INNER JOIN media_titles mt ON mt.id = mi.media_title_id
             WHERE mf.deleted_at IS NULL AND mf.edge_hash = :edge_hash AND mf.file_size = :file_size
             ORDER BY mf.id
             LIMIT ' . SettingsRegistry::MOVE_SOURCE_CANDIDATE_LIMIT,
            [':edge_hash' => [$edgeHashBinary, SQLITE3_BLOB], ':file_size' => [$fileSize, SQLITE3_INTEGER]],
            'findLiveFileCandidatesByEdgeHashAndSize',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray($this->logCandidates($fetchResult->getValue(), 'Edge hash'));
    }

    /**
     * The newest row of these bytes that a scan closed because another file was at its path, or null. The
     * file of such a row was renamed or moved, or is gone, and the scan that finds its bytes at another
     * path knows which, see {@see \App\Library\Scanner\FileChangeClassifier}.
     * `idx_media_files_edge_replaced` holds these rows alone.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function findReplacedFileByEdgeHashAndSize(string $edgeHashBinary, int $fileSize): Result
    {
        return $this->sqliteStatementRunner->fetchOne(
            "SELECT mf.id AS media_file_id, mf.file_path, mf.media_item_id, mf.edge_hash, mi.media_title_id, mt.title_path
             FROM media_files mf INDEXED BY idx_media_files_edge_replaced
             INNER JOIN media_items mi ON mi.id = mf.media_item_id
             INNER JOIN media_titles mt ON mt.id = mi.media_title_id
             WHERE mf.deleted_reason = 'changed' AND mf.edge_hash = :edge_hash AND mf.file_size = :file_size
             ORDER BY mf.id DESC",
            [':edge_hash' => [$edgeHashBinary, SQLITE3_BLOB], ':file_size' => [$fileSize, SQLITE3_INTEGER]],
            'findReplacedFileByEdgeHashAndSize',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @param  list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function logCandidates(array $rows, string $signature): array
    {
        if ($rows === []) {
            return [];
        }

        $this->logger->debug(sprintf(
            '%s match: %s, first → %s',
            $signature,
            CountFormatter::withNoun(count($rows), 'candidate source', 'candidate sources'),
            RowCast::string($rows[0]['file_path'] ?? ''),
        ), LogCategory::forClass(self::class));

        return $rows;
    }

    /**
     * Finds subtitle sidecars with the video's filename stem in the same directory.
     *
     * @return array<int, array{id:int,file_path:string,file_extension:string,filename:string}>
     */
    public function findSubtitleSiblings(string $filePath): array
    {
        $dir = PathNormalizer::normalize(dirname($filePath)) . '/';
        $stem = strtolower(pathinfo($filePath, PATHINFO_FILENAME));
        // A path range scopes to the directory subtree and PHP then filters to exact direct
        // siblings. The range replaces a `REPLACE(file_path,'\','/') LIKE :prefix` that wrapped
        // the column in a function and used LIKE, which are two independent reasons for the
        // planner to refuse every file_path index. It walked all 137k live rows to find one
        // folder's subtitle files, taking about 35 ms on every open of the subtitle panel. The REPLACE
        // is not reinstated, because file_path is stored forward-slash-normalized on
        // ingestion.
        $scope = PathScopeCondition::directoryFragment(rtrim($dir, '/'), new SqlPlaceholderAllocator());
        if ($scope === null) {
            return [];
        }

        // It carries `/* bulk-read-allow */` because the scope is one file's own directory and
        // the extension filter narrows it to subtitles. The range covers the subtree, so a
        // file sitting at a library root would widen it. Callers supply a media file path,
        // so this scope is limited to its containing directory.
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ id, file_path, file_extension, filename
             FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . "
             WHERE deleted_at IS NULL
               AND LOWER(file_extension) IN ('srt','vtt','ass')
               AND (" . $scope->sql . ')
             ORDER BY filename ASC',
            $scope->bindings,
            'findSubtitleSiblings',
            LogCategory::forClass(self::class),
        );

        $rows = [];
        if (!$fetchResult->isFailure()) {
            foreach ($fetchResult->getValue() as $row) {
                /** @var array{file_path: string, id: int, file_extension: string, filename: string} $row */
                // Confirm the exact parent directory, so no subdirectory nesting is
                // included.
                $rowDir = PathNormalizer::normalize(dirname($row['file_path'])) . '/';
                if ($rowDir !== $dir) {
                    continue;
                }
                $subtitleStem = strtolower(pathinfo($row['filename'], PATHINFO_FILENAME));
                if ($subtitleStem !== $stem && !str_starts_with($subtitleStem, $stem . '.')) {
                    continue;
                }
                $rows[] = [
                    'id'             => RowCast::int($row['id']),
                    'file_path'      => RowCast::string($row['file_path']),
                    'file_extension' => strtolower(RowCast::string($row['file_extension'])),
                    'filename'       => RowCast::string($row['filename']),
                ];
            }
        }
        return $rows;
    }

    /**
     * The item a file row is on, read by its primary key, which a scan asks before it places the
     * row in another title, so it can count the titles the row left.
     *
     * @return Result<int|null> Null when the row has no item or no row has this id.
     */
    public function findItemIdOfFile(int $id): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT media_item_id FROM media_files WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'findItemIdOfFile',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $itemId = RowCast::nullableInt(($fetchResult->getValue() ?? [])['media_item_id'] ?? null);

        return Result::successWithNullableInt($itemId);
    }

    /**
     * The ids and paths of the rows deleted for this reason between two times, oldest first, as
     * the rows a restore set aside together. The range keeps the read to the deleted rows of those
     * moments through `idx_media_files_deleted_at`, whatever the size of the library, and no more
     * than {@see self::DELETED_BETWEEN_LIMIT} come back.
     *
     * @return Result<array<int, string>> Each row's path by its id.
     */
    public function findDeletedBetween(string $reason, string $from, string $to): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, file_path
             FROM media_files
             WHERE deleted_at BETWEEN :from AND :to
               AND deleted_reason = :reason
             ORDER BY deleted_at, id
             LIMIT ' . self::DELETED_BETWEEN_LIMIT,
            [':from' => [$from, SQLITE3_TEXT], ':to' => [$to, SQLITE3_TEXT], ':reason' => [$reason, SQLITE3_TEXT]],
            'findDeletedBetween',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $paths = [];
        foreach ($fetchResult->getValue() as $row) {
            $paths[RowCast::int($row['id'] ?? null)] = RowCast::string($row['file_path'] ?? null);
        }

        return Result::successWithArray($paths, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The file row with this id, whether live or deleted.
     *
     * A failed read is a failure and never null, because a caller that read it as null would
     * treat a file the database did not answer about as a file the library no longer holds.
     *
     * @return Result<MediaFile|null> Null means no row has this id.
     */
    public function findFileById(int $id): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            // mft.trashed_path is joined in rather than selected from mf, because it lives in
            // the media_file_trash_entries side table and `mf.*` would stop carrying it with no symptom,
            // which reads as the row having no trash copy and sends the restore path down its
            // basename-search fallback.
            //
            // `AND mft.deleted_at IS NULL` is there because a ledger row outlives the copy it
            // points at, so a row marked removed reads here as a missing row does. This feeds
            // TrashSourceResolver, FileRestoreService, PlayableFileLocator and the history
            // presenter, and every one of them would otherwise offer a restore of bytes that are
            // gone.
            'SELECT mf.*, mft.trashed_path, mtd.original_language
             FROM media_files mf
             LEFT JOIN media_items mi ON mi.id = mf.media_item_id
             LEFT JOIN media_title_details mtd ON mtd.media_title_id = mi.media_title_id
             LEFT JOIN media_file_trash_entries mft ON mft.media_file_id = mf.id AND mft.deleted_at IS NULL
             WHERE mf.id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'findFileById',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();

        return Result::successWithNullableObject($row === null ? null : MediaFile::fromRow($row), MediaFile::class, '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every live media_file id belonging to any of the given media_title_ids.
     *
     * The query drives from media_items through `idx_media_items_lookup`, and the `CROSS JOIN`
     * pins that order. Written as a plain JOIN with no statistics, SQLite drives from
     * media_files through an index that holds every live row and walks the whole library for
     * each chunk: 12 s for 400 titles on a 706k-file library against 0.007 s pinned.
     * `MediaFileTitleIdsQueryPlanTest` holds the order.
     *
     * A read that fails in any chunk fails the whole answer, because a list without that
     * chunk's files would read as titles with no file.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function findLiveFileIdsByTitleIds(array $titleIds): Result
    {
        return $this->liveFileIdsByChunk(
            $titleIds,
            static fn(string $in): string => 'SELECT mf.id FROM media_items mi
                 CROSS JOIN media_files mf ON mf.media_item_id = mi.id
                 WHERE mi.media_title_id IN (' . $in . ')
                   AND mf.deleted_at IS NULL',
            __FUNCTION__,
        );
    }

    /**
     * Every live media_file id whose item sits on one of the given media_entries. The `CROSS JOIN`
     * pins the order as in {@see findLiveFileIdsByTitleIds()}.
     *
     * @param list<int> $entryIds
     * @return Result<list<int>>
     */
    public function findLiveFileIdsByEntryIds(array $entryIds): Result
    {
        return $this->liveFileIdsByChunk(
            $entryIds,
            static fn(string $in): string => 'SELECT DISTINCT mf.id FROM media_entry_items mei
                 CROSS JOIN media_files mf ON mf.media_item_id = mei.media_item_id
                 WHERE mei.media_entry_id IN (' . $in . ')
                   AND mf.deleted_at IS NULL',
            __FUNCTION__,
        );
    }

    /**
     * Every live media_file id whose item sits on an entry of one of the given media_volumes. The
     * `CROSS JOIN` pins the order as in {@see findLiveFileIdsByTitleIds()}.
     *
     * @param list<int> $volumeIds
     * @return Result<list<int>>
     */
    public function findLiveFileIdsByVolumeIds(array $volumeIds): Result
    {
        return $this->liveFileIdsByChunk(
            $volumeIds,
            static fn(string $in): string => 'SELECT DISTINCT mf.id FROM media_entries me
                 CROSS JOIN media_entry_items mei ON mei.media_entry_id = me.id
                 CROSS JOIN media_files mf ON mf.media_item_id = mei.media_item_id
                 WHERE me.media_volume_id IN (' . $in . ')
                   AND mf.deleted_at IS NULL',
            __FUNCTION__,
        );
    }

    /**
     * The titles the given seasons, episodes, and files belong to, each once, in id order.
     *
     * @param list<int> $volumeIds
     * @param list<int> $entryIds
     * @param list<int> $fileIds
     * @return Result<list<int>>
     */
    public function titleIdsOfRows(array $volumeIds, array $entryIds, array $fileIds): Result
    {
        $titleIds = [];
        $levels = [
            'SELECT DISTINCT media_title_id FROM media_volumes WHERE id IN (%s)' => $volumeIds,
            'SELECT DISTINCT media_title_id FROM media_entries WHERE id IN (%s)' => $entryIds,
            'SELECT DISTINCT mi.media_title_id FROM media_files mf CROSS JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.id IN (%s)' => $fileIds,
        ];
        foreach ($levels as $sql => $ids) {
            $found = $this->liveFileIdsByChunk($ids, static fn(string $in): string => sprintf($sql, $in), __FUNCTION__);
            if ($found->isFailure()) {
                return $found;
            }
            foreach ($found->getValue() as $titleId) {
                $titleIds[$titleId] = true;
            }
        }
        $titleIds = array_keys($titleIds);
        sort($titleIds);

        return Result::successWithArray($titleIds);
    }

    /**
     * @param list<int> $ids
     * @param callable(string): string $sqlFor the query for a run of bound placeholders
     * @return Result<list<int>> The ids in ascending order, or the first chunk's failure.
     */
    private function liveFileIdsByChunk(array $ids, callable $sqlFor, string $context): Result
    {
        $fileIds = [];
        foreach (array_chunk(array_values(array_unique($ids)), SettingsRegistry::METADATA_MERGE_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            /* sql-identifier: a literal query of the callers above around a run of bound placeholders */
            $fetch = $this->sqliteStatementRunner->fetchColumnList($sqlFor($in->sql), $in->bindings, $context, LogCategory::forClass(self::class));
            if ($fetch->isFailure()) {
                return $fetch;
            }
            foreach ($fetch->getValue() as $fileId) {
                $fileIds[] = $fileId;
            }
        }
        sort($fileIds);

        return Result::successWithArray($fileIds);
    }

    /**
     * Resolves many media_files ids to their file paths in one query.
     *
     * It replaces a per-file findFileById() loop when only the path is needed, as it is when
     * resolving title paths for a batch of touched files after a scan. A failed read is a
     * failure rather than an empty map, because the launch of a task and the scan would
     * otherwise read the files as gone.
     *
     * @param int[] $ids
     * @return Result<array<int, string>> media_file_id => file_path, with a missing id omitted.
     */
    public function findFilePathsByIds(array $ids): Result
    {
        return $this->findFilePathsByIdsMatching($ids, false);
    }

    /**
     * Resolves many live media_files ids to their file paths in one query.
     *
     * A failed read is a failure and never an empty map, because an empty map says that none
     * of the files is in the library.
     *
     * @param int[] $ids
     * @return Result<array<int, string>> media_file_id => file_path, with a missing or deleted
     *         id omitted.
     */
    public function findLiveFilePathsByIds(array $ids): Result
    {
        return $this->findFilePathsByIdsMatching($ids, true);
    }

    /**
     * The path, size, and modification time the last scan recorded for each live file, for a
     * check of the files on disk against them.
     *
     * @param list<int> $ids
     * @return Result<array<int, array{file_path: string, file_size: int, file_mtime: int}>>
     *         By media_file_id, with a missing or deleted id, or one with no path, left out.
     */
    public function findLiveDiskRecordsByIds(array $ids): Result
    {
        if ($ids === []) {
            return Result::successWithArray([]);
        }
        $in = SqlBoundValues::of(array_values(array_unique($ids)), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, file_path, file_size, file_mtime FROM media_files WHERE id IN (' . $in->sql . ') AND deleted_at IS NULL',
            $in->bindings,
            'findLiveDiskRecordsByIds',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $records = [];
        foreach ($fetchResult->getValue() as $row) {
            $fileId = RowCast::int($row['id'] ?? 0);
            $filePath = RowCast::string($row['file_path'] ?? '');
            if ($fileId > 0 && $filePath !== '' && $filePath !== '-') {
                $records[$fileId] = [
                    'file_path' => $filePath,
                    'file_size' => RowCast::int($row['file_size'] ?? 0),
                    'file_mtime' => RowCast::int($row['file_mtime'] ?? 0),
                ];
            }
        }

        return Result::successWithArray($records);
    }

    /**
     * The season and episode number of each file's primary entry, for the bulk rename
     * dialog's Episode Order.
     *
     * The primary entry is the item's entry at position 1, and its volume carries the season.
     * A file on no entry is left out of the map.
     *
     * @param list<int> $ids
     * @return Result<array<int, array{season: int, episode: int}>>
     */
    public function findPrimaryEpisodeNumbersByIds(array $ids): Result
    {
        $coordinates = $this->findPrimaryEntryCoordinatesByIds($ids);
        if ($coordinates->isFailure()) {
            return $coordinates;
        }
        $numbers = [];
        foreach ($coordinates->getValue() as $id => $row) {
            if ($row['episode'] !== null) {
                $numbers[$id] = ['season' => $row['season'], 'episode' => $row['episode']];
            }
        }
        return Result::successWithArray($numbers);
    }

    /** The volume id and season number of each file's primary entry.
     * @param list<int> $ids
     * @return Result<array<int, array{season: int, volume_id: int}>>
     */
    public function findPrimarySeasonsByIds(array $ids): Result
    {
        $coordinates = $this->findPrimaryEntryCoordinatesByIds($ids);
        if ($coordinates->isFailure()) {
            return $coordinates;
        }
        return Result::successWithArray(array_map(static fn(array $row): array => ['season' => $row['season'], 'volume_id' => $row['volume_id']], $coordinates->getValue()));
    }

    /**
     * @param list<int> $ids
     * @return Result<array<int, array{season: int, episode: int|null, volume_id: int}>>
     */
    private function findPrimaryEntryCoordinatesByIds(array $ids): Result
    {
        $numbers = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $in = SqlBoundValues::of($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT mf.id AS media_file_id, mv.id AS volume_id, mv.number AS season_number, me.number AS episode_number
                 FROM media_files mf
                 JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id AND mei.position = 1
                 JOIN media_entries me ON me.id = mei.media_entry_id
                 JOIN media_volumes mv ON mv.id = me.media_volume_id
                 WHERE mf.id IN (' . $in->sql . ')',
                $in->bindings,
                'findPrimaryEpisodeNumbersByIds',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            foreach ($fetchResult->getValue() as $row) {
                $season = RowCast::nullableInt($row['season_number'] ?? null);
                $episode = RowCast::nullableInt($row['episode_number'] ?? null);
                if ($season !== null) {
                    $numbers[RowCast::int($row['media_file_id'] ?? null)] = ['season' => $season, 'episode' => $episode, 'volume_id' => RowCast::int($row['volume_id'] ?? null)];
                }
            }
        }

        return Result::successWithArray($numbers);
    }

    /**
     * @param int[] $ids
     * @return Result<array<int, string>>
     */
    private function findFilePathsByIdsMatching(array $ids, bool $liveOnly): Result
    {
        if ($ids === []) {
            return Result::successWithArray([]);
        }

        $in = SqlBoundValues::of(array_values(array_unique(array_map('intval', $ids))), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, file_path FROM media_files WHERE id IN (' . $in->sql . ')'
                . ($liveOnly ? ' AND deleted_at IS NULL' : ''),
            $in->bindings,
            $liveOnly
                ? 'findLiveFilePathsByIds'
                : 'findFilePathsByIds',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $map = [];
        foreach ($fetchResult->getValue() as $row) {
            $fileId = RowCast::int($row['id'] ?? 0);
            $filePath = RowCast::string($row['file_path'] ?? '');
            if ($fileId > 0 && $filePath !== '') {
                $map[$fileId] = $filePath;
            }
        }

        return Result::successWithArray($map);
    }

    /**
     * The distinct titles the given media_files rows belong to.
     *
     * The inverse of {@see MediaFileRemovalRepository::collectFileIdsForTitles()}, and the
     * scan's way of asking about the titles its own moves touched rather than about the
     * library. Soft-deleted rows resolve too, because a relocated row keeps its media_item_id
     * and that link is the question.
     *
     * @param list<int> $fileIds
     * @return Result<list<int>>
     */
    public function collectTitleIdsForFiles(array $fileIds): Result
    {
        if ($fileIds === []) {
            return Result::successWithArray([]);
        }

        $titleIds = [];
        foreach (array_chunk($fileIds, 500) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT DISTINCT mi.media_title_id FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE mf.id IN (' . $in->sql . ')',
                $in->bindings,
                'collectTitleIdsForFiles',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return $fetchResult;
            }
            foreach ($fetchResult->getValue() as $titleId) {
                $titleIds[] = $titleId;
            }
        }

        return Result::successWithArray(array_values(array_unique($titleIds)));
    }

    /**
     * The live side files of the given titles whose lines name no video, keyed by title id.
     *
     * These are the side files identity could not give a video. A subtitle resolved before the video
     * it belongs to names none, and keeps naming none, because the scan's fast path re-resolves
     * nothing that has not changed. {@see \App\Library\Scanner\CompanionItemReclaimer} asks again
     * once the scan that changed the titles has finished walking them.
     *
     * It is one statement for every title. The ids arrive as one JSON array, the
     * `CROSS JOIN`s pin the drive from the ids to each title's items to their files, and
     * `INDEXED BY` pins the seek into `media_files`, so no planner statistics can turn it
     * inside out. A first scan of 14,000 titles reads its 4,400 candidates in one pass, in
     * about 0.2 s. An empty extension is excluded because identity reads an unknown file as
     * carrying media.
     *
     * @param list<int> $mediaTitleIds
     * @param list<string> $primaryMediaExtensions From
     *        {@see \App\Core\Files\FileTypeService::primaryMediaExtensions()}.
     * @return Result<array<int, list<array{id: int, file_path: string, media_item_id: int}>>>
     */
    public function findLiveSideFilesWithoutVideo(array $mediaTitleIds, array $primaryMediaExtensions): Result
    {
        $titleIds = array_values(array_unique(array_filter($mediaTitleIds, static fn(int $id): bool => $id > 0)));
        if ($titleIds === []) {
            return Result::successWithArray([]);
        }
        if ($primaryMediaExtensions === []) {
            return Result::invalidArgumentFailure('The primary-media extension list is empty.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $extensions = SqlFragment::placeholders($primaryMediaExtensions, new SqlPlaceholderAllocator(), SQLITE3_TEXT);

        /** @var array<int, list<array{id: int, file_path: string, media_item_id: int}>> $byTitle */
        $byTitle = [];
        $fetchResult = $this->sqliteStatementRunner->fetchUntil(
            'SELECT mi.media_title_id AS media_title_id, mf.id AS id, mf.file_path AS file_path, mf.media_item_id AS media_item_id
             FROM json_each(:title_ids) changed
             CROSS JOIN media_items mi INDEXED BY idx_media_items_lookup ON mi.media_title_id = changed.value
             CROSS JOIN media_files mf INDEXED BY idx_media_files_media_item_id ON mf.media_item_id = mi.id
             WHERE mf.deleted_at IS NULL
               AND mi.kind = \'companion\' AND mi.video_item_id IS NULL
               AND mf.file_extension <> \'\'
               AND lower(mf.file_extension) NOT IN (' . $extensions->sql . ')
             ORDER BY mi.media_title_id, mf.id',
            [':title_ids' => [Json::encodeValue($titleIds) ?? '[]', SQLITE3_TEXT], ...$extensions->bindings],
            'findLiveSideFilesWithoutVideo',
            static function (array $row) use (&$byTitle): bool {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                $id = RowCast::int($row['id'] ?? null);
                $filePath = RowCast::string($row['file_path'] ?? '');
                $itemId = RowCast::int($row['media_item_id'] ?? null);
                if ($titleId > 0 && $id > 0 && $filePath !== '' && $itemId > 0) {
                    $byTitle[$titleId][] = ['id' => $id, 'file_path' => $filePath, 'media_item_id' => $itemId];
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }

        return Result::successWithArray($byTitle);
    }

    /**
     * Whether a live file is stored below `$folder`, read as one seek of the live path index. A
     * failed read answers no.
     */
    public function holdsLiveFileUnder(string $folder): bool
    {
        [$lo, $hi] = PathNormalizer::prefixRange($folder);
        $found = $this->sqliteStatementRunner->exists(
            'SELECT 1 FROM media_files INDEXED BY idx_media_files_sort_file_path
              WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'holdsLiveFileUnder',
            LogCategory::forClass(self::class),
        );

        return $found->isSuccess() && $found->getValue() === true;
    }

    /**
     * Whether a live file is stored below `$folder` whose row is not one of `$ids`, read as one range
     * of the live path index that stops at the first such row. A library scan asks it of a title
     * folder files arrived in, with the rows of the files that arrived, to tell a folder that held
     * files before from one that holds nothing but what arrived. A failed read answers no, as a
     * folder that held nothing before.
     *
     * @param array<int, true> $ids
     */
    public function holdsLiveFileOtherThan(string $folder, array $ids): bool
    {
        [$lo, $hi] = PathNormalizer::prefixRange($folder);
        $found = false;
        $read = $this->sqliteStatementRunner->fetchUntil(
            'SELECT id FROM media_files INDEXED BY idx_media_files_sort_file_path
              WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'holdsLiveFileOtherThan',
            static function (array $row) use ($ids, &$found): bool {
                $found = !isset($ids[RowCast::int($row['id'] ?? null)]);

                return !$found;
            },
            LogCategory::forClass(self::class),
        );

        return $read->isSuccess() && $found;
    }

    /**
     * The live files without a title below `$titlePath`, read as one range of the path index.
     * {@see \App\Library\Identity\UntitledFileAdopter} reads it when a title is created there.
     *
     * @return Result<list<array{id: int, file_path: string}>>
     */
    public function findLiveUntitledFilesUnder(string $titlePath): Result
    {
        return $this->findLiveUntitledFilesIn(PathNormalizer::prefixRange($titlePath), 'findLiveUntitledFilesUnder');
    }

    /**
     * The live files without a title whose path starts with `$prefix`, read as one range of the
     * path index, which are the side files a film kept loose may take when its title is made. See
     * {@see \App\Library\Identity\LooseSideFileTitles::sideFilePrefix()}.
     *
     * @return Result<list<array{id: int, file_path: string}>>
     */
    public function findLiveUntitledFilesStartingWith(string $prefix): Result
    {
        return $prefix === ''
            ? Result::successWithArray([])
            : $this->findLiveUntitledFilesIn([$prefix, $prefix . "\u{10FFFF}"], 'findLiveUntitledFilesStartingWith');
    }

    /**
     * @param array{string, string} $range
     * @return Result<list<array{id: int, file_path: string}>>
     */
    private function findLiveUntitledFilesIn(array $range, string $context): Result
    {
        [$lo, $hi] = $range;
        /** @var list<array{id: int, file_path: string}> $files */
        $files = [];
        $fetchResult = $this->sqliteStatementRunner->fetchUntil(
            'SELECT mf.id, mf.file_path
             FROM media_files mf INDEXED BY idx_media_files_path_range
             WHERE mf.file_path >= :lo AND mf.file_path < :hi
               AND mf.media_item_id IS NULL
               AND mf.deleted_at IS NULL
             ORDER BY mf.id',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            $context,
            static function (array $row) use (&$files): bool {
                $id = RowCast::int($row['id'] ?? null);
                $filePath = RowCast::string($row['file_path'] ?? '');
                if ($id > 0 && $filePath !== '') {
                    $files[] = ['id' => $id, 'file_path' => $filePath];
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }

        return Result::successWithArray($files);
    }
}
