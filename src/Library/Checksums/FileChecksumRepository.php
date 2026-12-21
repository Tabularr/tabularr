<?php

declare(strict_types=1);

namespace App\Library\Checksums;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Reads and writes `media_file_checksums`, the checksum Record File Checksums read from each
 * file with the size and modified time the file had then.
 *
 * A file's checksum is the one on its own row, or else the newest one on a row of an earlier
 * version of the same file. A rename, a move, and a change at the file's own path each give the
 * file a new `media_files` row, and the old row is closed with a reason that says a newer version
 * took its place, which {@see CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS} lists. The new row
 * continues the file's line of versions, its `media_item_id`, except where a task moves the file
 * into another title or renames it to other episodes, which gives it a line there, and then the
 * task's `media_file_events` row from the old row to the new one names the version before. So a
 * renamed or moved file keeps its checksum, and a file changed in the ordinary way finds the
 * checksum of the version before, whose size or modified time differs, which tells the change
 * apart from damage. A line holds the versions of one physical file, so a copy of the same episode
 * lends nothing. See docs/MEDIA_IDENTITY.md "A line per file".
 */
final class FileChecksumRepository
{
    private const string COLUMNS = 'c.media_file_id, c.kind, c.checksum, c.file_size, c.file_mtime, c.recorded_at, c.checked_at';

    /**
     * The most versions {@see rewriteByTabularr()} walks back. A file a check reads has a handful,
     * one for each rename, move, and rewrite since its checksum, so a longer walk is a loop in the
     * records rather than a history, and the file then reads as changed.
     */
    private const int MOST_VERSION_STEPS = 64;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, LoggerInterface $logger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The checksum of the file whose row is `$mediaFileId`, from its own row or from the newest
     * row of an earlier version of it, or null when no read of the file was recorded.
     *
     * @return Result<FileChecksum|null>
     */
    public function forFile(int $mediaFileId): Result
    {
        $category = LogCategory::forClass(self::class);
        $own = $this->runner->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM media_file_checksums c WHERE c.media_file_id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'checksum of a file',
            $category,
        );
        if ($own->isFailure()) {
            return $own;
        }
        $row = $own->getValue();
        if ($row !== null) {
            return Result::successWithObject(FileChecksum::fromRow($row), '', LogLevel::Debug)->withCategory($category);
        }

