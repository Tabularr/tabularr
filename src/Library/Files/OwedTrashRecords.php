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
use Override;

/**
 * The record of a move into the trash, written before the move, `media_owed_trash_records`.
 *
 * {@see owe()} runs before the bytes move. A ledger write of the same trash path deletes the
 * row through its trigger, in the transaction that records the copy, so the two never disagree.
 * A move that failed takes its row back with {@see forget()}. A row whose owner ended without
 * either is settled from the disk by {@see OwedTrashRecordSettler}, so a stop, a time limit, a
 * kill, or a power cut at any point leaves every file in the trash recorded.
 */
class OwedTrashRecords implements TrashMoveRecords
{
    private const string COLUMNS_OF_O = 'o.id, o.trash_path, o.source_path, o.anchor_path, o.role, o.media_file_id, o.original_path, '
        . 'o.held_title_path, o.job_id, o.task_key, o.owner_pid, o.owner_start, o.created_at';

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteConnection $db;

    /** @var array{0: int, 1: string}|null This process's id and start mark, read once. */
    private ?array $owner = null;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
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
        $jobId = $hint->jobId > 0 ? $hint->jobId : max(0, (int) getenv('TASK_JOB_ID'));

        // The record is on disk before the file moves, so a power cut after the move finds it.
        $written = $this->db->withSyncedCommits(fn(): Result => $this->runner->executeReturning(
            'INSERT INTO media_owed_trash_records
                (trash_path, source_path, anchor_path, role, media_file_id, original_path, held_title_path, job_id, task_key, owner_pid, owner_start, created_at)
             VALUES (:trash, :source, :anchor, :role, :file, :original, :held, :job, :task, :pid, :start, :created)
             RETURNING id',
            [
                ':trash'    => [PathNormalizer::normalize($trashPath), SQLITE3_TEXT],
                ':source'   => [PathNormalizer::normalize($sourcePath), SQLITE3_TEXT],
                ':anchor'   => [PathNormalizer::normalize($anchorPath), SQLITE3_TEXT],
                ':role'     => [$hint->role, SQLITE3_TEXT],
                ':file'     => [max(0, $hint->mediaFileId), SQLITE3_INTEGER],
                ':original' => [$hint->originalPath === null ? null : PathNormalizer::normalize($hint->originalPath), $hint->originalPath === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':held'     => [$hint->heldTitlePath === null ? null : PathNormalizer::normalize($hint->heldTitlePath), $hint->heldTitlePath === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':job'      => [$jobId, SQLITE3_INTEGER],
                ':task'     => [$hint->taskKey, SQLITE3_TEXT],
                ':pid'      => [$pid, SQLITE3_INTEGER],
                ':start'    => [$start, SQLITE3_TEXT],
                ':created'  => [DbClock::now(), SQLITE3_TEXT],
            ],
            'owe trash record',
            LogCategory::forClass(self::class),
        ));
        if ($written->isFailure()) {
            return $written;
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
            'DELETE FROM media_owed_trash_records WHERE trash_path = :trash',
            [':trash' => [PathNormalizer::normalize($trashPath), SQLITE3_TEXT]],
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
            'SELECT EXISTS (SELECT 1 FROM media_owed_trash_records WHERE trash_path = :trash AND source_path = :source)
                 OR EXISTS (SELECT 1 FROM task_trash_copies WHERE trash_path = :trash AND (original_path = :source OR source_path = :source)) AS named',
            [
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
            'DELETE FROM media_owed_trash_records WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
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
        return $this->runner->execute(
            'UPDATE media_owed_trash_records SET held_title_path = NULL WHERE job_id = :job AND held_title_path = :title',
            [':job' => [$jobId, SQLITE3_INTEGER], ':title' => [PathNormalizer::normalize($titlePath), SQLITE3_TEXT]],
            'release held trash records',
            LogCategory::forClass(self::class),
        );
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
               FROM media_owed_trash_records o
               LEFT JOIN jobs j ON j.id = o.job_id
              WHERE o.id > :after ORDER BY o.id LIMIT " . SettingsRegistry::OWED_TRASH_RECORD_PAGE,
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
     * its title until the title leaves its media manager. The table holds only moves no ledger
     * records yet, so it is small and read whole.
     *
     * @return Result<list<OwedTrashRecord>>
     */
    public function movedWithHere(): Result
    {
        [$pid, $start] = $this->owner();
        $fetched = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS_OF_O . ", j.status AS run_status, COALESCE(j.task_key, '') AS run_task_key
               FROM media_owed_trash_records o
               LEFT JOIN jobs j ON j.id = o.job_id
              WHERE o.role = :role AND o.owner_pid = :pid AND o.owner_start = :start AND o.held_title_path IS NULL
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
               FROM media_owed_trash_records o
               LEFT JOIN jobs j ON j.id = o.job_id
              WHERE o.media_file_id = :file ORDER BY o.id",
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
     * Whether any row is owed at all, which the background runner asks every pass.
     *
     * @return Result<int> 1 when a row exists.
     */
    public function any(): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM media_owed_trash_records)',
            [],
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
