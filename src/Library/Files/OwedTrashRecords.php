<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;
use Override;

/**
 * The record of a move into the trash, written before the move, a row of the reason
 * {@see OwedWorkLedger::TRASH_RECORD} in the owed work ledger.
 *
 * {@see owe()} runs before the bytes move. A ledger write of the same trash path deletes the
 * row through its trigger, in the transaction that records the copy, so the two never disagree.
 * A move that failed takes its row back with {@see forget()}. A row whose owner ended without
 * either is settled from the disk by {@see OwedTrashRecordSettler}, so a stop, a time limit, a
 * kill, or a power cut at any point leaves every file in the trash recorded.
 */
class OwedTrashRecords implements TrashMoveRecords
{
    private const string COLUMNS_OF_O = "o.id, o.subject_path AS trash_path, json_extract(o.detail, '$.source_path') AS source_path, "
        . "json_extract(o.detail, '$.anchor_path') AS anchor_path, json_extract(o.detail, '$.role') AS role, o.subject_id AS media_file_id, "
        . "json_extract(o.detail, '$.original_path') AS original_path, json_extract(o.detail, '$.held_title_path') AS held_title_path, "
        . "CAST(o.source AS INTEGER) AS job_id, json_extract(o.detail, '$.task_key') AS task_key, json_extract(o.detail, '$.owner_pid') AS owner_pid, "
        . "json_extract(o.detail, '$.owner_start') AS owner_start, o.written_at AS created_at, "
        . "json_extract(o.detail, '$.video_size') AS video_size, json_extract(o.detail, '$.video_mtime') AS video_mtime, "
        . "json_extract(o.detail, '$.video_identity') AS video_identity, json_extract(o.detail, '$.video_edges') AS video_edges";

    /** The rows of the trash records with the status and task of each one's run, `j`. */
    private const string FROM_O = "FROM scan_owed_work_items o
               LEFT JOIN jobs j ON j.id = CAST(o.source AS INTEGER)
              WHERE o.reason = 'trash-record'";

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteConnection $db;

    /** @var array{0: int, 1: string}|null This process's id and start mark, read once. */
    private ?array $owner = null;

