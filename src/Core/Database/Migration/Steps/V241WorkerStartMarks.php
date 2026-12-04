<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;

/**
 * v240 to v241: `jobs.worker_start_mark` keeps the start mark of the worker beside
 * `worker_pid`, as {@see ProcessIdentity} describes.
 *
 * A run that is started, running or canceling and has a worker takes
 * {@see ProcessIdentity::EARLIER_VERSION_MARK}, which no process gives. Its worker belongs
 * to the version before, and a step runs only once the app starts on a new version, after
 * every way of updating stopped the old one with its workers. Its pid may belong to another
 * program by now, so the run ends as soon as the stale-run sweep sees it, and nothing signals
 * that pid. Every other row keeps an empty mark.
 */
final class V241WorkerStartMarks implements MigrationStep
{
    public function targetVersion(): int
    {
        return 241;
    }

    public function describe(): string
    {
        return 'Recording when each task worker started, so a reused process number is never taken for it';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'worker_start_mark', "TEXT NOT NULL DEFAULT ''");

        $stmt = $db->prepare(
            "UPDATE jobs SET worker_start_mark = :mark
             WHERE status IN ('starting', 'running', 'cancel_requested') AND worker_pid > 0 AND worker_start_mark = ''",
        );
        if ($stmt === false) {
            return Result::databaseFailure('Failed to prepare the worker start mark update: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':mark', ProcessIdentity::EARLIER_VERSION_MARK, SQLITE3_TEXT);
        $result = $stmt->execute();
        if ($result === false) {
            return Result::databaseFailure('Failed to mark the runs of the earlier version: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $result->finalize();
        $marked = $db->changes();

        return Result::success(
            $marked > 0 ? sprintf('Marked %d unfinished runs as belonging to the earlier version.', $marked) : 'Column ensured.',
            $marked > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
