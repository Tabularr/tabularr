<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Indexes each job file's outcome and original filename for monitor pagination.
 *
 * A file still queued or in flight has a NULL outcome and stays out of the outcome index. A
 * file then enters the index once, when it resolves, rather than moving between two random
 * positions in it, which halves the index writes of a large run.
 */
final class R27JobFileMonitorIndexes implements RuntimeMigrationStep
{
    private const string OUTCOME = "TEXT GENERATED ALWAYS AS (CASE
        WHEN lower(trim(status)) IN ('failed', 'errored') THEN 'failed'
        WHEN lower(trim(status)) = 'skipped' THEN 'skipped'
        WHEN lower(trim(status)) IN ('queued', 'processing', 'running', 'starting') THEN NULL
        WHEN COALESCE(effect, '') = 'staged' THEN 'staged'
        WHEN (COALESCE(effect, '') IN ('changed', 'would_change')
            OR COALESCE(matched, 0) = 1
            OR (effect IS NULL AND (COALESCE(new_media_file_id, 0) > 0
                OR lower(trim(status)) IN ('changed', 'found', 'matched')))) THEN 'changed'
        ELSE 'unchanged' END) VIRTUAL";

    public function targetVersion(): int
    {
        return 27;
    }

    public function describe(): string
    {
        return 'Indexing task monitor outcomes and filenames';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$main->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin task monitor migration: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $result = $this->build($main, $ddl, $logger);
        if ($result->isFailure()) {
            $main->exec('ROLLBACK');
            return $result;
        }
        if (!$main->exec('COMMIT')) {
            $message = $main->lastErrorMsg();
            $main->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit task monitor migration: ' . $message)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $result;
    }

    /** @return Result<null> Backfills names before building the indexes in the same transaction. */
    private function build(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->addColumnIfMissing($main, 'job_files', 'outcome', self::OUTCOME)
            || !$ddl->addColumnIfMissing($main, 'job_files', 'sort_name', 'TEXT COLLATE NOCASE')) {
            return Result::databaseFailure('Could not add task monitor columns: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (!$main->exec("UPDATE runtime.job_files SET sort_name = (
                SELECT NULLIF(mf.filename, '') FROM main.media_files mf WHERE mf.id = job_files.media_file_id
            ) WHERE sort_name IS NULL")) {
            return Result::databaseFailure('Could not backfill task monitor filenames: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $update = $main->prepare('UPDATE runtime.job_files SET sort_name = :name WHERE id = :id');
        if ($update === false) {
            return Result::databaseFailure('Could not prepare task monitor path backfill: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $runner = (new SqliteRunnerFactory())->createStatementRunner($main, $logger);
        $writeFailed = false;
        $readResult = $runner->fetchUntil(
            "SELECT jf.id, COALESCE(mf.file_path, jf.file_path, '') AS path
             FROM runtime.job_files jf LEFT JOIN main.media_files mf ON mf.id = jf.media_file_id
             WHERE jf.sort_name IS NULL",
            [],
            'Backfill task monitor paths',
            static function (array $row) use ($update, &$writeFailed): bool {
                $update->bindValue(':name', basename(PathNormalizer::toUnix(RowCast::string($row['path']))), SQLITE3_TEXT);
                $update->bindValue(':id', RowCast::int($row['id']), SQLITE3_INTEGER);
                $written = $update->execute();
                if ($written === false) {
                    $writeFailed = true;
                    return false;
                }
                $written->finalize();
                $update->reset();
                return true;
            },
            LogCategory::forClass(self::class),
        );
        $update->close();
        if ($readResult->isFailure()) {
            return $readResult;
        }
        if ($writeFailed) {
            return Result::databaseFailure('Could not backfill a task monitor path: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (!$main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_files_job_outcome_name ON job_files(job_id, outcome, sort_name) WHERE outcome IS NOT NULL')
            || !$main->exec('CREATE INDEX IF NOT EXISTS runtime.idx_job_files_job_name ON job_files(job_id, sort_name)')) {
            return Result::databaseFailure('Could not index task monitor files: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Task monitor files indexed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
