<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\VolumeIdentity;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * What the rows of unfinished renames of the owed work ledger have in common, the reasons
 * {@see OwedWorkLedger::NAME_TRADE}, {@see OwedWorkLedger::SIDECAR_MOVE}, {@see OwedWorkLedger::FILE_RECORD},
 * {@see OwedWorkLedger::RENAME_RUN}, and {@see OwedWorkLedger::TITLE_FOLDER_MOVE}: the process that holds a row, the attempts that could not finish
 * it, and its end. The number that names a row is the ledger's and never names two, so it is enough for
 * every reason.
 */
final readonly class OwedRenameRows
{
    private SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private RuntimeProcessContext $process,
        private VolumeIdentity $volumes,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * What a new row says of the run this process is in and of the volumes the folders are on. A folder
     * that does not exist yet is made on the volume of the nearest one above it.
     *
     * @param list<string> $folders
     */
    public function noteOf(array $folders): OwedRenameNote
    {
        $volumes = [];
        foreach (array_unique($folders) as $folder) {
            $existing = $folder;
            while (!is_dir(WindowsLongPath::forPhp($existing)) && dirname($existing) !== $existing) {
                $existing = dirname($existing);
            }
            $volumes[$folder] = $this->volumes->of($existing) ?? '';
        }

        return new OwedRenameNote($this->process->jobId(), $this->process->asksConnections(), $volumes);
    }

    /**
     * The reasons that hold a row an attempt could not finish.
     *
     * @return Result<list<string>>
     */
    public function reasonsThatWait(): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT DISTINCT reason FROM scan_owed_work_items
              WHERE reason IN ('name-trade', 'sidecar-move', 'file-record', 'rename-run', 'title-folder-move') AND COALESCE(json_extract(detail, '$.why'), '') <> ''",
            [],
            'read which unfinished renames wait',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['reason'] ?? ''), $rows->getValue()), 'The unfinished renames that wait are read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes a row once nothing of it is left to do.
     *
     * @return Result<null>
     */
    public function delete(int $id): Result
    {
        $deleted = $this->runner->execute(
            "DELETE FROM scan_owed_work_items WHERE reason IN ('name-trade', 'sidecar-move', 'file-record', 'rename-run', 'title-folder-move') AND subject_id = :id",
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete a finished rename',
            LogCategory::forClass(self::class),
        );

        return $deleted->isFailure() ? $deleted : self::done('The unfinished rename of row ' . $id . ' is done.');
    }

    /**
     * Takes a row over for the process `$taker` while it still names the process `$from`, and says
     * whether it did, so of two processes that start at once only one finishes the rename.
     *
     * @return Result<bool>
     */
    public function takeOver(int $id, ProcessIdentity $from, ProcessIdentity $taker): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.worker_pid', :pid, '$.worker_start_mark', :mark)
              WHERE reason IN ('name-trade', 'sidecar-move', 'file-record', 'rename-run', 'title-folder-move') AND subject_id = :id
                AND json_extract(detail, '$.worker_pid') = :from_pid AND json_extract(detail, '$.worker_start_mark') = :from_mark",
            [
                ':id'        => [$id, SQLITE3_INTEGER],
                ':pid'       => [$taker->pid, SQLITE3_INTEGER],
                ':mark'      => [$taker->startMark, SQLITE3_TEXT],
                ':from_pid'  => [$from->pid, SQLITE3_INTEGER],
                ':from_mark' => [$from->startMark, SQLITE3_TEXT],
            ],
            'take over the unfinished rename of a stopped run',
            LogCategory::forClass(self::class),
        );
        if ($changed->isFailure()) {
            return $changed;
        }

        return Result::successWithBool($changed->getValue() === 1, 'Row ' . $id . ($changed->getValue() === 1 ? ' taken over.' : ' was taken over by another run.'), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes down that an attempt at `$now`, a Unix time, could not finish the row and why, and when the
     * next one may begin, which is later the more attempts failed.
     *
     * @return Result<null>
     */
    public function waits(int $id, OwedRenameNote $note, string $why, int $now): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items
                SET detail = json_set(detail, '$.unfinished_since', :since, '$.why', :why, '$.tries', :tries, '$.retry_at', :retry_at)
              WHERE reason IN ('name-trade', 'sidecar-move', 'file-record', 'rename-run', 'title-folder-move') AND subject_id = :id",
            [
                ':id'       => [$id, SQLITE3_INTEGER],
                ':since'    => [$note->unfinishedSince > 0 ? $note->unfinishedSince : $now, SQLITE3_INTEGER],
                ':why'      => [$why, SQLITE3_TEXT],
                ':tries'    => [$note->tries + 1, SQLITE3_INTEGER],
                ':retry_at' => [$now + OwedRenameNote::secondsAfter($note->tries + 1), SQLITE3_INTEGER],
            ],
            'note why a rename could not be finished',
            LogCategory::forClass(self::class),
        );

        return $changed->isFailure() ? $changed : self::done('The unfinished rename of row ' . $id . ' is tried again later.');
    }

    /**
     * Writes down that the library lists the files of the row where they ended, so a stop before the row
     * goes does not have their records move a second time.
     *
     * @return Result<null>
     */
    public function followed(int $id): Result
    {
        $changed = $this->runner->execute(
            "UPDATE scan_owed_work_items SET detail = json_set(detail, '$.followed', 1) WHERE reason IN ('name-trade', 'sidecar-move', 'file-record', 'rename-run', 'title-folder-move') AND subject_id = :id",
            [':id' => [$id, SQLITE3_INTEGER]],
            'note that the library follows a finished rename',
            LogCategory::forClass(self::class),
        );

        return $changed->isFailure() ? $changed : self::done('The library follows the files of row ' . $id . '.');
    }

    /** @return Result<null> */
    private static function done(string $message): Result
    {
        return Result::success($message, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
