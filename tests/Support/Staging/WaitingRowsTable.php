<?php

declare(strict_types=1);

namespace Tests\Support\Staging;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use Tests\Support\FileTransferFactory;

/**
 * A `staged_outputs` table in memory holding the rows a test names, each with its own ID, run,
 * and date, and the repository that reads it, so a test of the Staged Files page runs the SQL that
 * filters, sorts, pages, and sums the rows. A test case uses it.
 */
trait WaitingRowsTable
{
    /** @param list<StagedOutput> $rows */
    private static function tableHolding(array $rows): StagedOutputRepository
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(V83StagedOutputs::ddl());
        $db->exec('ALTER TABLE staged_outputs ADD COLUMN review_reason TEXT');
        $db->exec('ALTER TABLE staged_outputs RENAME COLUMN task_id TO task_key');
        foreach ($rows as $row) {
            $insert = $db->prepare('INSERT INTO staged_outputs
                (id, job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, report_json, bytes, staged_at, review_reason)
                VALUES (:id, :job, :task, :file, :source, :size, :mtime, :outputs, :report, :bytes, :at, :reason)');
            if ($insert === false) {
                throw new \RuntimeException('The staged row could not be prepared.');
            }
            $insert->bindValue(':id', $row->id, SQLITE3_INTEGER);
            $insert->bindValue(':job', $row->jobId, SQLITE3_INTEGER);
            $insert->bindValue(':task', $row->taskKey, SQLITE3_TEXT);
            $insert->bindValue(':file', $row->mediaFileId, SQLITE3_INTEGER);
            $insert->bindValue(':source', $row->sourcePath, SQLITE3_TEXT);
            $insert->bindValue(':size', $row->sourceSize, SQLITE3_INTEGER);
            $insert->bindValue(':mtime', $row->sourceMtime, SQLITE3_INTEGER);
            $insert->bindValue(':outputs', StagedOutput::filesToJson($row->files) ?? '[]', SQLITE3_TEXT);
            $insert->bindValue(':report', $row->report?->toJson(), $row->report === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->bindValue(':bytes', $row->bytes, SQLITE3_INTEGER);
            $insert->bindValue(':at', $row->stagedAt, SQLITE3_TEXT);
            $insert->bindValue(':reason', $row->reviewReason, $row->reviewReason === null ? SQLITE3_NULL : SQLITE3_TEXT);
            if ($insert->execute() === false || $db->changes() !== 1) {
                throw new \RuntimeException('The staged row ' . $row->id . ' could not be written, as a row of the same task and file would not be.');
            }
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = FileTransferFactory::silentLogger();

        return new StagedOutputRepository($main, new SqliteRunnerFactory(), $logger, new TaskRegistry(), new ResultHandler($logger));
    }
}