    /**
     * Whether this process may hold a move of a file that went to the trash with another, which
     * {@see movedWithHere()} has not found yet. Such a move is written through this one object,
     * the container's, by {@see owe()}, or let go by {@see releaseTitle()}, so a batch that asks
     * as each of its files ends reads the database only after one of them, rather than once a file.
     */
    private bool $mayHoldMovesWith = false;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Records that the bytes at `$sourcePath` are about to move to `$trashPath`, by this
     * process for the run in `TASK_JOB_ID`, or for the run the hint names.
     *
     * @return Result<int> The row's id.
     */
    #[Override]
    public function owe(string $trashPath, string $sourcePath, string $anchorPath, ?TrashRecordHint $hint = null): Result
    {
        [$pid, $start] = $this->owner();
        $hint ??= new TrashRecordHint();
        $video = $hint->videoBefore;
        $jobId = $hint->jobId > 0 ? $hint->jobId : max(0, (int) getenv('TASK_JOB_ID'));

        // The record is on disk before the file moves, so a power cut after the move finds it.
        $written = $this->db->withSyncedCommits(fn(): Result => $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, :job, :file, :trash,
                     json_object('source_path', :source, 'anchor_path', :anchor, 'role', :role, 'original_path', :original,
                                 'held_title_path', :held, 'task_key', :task, 'owner_pid', :pid, 'owner_start', :start,
                                 'video_size', :video_size, 'video_mtime', :video_mtime, 'video_identity', :video_identity, 'video_edges', :video_edges),
                     :created, :seq)
             ON CONFLICT(reason, source, subject_id, subject_path) DO UPDATE SET detail = excluded.detail, written_at = excluded.written_at, written_seq = excluded.written_seq
             RETURNING id",
            [
                ':reason'   => [OwedWorkLedger::TRASH_RECORD, SQLITE3_TEXT],
                ':seq'      => [$seq, SQLITE3_INTEGER],
                ':trash'    => [PathNormalizer::normalize($trashPath), SQLITE3_TEXT],
                ':source'   => [PathNormalizer::normalize($sourcePath), SQLITE3_TEXT],
                ':anchor'   => [PathNormalizer::normalize($anchorPath), SQLITE3_TEXT],
                ':role'     => [$hint->role, SQLITE3_TEXT],
                ':file'     => [max(0, $hint->mediaFileId), SQLITE3_INTEGER],
                ':original' => [$hint->originalPath === null ? null : PathNormalizer::normalize($hint->originalPath), $hint->originalPath === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':held'     => [$hint->heldTitlePath === null ? null : PathNormalizer::normalize($hint->heldTitlePath), $hint->heldTitlePath === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':job'      => [(string) $jobId, SQLITE3_TEXT],
                ':task'     => [$hint->taskKey, SQLITE3_TEXT],
                ':pid'      => [$pid, SQLITE3_INTEGER],
                ':start'    => [$start, SQLITE3_TEXT],
                ':video_size'     => [$video?->size, $video === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':video_mtime'    => [$video?->mtime, $video === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':video_identity' => [$video?->identity, $video?->identity === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':video_edges'    => [$video?->edges, $video?->edges === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':created'  => [DbClock::now(), SQLITE3_TEXT],
            ],
            'owe trash record',
            LogCategory::forClass(self::class),
        ), 'owe trash record'));
        if ($written->isFailure()) {
            return $written;
        }
        if ($hint->role === TrashCopyRole::TRASHED_WITH) {
            $this->mayHoldMovesWith = true;
        }

        return Result::successWithInt(RowCast::int($written->getValue()[0]['id'] ?? 0), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes back the record of a move that did not happen, or of a file that left the trash
     * before any ledger recorded it.
     *
     * @return Result<int> The rows deleted.
     */
    #[Override]
    public function forget(string $trashPath): Result
    {
        return $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_path = :trash',
            [':reason' => [OwedWorkLedger::TRASH_RECORD, SQLITE3_TEXT], ':trash' => [PathNormalizer::normalize($trashPath), SQLITE3_TEXT]],
            'forget owed trash record',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Reads the owed record and the recorded copy, because a run that stopped left the first and
     * the settling of it writes the second, with the file under its source or original path.
     */
    #[Override]
    public function recordsCopyOf(string $trashPath, string $sourcePath): Result
    {
        $read = $this->runner->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM scan_owed_work_items WHERE reason = :reason AND subject_path = :trash AND json_extract(detail, '$.source_path') = :source)
                 OR EXISTS (SELECT 1 FROM task_trash_copies WHERE trash_path = :trash AND (original_path = :source OR source_path = :source)) AS named",
            [
                ':reason' => [OwedWorkLedger::TRASH_RECORD, SQLITE3_TEXT],
                ':trash'  => [PathNormalizer::normalize($trashPath), SQLITE3_TEXT],
                ':source' => [PathNormalizer::normalize($sourcePath), SQLITE3_TEXT],
            ],
            'read the record of a trash copy',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        $row = $read->getValue();

        return Result::successWithBool(is_array($row) && RowCast::int($row['named'] ?? 0) === 1, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> The rows deleted. */
    public function delete(int $id): Result
    {
        return $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE id = :id AND reason = :reason',
            [':id' => [$id, SQLITE3_INTEGER], ':reason' => [OwedWorkLedger::TRASH_RECORD, SQLITE3_TEXT]],
            'delete owed trash record',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Lets the files of a title stay in the trash, once the run removed the title from its
     * media manager.
     *
     * @return Result<int> The rows changed.
     */
    #[Override]
    public function releaseTitle(int $jobId, string $titlePath): Result
    {
        $this->mayHoldMovesWith = true;

        return $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.held_title_path', NULL), written_seq = :seq
              WHERE reason = :reason AND source = :job AND json_extract(detail, '$.held_title_path') = :title",
            [
                ':reason' => [OwedWorkLedger::TRASH_RECORD, SQLITE3_TEXT],
                ':job'    => [(string) $jobId, SQLITE3_TEXT],
                ':title'  => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT],
                ':seq'    => [$seq, SQLITE3_INTEGER],
            ],
            'release held trash records',
            LogCategory::forClass(self::class),
        ), 'release held trash records');
    }

    /**
     * The rows after `$afterId`, oldest first, a page at a time, each with the status and task of
     * its run. A run that no longer exists reads as a null status.
     *
     * @return Result<list<OwedTrashRecord>>
     */
    public function after(int $afterId): Result
    {
        $fetched = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS_OF_O . ", j.status AS run_status, COALESCE(j.task_key, '') AS run_task_key
               " . self::FROM_O . ' AND o.id > :after ORDER BY o.id LIMIT ' . SettingsRegistry::OWED_TRASH_RECORD_PAGE,
            [':after' => [$afterId, SQLITE3_INTEGER]],
            'owed trash records',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): OwedTrashRecord => OwedTrashRecord::fromRow($row), $fetched->getValue()),
            '',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows of the moves this process made of files that went to the trash with another file,
     * such as a video's NFO files, oldest first, leaving out a move a Delete Title run holds for
     * its title until the title leaves its media manager. The reason holds only moves no ledger of
     * the trash records yet, so it is small and read whole. A process that made no such move since
     * the last read found none reads nothing.
     *
     * @return Result<list<OwedTrashRecord>>
     */
    public function movedWithHere(): Result
    {
        if (!$this->mayHoldMovesWith) {
            return Result::successWithArray([], '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        [$pid, $start] = $this->owner();
        $fetched = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS_OF_O . ", j.status AS run_status, COALESCE(j.task_key, '') AS run_task_key
               " . self::FROM_O . " AND json_extract(o.detail, '$.role') = :role AND json_extract(o.detail, '$.owner_pid') = :pid
                AND json_extract(o.detail, '$.owner_start') = :start AND json_extract(o.detail, '$.held_title_path') IS NULL
              ORDER BY o.id",
            [
                ':role'  => [TrashCopyRole::TRASHED_WITH, SQLITE3_TEXT],
                ':pid'   => [$pid, SQLITE3_INTEGER],
                ':start' => [$start, SQLITE3_TEXT],
            ],
            'owed trash records moved with another file here',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $this->mayHoldMovesWith = $fetched->getValue() !== [];

        return Result::successWithArray(
            array_map(static fn(array $row): OwedTrashRecord => OwedTrashRecord::fromRow($row), $fetched->getValue()),
            '',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows of moves made with the file `$mediaFileId`, oldest first, each with the status and
     * task of its run, as {@see after()} gives them.
     *
     * @return Result<list<OwedTrashRecord>>
     */
    public function ofFile(int $mediaFileId): Result
    {
        $fetched = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS_OF_O . ", j.status AS run_status, COALESCE(j.task_key, '') AS run_task_key
               " . self::FROM_O . ' AND o.subject_id = :file ORDER BY o.id',
            [':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'owed trash records of a file',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): OwedTrashRecord => OwedTrashRecord::fromRow($row), $fetched->getValue()),
            '',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows of the run `$jobId` for the file at `$path` that it moved aside so another could take
     * its name, oldest first, as {@see after()} gives them.
     *
     * @return Result<list<OwedTrashRecord>>
     */
    public function setAsideAt(string $path, int $jobId): Result
    {
        $fetched = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS_OF_O . ", j.status AS run_status, COALESCE(j.task_key, '') AS run_task_key
               " . self::FROM_O . " AND o.source = :job AND json_extract(o.detail, '$.source_path') = :path
                AND json_extract(o.detail, '$.role') = :role ORDER BY o.id",
            [
                ':job'  => [(string) $jobId, SQLITE3_TEXT],
                ':path' => [PathNormalizer::normalize($path), SQLITE3_TEXT],
                ':role' => [TrashCopyRole::REPLACED, SQLITE3_TEXT],
            ],
            'owed trash records of a file moved aside',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): OwedTrashRecord => OwedTrashRecord::fromRow($row), $fetched->getValue()),
            '',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether any row is owed at all, which the background runner asks every pass.
     *
     * @return Result<int> 1 when a row exists.
     */
    public function any(): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM scan_owed_work_items WHERE reason = :reason)',
            [':reason' => [OwedWorkLedger::TRASH_RECORD, SQLITE3_TEXT]],
            'any owed trash record',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Whether a ledger records the copy at this path while it is in the trash.
     *
     * @return Result<int> 1 when one does.
     */
    public function isRecorded(string $trashPath): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_file_trash_entries WHERE trashed_path = :path AND deleted_at IS NULL)
                 OR EXISTS (SELECT 1 FROM task_trash_copies WHERE trash_path = :path)',
            [':path' => [PathNormalizer::normalize($trashPath), SQLITE3_TEXT]],
            'owed trash record already recorded',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The id of the live file row at a path, or 0.
     *
     * @return Result<int>
     */
    public function liveFileAt(string $path): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT COALESCE((SELECT id FROM media_files WHERE file_path = :path AND deleted_at IS NULL ORDER BY id DESC LIMIT 1), 0)',
            [':path' => [PathNormalizer::normalize($path), SQLITE3_TEXT]],
            'live file at an owed trash record source',
            LogCategory::forClass(self::class),
        );
    }

    /** @return array{0: int, 1: string} */
    private function owner(): array
    {
        $pid = (int) getmypid();
        if ($this->owner === null || $this->owner[0] !== $pid) {
            $this->owner = [$pid, ProcessUtils::startMarkOf($pid) ?? ''];
        }

        return $this->owner;
    }
}
