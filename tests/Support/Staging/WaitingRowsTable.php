<?php

declare(strict_types=1);

namespace Tests\Support\Staging;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V83StagedOutputs;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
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
        $logger = FileTransferFactory::silentLogger();
        $runner = (new SqliteRunnerFactory())->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        foreach ($rows as $row) {
            $written = $runner->execute(
                'INSERT INTO staged_outputs
                    (id, job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, report_json, bytes, staged_at, review_reason)
                    VALUES (:id, :job, :task, :file, :source, :size, :mtime, :outputs, :report, :bytes, :at, :reason)',
                [
                    ':id'      => [$row->id, SQLITE3_INTEGER],
                    ':job'     => [$row->jobId, SQLITE3_INTEGER],
                    ':task'    => [$row->taskKey, SQLITE3_TEXT],
                    ':file'    => [$row->mediaFileId, SQLITE3_INTEGER],
                    ':source'  => [$row->sourcePath, SQLITE3_TEXT],
                    ':size'    => [$row->sourceSize, SQLITE3_INTEGER],
                    ':mtime'   => [$row->sourceMtime, SQLITE3_INTEGER],
                    ':outputs' => [StagedOutput::filesToJson($row->files) ?? '[]', SQLITE3_TEXT],
                    ':report'  => [$row->report?->toJson(), $row->report === null ? SQLITE3_NULL : SQLITE3_TEXT],
                    ':bytes'   => [$row->bytes, SQLITE3_INTEGER],
                    ':at'      => [$row->stagedAt, SQLITE3_TEXT],
                    ':reason'  => [$row->reviewReason, $row->reviewReason === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ],
                'WaitingRowsTable insert',
            );
            if ($written->isFailure() || $db->changes() !== 1) {
                self::fail('The staged row ' . $row->id . ' could not be written, as a row of the same task and file would not be. ' . $written->getMessage());
            }
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return new StagedOutputRepository($main, new SqliteRunnerFactory(), $logger, new TaskRegistry(), new ResultHandler($logger));
    }
}
