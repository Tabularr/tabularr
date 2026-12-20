<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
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
 * its row, and Finish Stopped Renames makes the moves the row names. A row's
 * id is the number of the ledger's write that made it, its subject, which the ledger never gives
 * twice, so a run that holds the id of a row another run ended never reaches a later row.
 */
final class OwedSidecarMoveRepository
{
    /** The columns of a row, as {@see OwedSidecarMoves::fromRow()} reads them. */
    private const string COLUMNS = "subject_id AS id, subject_path AS video_path, json_extract(detail, '$.new_video_path') AS new_video_path,
                    json_extract(detail, '$.moves') AS moves_json, json_extract(detail, '$.worker_pid') AS worker_pid,
                    json_extract(detail, '$.worker_start_mark') AS worker_start_mark, json_extract(detail, '$.written_at') AS written_at,
                    detail";

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteConnection $db;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
        public readonly OwedRenameRows $rows,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes down the sidecar moves that follow the video from `$videoPath` to `$newVideoPath`,
     * by the process `$writer` for the run it is in, and gives the row's id.
     *
     * @param list<SidecarMove> $moves
     * @param bool $byMediaManager Whether Sonarr or Radarr renames the video, which it may still do after the run ended.
     * @return Result<int>
     */
    public function write(string $videoPath, string $newVideoPath, array $moves, ProcessIdentity $writer, int $now, bool $byMediaManager = false): Result
    {
        $category = LogCategory::forClass(self::class);
        $json = Json::encodeStored(OwedSidecarMoves::stored($moves));
        $note = Json::encodeStored($this->rows->noteOf([dirname($videoPath), dirname($newVideoPath)])->stored() + ['by_media_manager' => $byMediaManager]);
        if ($json === null || $note === null) {
            return Result::invalidJsonFailure('The sidecar moves of ' . LogText::path($videoPath) . ' could not be written as JSON: ' . json_last_error_msg())->withCategory($category);
        }
        // The row is on the disk before the video moves, so a power cut after the move finds it.
        $rows = $this->db->withSyncedCommits(fn(): Result => $this->ledger->write(fn(int $seq): Result => $this->runner->executeReturning(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
             VALUES (:reason, '', :seq, :video_path,
                     json_patch(:note, json_object('new_video_path', :new_video_path, 'moves', :moves_json, 'worker_pid', :worker_pid,
                                                   'worker_start_mark', :worker_start_mark, 'written_at', :now)),
                     datetime(:now, 'unixepoch'), :seq)
             RETURNING subject_id AS id",
            [
                ':reason'            => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT],
                ':seq'               => [$seq, SQLITE3_INTEGER],
                ':video_path'        => [$videoPath, SQLITE3_TEXT],
                ':new_video_path'    => [$newVideoPath, SQLITE3_TEXT],
                ':moves_json'        => [$json, SQLITE3_TEXT],
                ':note'              => [$note, SQLITE3_TEXT],
                ':worker_pid'        => [$writer->pid, SQLITE3_INTEGER],
                ':worker_start_mark' => [$writer->startMark, SQLITE3_TEXT],
                ':now'               => [$now, SQLITE3_INTEGER],
            ],
            'write down the sidecars that follow a video',
            $category,
        ), 'write down the sidecars that follow a video'));
        if ($rows->isFailure()) {
            return $rows;
        }
        $id = RowCast::int($rows->getValue()[0]['id'] ?? 0);

        return Result::successWithInt($id, count($moves) . ' sidecar moves of ' . LogText::path($videoPath) . ' written down.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * Hands a row on, as a run whose process ended leaves it, for a video whose move may still
     * finish after this run gave up on it. The row names {@see OwedSidecarMoves::HANDED_OVER} as
     * its process, so it stays while the media manager may still rename the video.
     *
     * @return Result<null>
     */
    public function handOver(int $id): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.worker_pid', 0, '$.worker_start_mark', :mark)
              WHERE reason = :reason AND subject_id = :id",
            [':reason' => [OwedWorkLedger::SIDECAR_MOVE, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER], ':mark' => [OwedSidecarMoves::HANDED_OVER, SQLITE3_TEXT]],
            'hand the sidecar moves on',
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return Result::success('The sidecar moves of row ' . $id . ' wait for the rename of their video.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
}
