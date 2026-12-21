<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashLocations;

/**
 * The ledger of backup copies a task run kept in the trash, `task_trash_copies`.
 *
 * It is the second trash ledger beside `media_file_trash_entries`, which
 * {@see MediaFileLifecycleRepository} writes for a superseded version. A copy that ledger
 * already records is not written here, so one copy never has two ages and two removal paths.
 *
 * A row is deleted only when its copy leaves the trash, by Empty, retention or Restore. It has
 * no foreign key, so a library purge and a job prune leave it, and it carries the source file's
 * path and library root for the reader that outlives both. Deleting the last copy of a rejected
 * staged output also deletes the output's `staged_output_rejections` snapshot, which releases its
 * run.
 */
class TrashCopyRepository
{
    private const string COLUMNS = 'id, media_file_id, source_path, library_root, job_id, task_key, role, trash_path, '
        . 'original_path, track, track_json, file_size, created_at, trash_volume';

    private readonly SqliteConnection $db;
    private readonly VolumeIdentity $volumes;
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TrashLocations $locations,
        private readonly LoggerInterface $logger,
        ?VolumeIdentity $volumes = null,
    ) {
        $this->volumes = $volumes ?? new VolumeIdentity();
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records the copies one run kept for one file, from the entries
     * {@see \App\MediaProcessing\Pipeline\Models\TaskRunFile::addTrashFile()} accumulated.
     *
     * Each path is stored absolute, with the copy's size on disk now and the volume it is on. An entry whose path
     * `media_file_trash_entries` already holds for the same file is skipped, and so is one the
     * run recorded twice. The source path is the file's stored path, and `$sourcePath` only for
     * a file with no row.
     *
     * @param list<mixed> $entries
     * @return Result<int> The rows written.
     */
    public function record(int $mediaFileId, int $jobId, string $taskKey, string $sourcePath, array $entries, string $createdAt): Result
    {
        $rows = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $recorded = trim(Cast::toString($entry['filename'] ?? ''));
            if ($recorded === '') {
                continue;
            }
            $originalPath = trim(Cast::toString($entry['original_path'] ?? ''));
            $track = $entry['track'] ?? null;
            $trashPath = $this->locations->recordedPath($recorded) ?? PathNormalizer::normalize($recorded);
            $rows[] = [
                'role'          => Cast::toString($entry['role'] ?? ''),
                'trash_path'    => $trashPath,
                'file_size'     => self::sizeOnDisk($trashPath),
                'trash_volume'  => $this->volumes->of(dirname($trashPath)),
                'original_path' => $originalPath === '' ? null : PathNormalizer::normalize($originalPath),
                'track'         => is_int($track) ? $track : null,
                'track_json'    => TrashCopyTrack::fromValue($entry['track_info'] ?? null)?->toJson(),
            ];
        }
        if ($rows === []) {
            return Result::successWithInt(0, 'No trash copies to record.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $sourcePath = $this->filePathOf($mediaFileId) ?? PathNormalizer::normalize($sourcePath);
        $libraryRoot = $this->libraryRootOf($sourcePath);

        return $this->transactions->runSavepoint(function () use ($rows, $mediaFileId, $jobId, $taskKey, $sourcePath, $libraryRoot, $createdAt): Result {
            $written = 0;
            foreach ($rows as $row) {
                $inserted = $this->runner->execute(
                    'INSERT OR IGNORE INTO task_trash_copies
                        (media_file_id, source_path, library_root, job_id, task_key, role, trash_path, original_path, track, track_json, file_size, created_at, trash_volume)
                     SELECT :media_file_id, :source_path, :library_root, :job_id, :task_key, :role, :trash_path, :original_path, :track, :track_json, :file_size, :created_at, :trash_volume
                      WHERE NOT EXISTS (
                          SELECT 1 FROM media_file_trash_entries
                           WHERE media_file_id = :media_file_id AND trashed_path = :trash_path)',
                    [
                        ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER],
                        ':source_path'   => [$sourcePath, SQLITE3_TEXT],
                        ':library_root'  => [$libraryRoot, $libraryRoot === null ? SQLITE3_NULL : SQLITE3_TEXT],
                        ':job_id'        => [$jobId, SQLITE3_INTEGER],
                        ':task_key'      => [$taskKey, SQLITE3_TEXT],
                        ':role'          => [$row['role'], SQLITE3_TEXT],
                        ':trash_path'    => [$row['trash_path'], SQLITE3_TEXT],
                        ':original_path' => [$row['original_path'], $row['original_path'] === null ? SQLITE3_NULL : SQLITE3_TEXT],
                        ':track'         => [$row['track'], $row['track'] === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                        ':track_json'    => [$row['track_json'], $row['track_json'] === null ? SQLITE3_NULL : SQLITE3_TEXT],
                        ':file_size'     => [$row['file_size'], $row['file_size'] === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                        ':created_at'    => [$createdAt, SQLITE3_TEXT],
                        ':trash_volume'  => [$row['trash_volume'], $row['trash_volume'] === null ? SQLITE3_NULL : SQLITE3_TEXT],
                    ],
                    'record trash copy',
                    LogCategory::forClass(self::class),
                );
                if ($inserted->isFailure()) {
                    return $inserted;
                }
                $written += $inserted->getValue();
            }

            return Result::successWithInt($written, 'Trash copies recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }, 'record trash copies');
    }

    /**
     * One copy by its id, or null when no row has it.
     *
     * @return Result<TrashCopy|null>
     */
    public function find(int $id): Result
    {
        $found = $this->runner->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM task_trash_copies WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'find trash copy',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();

        return Result::successWithNullableObject($row === null ? null : TrashCopy::fromRow($row), TrashCopy::class, '', LogLevel::Debug);
    }

    /**
     * The copies one rejected staged output left in the trash, which tie to its snapshot by run
     * and file.
     *
     * @return Result<list<TrashCopy>>
     */
    public function rejectedOutput(int $jobId, int $mediaFileId): Result
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM task_trash_copies WHERE job_id = :job AND media_file_id = :file AND role = :role ORDER BY id',
            [
                ':job'  => [$jobId, SQLITE3_INTEGER],
                ':file' => [$mediaFileId, SQLITE3_INTEGER],
                ':role' => [TrashCopyRole::REJECTED, SQLITE3_TEXT],
            ],
            'rejected output copies',
        );
    }

    /**
     * The files with no row of their own that a task moved to the trash with the file
     * `$mediaFileId`, such as a video's NFO files, each with the path it came from.
     *
     * @return Result<list<TrashCopy>>
     */
    public function trashedWith(int $mediaFileId): Result
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM task_trash_copies WHERE media_file_id = :file AND role = :role AND original_path IS NOT NULL ORDER BY id',
            [
                ':file' => [$mediaFileId, SQLITE3_INTEGER],
                ':role' => [TrashCopyRole::TRASHED_WITH, SQLITE3_TEXT],
            ],
            'copies trashed with a file',
        );
    }

    /**
     * Whether a ledger already records this copy: a run's own row by its path, or the media
     * ledger's entry for the same file, whose path ends in what the event recorded. The suffix
     * test uses `substr()`, because `_` in a file name is a `LIKE` wildcard.
     *
     * @return Result<int> 1 when a record exists.
     */
    public function isRecorded(int $mediaFileId, string $recorded, string $absolute): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM task_trash_copies WHERE media_file_id = :id AND trash_path = :absolute)
                 OR EXISTS (SELECT 1 FROM media_file_trash_entries
                             WHERE media_file_id = :id AND substr(trashed_path, -length(:recorded)) = :recorded)',
            [
                ':id'       => [$mediaFileId, SQLITE3_INTEGER],
                ':absolute' => [$absolute, SQLITE3_TEXT],
                ':recorded' => [$recorded, SQLITE3_TEXT],
            ],
            'trash copy recorded',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The path of the copy the media ledger holds for this file while it is still in the trash,
     * or ''. A fixed audio copy's Restore points to it.
     *
     * @return Result<string>
     */
    public function supersededCopyOf(int $mediaFileId): Result
    {
        $found = $this->runner->fetchOne(
            'SELECT trashed_path FROM media_file_trash_entries WHERE media_file_id = :id AND deleted_at IS NULL',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'superseded trash copy',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();

        return Result::successWithString($row === null ? '' : RowCast::string($row['trashed_path'] ?? ''), '', LogLevel::Debug);
    }

    /**
     * The copies recorded before `$cutoff`, naive UTC, for retention. `julianday()` keeps a
     * timestamp it cannot read, because `NULL < x` is NULL.
     *
     * @return Result<list<TrashCopy>>
     */
    public function createdBefore(string $cutoff): Result
    {
        return $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM task_trash_copies WHERE julianday(created_at) < julianday(:cutoff) ORDER BY id',
            [':cutoff' => [$cutoff, SQLITE3_TEXT]],
            'trash copies before cutoff',
        );
    }

    /**
     * The trash path a run recorded for a file's superseded original, the newest, or ''.
     * Only a row R38 copied for a version older than `media_file_trash_entries` has one.
     *
     * @return Result<string>
     */
    public function originalCopyOf(int $mediaFileId): Result
    {
        $found = $this->runner->fetchOne(
            "SELECT trash_path FROM task_trash_copies WHERE media_file_id = :id AND role = 'original' ORDER BY id DESC",
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'original trash copy',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();

        return Result::successWithString($row === null ? '' : RowCast::string($row['trash_path'] ?? ''), '', LogLevel::Debug);
    }

    /**
     * Deletes the rows of copies that left the trash, and the snapshot of a rejected output
     * whose last copy is among them.
     *
     * Only the outputs these copies belong to are released. Reject writes its snapshot before it
     * moves the output into the trash, so a snapshot with no copy yet belongs to a Reject still
     * moving files, and any other delete must leave it.
     *
     * @param list<int> $ids
     * @return Result<int> The rows deleted.
     */
    public function delete(array $ids): Result
    {
        if ($ids === []) {
            return Result::successWithInt(0, 'No trash copy rows to delete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $deleted = 0;
        foreach (array_chunk(array_values(array_unique($ids)), SettingsRegistry::TRASH_RECORD_DELETE_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $result = $this->transactions->runSavepoint(function () use ($in): Result {
                // Before the delete, because the copies are how the snapshot is found.
                /* sql-identifier: the IN list is bound placeholders */
                $released = $this->runner->execute(
                    'DELETE FROM staged_output_rejections
                      WHERE EXISTS (SELECT 1 FROM task_trash_copies c
                                     WHERE c.id IN (' . $in->sql . ') AND c.role = :role
                                       AND c.job_id = staged_output_rejections.job_id
                                       AND c.media_file_id = staged_output_rejections.media_file_id)
                        AND NOT EXISTS (SELECT 1 FROM task_trash_copies c
                                         WHERE c.id NOT IN (' . $in->sql . ') AND c.role = :role
                                           AND c.job_id = staged_output_rejections.job_id
                                           AND c.media_file_id = staged_output_rejections.media_file_id)',
                    [...$in->bindings, ':role' => [TrashCopyRole::REJECTED, SQLITE3_TEXT]],
                    'release rejected outputs without copies',
                    LogCategory::forClass(self::class),
                );
                if ($released->isFailure()) {
                    return $released;
                }

                /* sql-identifier: the IN list is bound placeholders */
                return $this->runner->execute(
                    'DELETE FROM task_trash_copies WHERE id IN (' . $in->sql . ')',
                    $in->bindings,
                    'delete trash copies',
                    LogCategory::forClass(self::class),
                );
            }, 'delete trash copies');
            if ($result->isFailure()) {
                return $result;
            }
            $deleted += Cast::toInt($result->getValue());
        }

        return Result::successWithInt($deleted, 'Trash copy rows deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the rows of a file's superseded original, once a version restore moved the copy
     * back.
     *
     * @return Result<int> The rows deleted.
     */
    public function deleteOriginalCopiesOf(int $mediaFileId): Result
    {
        return $this->runner->execute(
            'DELETE FROM task_trash_copies WHERE media_file_id = :id AND role = :role',
            [':id' => [$mediaFileId, SQLITE3_INTEGER], ':role' => [TrashCopyRole::ORIGINAL, SQLITE3_TEXT]],
            'delete original trash copies',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Rewrites each path R38 copied relative to the trash directory as the absolute path it
     * names under the directory configured now, so the row stops depending on that setting.
     * A path that names no file under a recognized root is left as it is.
     *
     * @return Result<int> The rows rewritten.
     */
    public function absolutizeRecordedPaths(): Result
    {
        $relative = $this->rows(
            "SELECT " . self::COLUMNS . " FROM task_trash_copies
              WHERE substr(trash_path, 1, 1) <> '/' AND substr(trash_path, 2, 1) <> ':' ORDER BY id",
            [],
            'relative trash copy paths',
        );
        if ($relative->isFailure()) {
            return $relative;
        }

        $rewritten = 0;
        foreach ($relative->getValue() as $copy) {
            $absolute = $this->locations->recordedPath($copy->trashPath);
            if ($absolute === null || !PathNormalizer::isAbsolute($absolute)) {
                continue;
            }
            $updated = $this->runner->execute(
                'UPDATE OR IGNORE task_trash_copies SET trash_path = :path WHERE id = :id',
                [':path' => [$absolute, SQLITE3_TEXT], ':id' => [$copy->id, SQLITE3_INTEGER]],
                'absolutize trash copy path',
                LogCategory::forClass(self::class),
            );
            if ($updated->isFailure()) {
                return $updated;
            }
            $rewritten += $updated->getValue();
        }
        if ($rewritten > 0) {
            $this->logger->debug('Rewrote ' . CountFormatter::withNoun($rewritten, 'trash copy path', 'trash copy paths') . ' as absolute paths.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($rewritten, 'Trash copy paths checked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The size of the file at a path, or null when nothing readable is there. */
    public static function sizeOnDisk(string $path): ?int
    {
        $longPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $longPath);
        $size = is_file($longPath) ? @filesize($longPath) : false;

        return $size === false ? null : $size;
    }

    /** The stored path of a file, or null when it has no row. */
    private function filePathOf(int $mediaFileId): ?string
    {
        $found = $this->runner->fetchOne(
            'SELECT file_path FROM media_files WHERE id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'trash copy source path',
            LogCategory::forClass(self::class),
        );
        $row = $found->isFailure() ? null : $found->getValue();

        return $row === null ? null : RowCast::nullableString($row['file_path'] ?? null);
    }

    /**
     * The root of the library path that holds `$path`, the longest when paths nest, or null.
     * The prefix test uses `substr()`, because `_` in a folder name is a `LIKE` wildcard.
     */
    private function libraryRootOf(string $path): ?string
    {
        if ($path === '') {
            return null;
        }
        $found = $this->runner->fetchOne(
            "SELECT rtrim(lp.path, '/') AS root
               FROM library_paths lp
               JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL
                AND substr(:path, 1, length(rtrim(lp.path, '/')) + 1) = rtrim(lp.path, '/') || '/' COLLATE NOCASE
              ORDER BY length(lp.path) DESC",
            [':path' => [$path, SQLITE3_TEXT]],
            'trash copy library root',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return null;
        }
        $row = $found->getValue();

        return $row === null ? null : RowCast::nullableString($row['root'] ?? null);
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<list<TrashCopy>>
     */
    private function rows(string $sql, array $bindings, string $context): Result
    {
        /* sql-identifier: every caller passes a literal statement built from COLUMNS */
        $fetched = $this->runner->fetchAll($sql, $bindings, $context, LogCategory::forClass(self::class));
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): TrashCopy => TrashCopy::fromRow($row), $fetched->getValue()),
            '',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