        $reasons = Json::encodeValue(CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS) ?? '[]';
        // The versions before are walked back from the file, each step to an earlier row of the same
        // line closed for a newer version or to the closed row a task's event names as the row before,
        // so a version a task moved to another line is reached together with the versions before it.
        $earlier = $this->runner->fetchOne(
            'WITH RECURSIVE versions(id, item) AS (
                 SELECT f.id, f.media_item_id FROM media_files f WHERE f.id = :id
                 UNION
                 SELECT earlier.id, earlier.media_item_id FROM versions v
                   JOIN media_files earlier ON earlier.media_item_id = v.item AND earlier.id < v.id
                                           AND earlier.deleted_reason IN (SELECT value FROM json_each(:reasons))
                 UNION
                 SELECT earlier.id, earlier.media_item_id FROM versions v
                   JOIN media_file_events e ON e.new_media_file_id = v.id AND e.media_file_id < v.id
                   JOIN media_files earlier ON earlier.id = e.media_file_id AND earlier.deleted_at IS NOT NULL
             )
             SELECT ' . self::COLUMNS . '
             FROM versions v
             JOIN media_file_checksums c ON c.media_file_id = v.id
             WHERE v.id <> :id
             ORDER BY v.id DESC',
            [':id' => [$mediaFileId, SQLITE3_INTEGER], ':reasons' => [$reasons, SQLITE3_TEXT]],
            'checksum of an earlier version of a file',
            $category,
        );
        if ($earlier->isFailure()) {
            return $earlier;
        }
        $row = $earlier->getValue();

        return Result::successWithNullableObject($row === null ? null : FileChecksum::fromRow($row), FileChecksum::class, '', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The run of Tabularr that wrote the version of the file a check finds, when every change of
     * its bytes since `$recorded` was read is a write of Tabularr's own, or null when another
     * program changed them, or when it cannot be told.
     *
     * It walks back from the file's row, whose size and modified time must be the ones the file
     * has on the disk at `$size` and `$mtime`, to the row the checksum is on, one version at a
     * time. A step a task's event names, from the row it took to the row it made, is Tabularr's
     * own. Any other step, to the newest earlier row of the same line closed for a newer version,
     * is a scan's, which finds what another program did, and it may keep the size and modified
     * time, as a rename does, but never change them. The newest step of Tabularr's that changed
     * them names the run. A restore puts back an earlier row rather than making one, so its event
     * points back and is no step here.
     *
     * @return Result<TabularrRewrite|null>
     */
    public function rewriteByTabularr(int $mediaFileId, FileChecksum $recorded, int $size, int $mtime): Result
    {
        $category = LogCategory::forClass(self::class);
        $none = Result::successWithNullableObject(null, TabularrRewrite::class, '', LogLevel::Debug)->withCategory($category);
        $current = $this->runner->fetchOne(
            'SELECT id, media_item_id, file_size, file_mtime FROM media_files WHERE id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'the version of a file a check found',
            $category,
        );
        if ($current->isFailure()) {
            return $current;
        }
        $version = $current->getValue();
        if ($version === null || RowCast::int($version['file_size'] ?? null) !== $size || RowCast::int($version['file_mtime'] ?? null) !== $mtime) {
            return $none;
        }

        $reasons = Json::encodeValue(CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS) ?? '[]';
        $rewrite = null;
        for ($steps = 0; RowCast::int($version['id'] ?? null) !== $recorded->mediaFileId; $steps++) {
            if ($steps >= self::MOST_VERSION_STEPS) {
                return $none;
            }
            $step = $this->stepBack($version, $reasons);
            if ($step->isFailure()) {
                return $step;
            }
            $earlier = $step->getValue();
            if ($earlier === null) {
                return $none;
            }
            $sameBytes = RowCast::int($earlier['file_size'] ?? null) === RowCast::int($version['file_size'] ?? null)
                && RowCast::int($earlier['file_mtime'] ?? null) === RowCast::int($version['file_mtime'] ?? null);
            if (!$sameBytes) {
                if ($earlier['written_at'] === null) {
                    return $none;
                }
                $rewrite ??= new TabularrRewrite(RowCast::string($earlier['task_key'] ?? null), RowCast::string($earlier['written_at']));
            }
            $version = $earlier;
        }
        if (!$recorded->describes(RowCast::int($version['file_size'] ?? null), RowCast::int($version['file_mtime'] ?? null))) {
            return $none;
        }

        return Result::successWithNullableObject($rewrite, TabularrRewrite::class, '', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The version before `$version`: the row a task's event names as the one it took, with the
     * run's task key and time, or else the newest earlier row of the same line closed for a newer
     * version, with no time.
     *
     * @param array<string, mixed> $version
     * @return Result<array<string, mixed>|null>
     */
    private function stepBack(array $version, string $reasons): Result
    {
        $category = LogCategory::forClass(self::class);
        $id = RowCast::int($version['id'] ?? null);
        $byTask = $this->runner->fetchOne(
            "SELECT earlier.id, earlier.media_item_id, earlier.file_size, earlier.file_mtime, e.created_at AS written_at,
                    COALESCE(NULLIF(TRIM(j.task_key), ''), NULLIF(TRIM(e.task_key), ''), '') AS task_key
             FROM media_file_events e
             JOIN media_files earlier ON earlier.id = e.media_file_id
             LEFT JOIN jobs j ON j.id = e.job_id
             WHERE e.new_media_file_id = :id AND e.media_file_id < :id
             ORDER BY e.id DESC",
            [':id' => [$id, SQLITE3_INTEGER]],
            'the version a task took to write a file',
            $category,
        );
        if ($byTask->isFailure() || $byTask->getValue() !== null) {
            return $byTask;
        }
        $line = RowCast::int($version['media_item_id'] ?? null);
        if ($line < 1) {
            /** @var Result<array<string, mixed>|null> */
            return Result::success('', LogLevel::Debug)->withCategory($category);
        }

        return $this->runner->fetchOne(
            'SELECT earlier.id, earlier.media_item_id, earlier.file_size, earlier.file_mtime, NULL AS written_at, \'\' AS task_key
             FROM media_files earlier
             WHERE earlier.media_item_id = :line AND earlier.id < :id
               AND earlier.deleted_reason IN (SELECT value FROM json_each(:reasons))
             ORDER BY earlier.id DESC',
            [':line' => [$line, SQLITE3_INTEGER], ':id' => [$id, SQLITE3_INTEGER], ':reasons' => [$reasons, SQLITE3_TEXT]],
            'the version a scan found before a file',
            $category,
        );
    }

    /**
     * Records the checksum of the file whose row is `$mediaFileId`, with the size and modified
     * time the read found, in place of any the row held.
     *
     * @return Result<int>
     */
    public function record(int $mediaFileId, ChecksumReading $reading): Result
    {
        return $this->runner->execute(
            'INSERT INTO media_file_checksums (media_file_id, kind, checksum, file_size, file_mtime, recorded_at, checked_at)
             VALUES (:id, :kind, :checksum, :size, :mtime, :now, NULL)
             ON CONFLICT(media_file_id) DO UPDATE SET
                 kind = excluded.kind,
                 checksum = excluded.checksum,
                 file_size = excluded.file_size,
                 file_mtime = excluded.file_mtime,
                 recorded_at = excluded.recorded_at,
                 checked_at = NULL',
            [
                ':id' => [$mediaFileId, SQLITE3_INTEGER],
                ':kind' => [$reading->kind, SQLITE3_TEXT],
                ':checksum' => [$reading->checksum, SQLITE3_TEXT],
                ':size' => [$reading->fileSize, SQLITE3_INTEGER],
                ':mtime' => [$reading->fileMtime, SQLITE3_INTEGER],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
            ],
            'record a file checksum',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Notes that a check found the bytes the checksum on row `$mediaFileId` was read from.
     *
     * @return Result<int>
     */
    public function markChecked(int $mediaFileId): Result
    {
        return $this->runner->execute(
            'UPDATE media_file_checksums SET checked_at = :now WHERE media_file_id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER], ':now' => [DbClock::now(), SQLITE3_TEXT]],
            'note a checked file checksum',
            LogCategory::forClass(self::class),
        );
    }
}
