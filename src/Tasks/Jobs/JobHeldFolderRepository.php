<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;
use App\Library\Scanner\RunHeldFolders;
use App\Library\ValueObjects\LeftFolder;
use App\Tasks\Execution\TaskRegistry;

/**
 * The table `job_held_folders`, the folders each running run takes files from or puts files into.
 *
 * A run writes a folder before it touches it, and a library scan that meets the folder leaves it and
 * marks it as asked for. A row holds its folder only while its run is running and has not released it,
 * so the row of a run that was killed holds nothing once Tabularr has closed the run. The rows stay
 * until {@see \App\Tasks\System\HeldFolderScans} has queued the scan they are owed, so a stop between
 * the two leaves the debt for the next runner.
 *
 * Folders compare by {@see PathHolds::waitKey()}, as the paths two runs take turns on do.
 */
class JobHeldFolderRepository implements RunHeldFolders
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TaskRegistry $taskRegistry,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes that run `$jobId` holds `$folder`. A folder it released before is held again, and keeps
     * the mark that a scan asked for it.
     *
     * @return Result<int>
     */
    public function hold(int $jobId, string $folder): Result
    {
        return $this->runner->execute(
            'INSERT INTO job_held_folders (folder_key, job_id, folder) SELECT :key, id, :folder FROM jobs WHERE id = :job
             ON CONFLICT (folder_key, job_id) DO UPDATE SET released = 0 WHERE released = 1',
            [':key' => [PathHolds::waitKey($folder), SQLITE3_TEXT], ':folder' => [$folder, SQLITE3_TEXT], ':job' => [$jobId, SQLITE3_INTEGER]],
            'hold folder',
            LogCategory::forClass(self::class),
        );
    }

    #[\Override]
    public function leave(string $path): Result
    {
        $keys = [];
        for ($key = PathHolds::waitKey($path); $key !== ''; $key = PathHolds::folderOf($key)) {
            $keys[] = $key;
        }
        $bindings = [':keys' => [Json::encodeValue($keys) ?? '[]', SQLITE3_TEXT]];
        $read = $this->runner->fetchOne(
            "SELECT h.job_id, h.folder, h.folder_key, h.asked, j.task_key
               FROM json_each(:keys) k CROSS JOIN job_held_folders h ON h.folder_key = k.value AND h.released = 0
               CROSS JOIN jobs j ON j.id = h.job_id AND j.status = 'running'
              ORDER BY h.job_id",
            $bindings,
            'leave held folder',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure() || $read->getValue() === null) {
            return $read->isFailure() ? Result::databaseFailure($read->getMessage()) : Result::success('No run holds the folder.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $row = $read->getValue();
        $jobId = RowCast::int($row['job_id'] ?? null);
        if (RowCast::int($row['asked'] ?? null) === 0) {
            $asked = $this->runner->execute(
                'UPDATE job_held_folders SET asked = 1 WHERE folder_key = :key AND job_id = :job AND released = 0',
                [':key' => [RowCast::string($row['folder_key'] ?? null), SQLITE3_TEXT], ':job' => [$jobId, SQLITE3_INTEGER]],
                'ask for held folder',
                LogCategory::forClass(self::class),
            );
            // The run was done with the folder in between, so the scan reads it now.
            if ($asked->isFailure() || $asked->getValue() === 0) {
                return $asked->isFailure() ? Result::databaseFailure($asked->getMessage()) : Result::success('The run is done with the folder.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
        }
        $taskKey = RowCast::string($row['task_key'] ?? null);

        return Result::successWithObject(
            new LeftFolder($jobId, $this->taskRegistry->get($taskKey)?->getLabel() ?? $taskKey, RowCast::string($row['folder'] ?? null)),
            '',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks the folders run `$jobId` is done with, all of them or the one at `$folder`, so a library
     * scan reads them, and returns those a scan left.
     *
     * @return Result<list<string>>
     */
    public function release(int $jobId, ?string $folder = null): Result
    {
        $bindings = [':job' => [$jobId, SQLITE3_INTEGER], ':key' => [$folder === null ? null : PathHolds::waitKey($folder), $folder === null ? SQLITE3_NULL : SQLITE3_TEXT]];
        $released = $this->runner->execute(
            'UPDATE job_held_folders SET released = 1 WHERE job_id = :job AND released = 0 AND (:key IS NULL OR folder_key = :key)',
            $bindings,
            'release held folders',
            LogCategory::forClass(self::class),
        );
        if ($released->isFailure()) {
            return Result::databaseFailure($released->getMessage());
        }
        $asked = $this->runner->fetchAll(
            'SELECT folder FROM job_held_folders WHERE job_id = :job AND released = 1 AND asked = 1 AND (:key IS NULL OR folder_key = :key) ORDER BY folder',
            $bindings,
            'read released folders',
            LogCategory::forClass(self::class),
        );

        return $asked->isFailure() ? Result::databaseFailure($asked->getMessage()) : Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['folder'] ?? null), $asked->getValue()), '', LogLevel::Debug);
    }

    /**
     * Removes the released rows of run `$jobId`, once the scan they were owed is queued.
     *
     * @return Result<int>
     */
    public function forgetReleased(int $jobId, ?string $folder = null): Result
    {
        return $this->runner->execute(
            'DELETE FROM job_held_folders WHERE job_id = :job AND released = 1 AND (:key IS NULL OR folder_key = :key)',
            [':job' => [$jobId, SQLITE3_INTEGER], ':key' => [$folder === null ? null : PathHolds::waitKey($folder), $folder === null ? SQLITE3_NULL : SQLITE3_TEXT]],
            'forget released folders',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The runs that are over, or that released a folder, whose rows are still here, as after a worker
     * was killed or the computer restarted, and the runs that are over and still owe Sonarr and Radarr
     * the titles they moved whole, see {@see \App\Tasks\System\StoppedMoveTitles}, also when no folder
     * of theirs is held any more.
     *
     * @return Result<list<int>>
     */
    public function runsToSettle(): Result
    {
        $runs = $this->runner->fetchColumnList(
            "SELECT h.job_id FROM job_held_folders h JOIN jobs j ON j.id = h.job_id WHERE j.status <> 'running'
             UNION
             SELECT o.subject_id FROM scan_owed_work_items o JOIN jobs j ON j.id = o.subject_id
             WHERE o.reason = '" . OwedWorkLedger::STOPPED_MOVE . "' AND j.status <> 'running'",
            [],
            'runs with folders to settle',
            LogCategory::forClass(self::class),
        );

        return $runs->isFailure() ? Result::databaseFailure($runs->getMessage()) : Result::successWithArray(array_map(RowCast::int(...), $runs->getValue()), '', LogLevel::Debug);
    }
}
