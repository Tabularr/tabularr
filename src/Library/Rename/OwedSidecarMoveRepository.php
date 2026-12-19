<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * The sidecars that tasks wrote down before they moved a video, the rows of the reason
 * {@see OwedWorkLedger::SIDECAR_MOVE} in the owed work ledger.
 *
 * A task that renames or moves a video and its sidecars writes the sidecar moves down before the
 * video moves and deletes them once the sidecars followed, see {@see SidecarFiles::writeDown()}.
 * A run that ends between the two, because its worker was ended or the computer stopped, leaves
 * its row, and the next run of a task that writes files makes the moves the row names. A row's
 * id is the number of the ledger's write that made it, its subject, which the ledger never gives
 * twice, so a run that holds the id of a row another run ended never reaches a later row.
 */
final class OwedSidecarMoveRepository
{
    /** The columns of a row, as {@see OwedSidecarMoves::fromRow()} reads them. */
    private const string COLUMNS = "subject_id AS id, subject_path AS video_path, json_extract(detail, '$.new_video_path') AS new_video_path,
                    json_extract(detail, '$.moves') AS moves_json, json_extract(detail, '$.worker_pid') AS worker_pid,
                    json_extract(detail, '$.worker_start_mark') AS worker_start_mark, json_extract(detail, '$.written_at') AS written_at,
                    json_extract(detail, '$.unfinished_since') AS unfinished_since";

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes down the sidecar moves that follow the video from `$videoPath` to `$newVideoPath`,
     * by the process `$writer`, and gives the row's id.
     *
     * @param list<SidecarMove> $moves
     * @return Result<int>
     */
    public function write(string $videoPath, string $newVideoPath, array $moves, ProcessIdentity $writer, int $now): Result
    {
        $category = LogCategory::forClass(self::class);
        $json = Json::encodeStored(OwedSidecarMoves::stored($moves));
        if ($json === null) {
            return Result::invalidJsonFailure('The sidecar moves of ' . LogText::path($videoPath) . ' could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
        }
        $rows = $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, '', :seq, :video_path,
                     json_object('new_video_path', :new_video_path, 'moves', :moves_json, 'worker_pid', :worker_pid,
                                 'worker_start_mark', :worker_start_mark, 'written_at', :now, 'unfinished_since', 0),
                     datetime(:now, 'unixepoch'), :seq)
             RETURNING subject_id AS id",
            [
                ':reason'            => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT],
                ':seq'               => [$seq, SQLITE3_INTEGER],
                ':video_path'        => [$videoPath, SQLITE3_TEXT],
                ':new_video_path'    => [$newVideoPath, SQLITE3_TEXT],
                ':moves_json'        => [$json, SQLITE3_TEXT],
                ':worker_pid'        => [$writer->pid, SQLITE3_INTEGER],
                ':worker_start_mark' => [$writer->startMark, SQLITE3_TEXT],
                ':now'               => [$now, SQLITE3_INTEGER],
            ],
            'write down the sidecars that follow a video',
            $category,
        ), 'write down the sidecars that follow a video');
        if ($rows->isFailure()) {
            return $rows;
        }
        $id = RowCast::int($rows->getValue()[0]['id'] ?? 0);

        return Result::successWithInt($id, count($moves) . ' sidecar moves of ' . LogText::path($videoPath) . ' written down.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Deletes a row once its sidecars followed their video, or once nothing is left to do.
     *
     * @return Result<null>
     */
    public function delete(int $id): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :id',
            [':reason' => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'delete the sidecar moves that were made',
            LogCategory::forClass(self::class),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }

        return Result::success('The sidecar moves of row ' . $id . ' are done.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Hands a row to the next run of a task that writes files, as a run whose process ended
     * leaves it, for a video whose move may still finish after this run gave up on it. The row
     * names {@see OwedSidecarMoves::HANDED_OVER} as its process, so the next run keeps it while
     * the video still has its old name.
     *
     * @return Result<null>
     */
    public function handOver(int $id): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.worker_pid', 0, '$.worker_start_mark', :mark)
              WHERE reason = :reason AND subject_id = :id",
            [':reason' => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER], ':mark' => [OwedSidecarMoves::HANDED_OVER, SQLITE3_TEXT]],
            'hand the sidecar moves to the next run',
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return Result::success('The sidecar moves of row ' . $id . ' wait for the next run.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every row, oldest first. A run that is still at work has its row here too, so a caller
     * asks {@see OwedSidecarMoves::$writer} whether the run that wrote it ended.
     *
     * @return Result<list<OwedSidecarMoves>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM scan_owed_work_items WHERE reason = :reason ORDER BY subject_id',
            [':reason' => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT]],
            'read the sidecars owed a move',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(OwedSidecarMoves::fromRow(...), $rows->getValue()), 'The sidecars owed a move are read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The row `$id`, or null when it is gone.
     *
     * @return Result<OwedSidecarMoves|null>
     */
    public function find(int $id): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :id',
            [':reason' => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'read the sidecars owed a move of one video',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : OwedSidecarMoves::fromRow($found), OwedSidecarMoves::class, 'The sidecars owed a move of row ' . $id . ' are read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Takes a row over for the process `$taker` while it still names the process `$from`, and
     * says whether it did, so of two runs that start at once only one makes the moves.
     *
     * @return Result<bool>
     */
    public function takeOver(int $id, ProcessIdentity $from, ProcessIdentity $taker): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.worker_pid', :pid, '$.worker_start_mark', :mark)
              WHERE reason = :reason AND subject_id = :id
                AND json_extract(detail, '$.worker_pid') = :from_pid AND json_extract(detail, '$.worker_start_mark') = :from_mark",
            [
                ':reason'    => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT],
                ':pid'       => [$taker->pid, SQLITE3_INTEGER],
                ':mark'      => [$taker->startMark, SQLITE3_TEXT],
                ':id'        => [$id, SQLITE3_INTEGER],
                ':from_pid'  => [$from->pid, SQLITE3_INTEGER],
                ':from_mark' => [$from->startMark, SQLITE3_TEXT],
            ],
            'take over the sidecar moves of a stopped run',
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return Result::successWithBool($changed->getValue() === 1, 'Row ' . $id . ($changed->getValue() === 1 ? ' taken over.' : ' was taken over by another run.'), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Notes `$now`, a Unix time, as the time at which a run first could not finish the row, unless
     * an earlier run noted one, so the row is dropped once it stayed unfinished for 30 days.
     *
     * @return Result<null>
     */
    public function markUnfinished(int $id, int $now): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.unfinished_since', :now)
              WHERE reason = :reason AND subject_id = :id AND json_extract(detail, '$.unfinished_since') = 0",
            [':reason' => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_INTEGER]],
            'note since when the sidecar moves could not be finished',
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return Result::success('The sidecar moves of row ' . $id . ' wait for a later run.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
