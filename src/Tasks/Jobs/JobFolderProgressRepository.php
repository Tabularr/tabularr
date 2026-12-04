<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\Models\JobLifecycle;

/**
 * How far a run has got in each folder of the media table, read from `runtime.job_listed_files`.
 *
 * A folder row may stand for files the browser never drew, so the browser cannot count them.
 * A run over {@see SettingsRegistry::FOLDER_TASK_TOTAL_MAX_JOB_FILES} files reports no totals,
 * because the browser asks again as its files finish.
 */
class JobFolderProgressRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The run's files in each folder asked for, with the run's task and whether it still works.
     * A folder holding none of the run's files is left out.
     *
     * @param list<string> $folders
     * @param bool $subtree Whether a folder counts the files of its subfolders, as a tree row does.
     * @return Result<FolderTaskTotals>
     */
    public function folderTotals(int $jobId, array $folders, bool $subtree): Result
    {
        $category = LogCategory::forClass(self::class);
        $jobResult = $this->runner->fetchOne(
            'SELECT task_key, status FROM "jobs" WHERE id = :job',
            [':job' => [$jobId, SQLITE3_INTEGER]],
            'folderTotals.job',
            $category,
        );
        if ($jobResult->isFailure()) {
            return $jobResult;
        }
        $job = $jobResult->getValue();
        if ($job === null) {
            return Result::fileNotFoundFailure('Task run not found: ' . $jobId, LogLevel::Debug)->withCategory($category);
        }
        $taskKey = RowCast::string($job['task_key'] ?? '');
        $active = JobLifecycle::isUnfinishedStatus(RowCast::string($job['status'] ?? ''));

        $sizeResult = $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM (SELECT 1 FROM "runtime"."job_listed_files" WHERE job_id = :job AND media_file_id > 0 LIMIT :cap)',
            [':job' => [$jobId, SQLITE3_INTEGER], ':cap' => [SettingsRegistry::FOLDER_TASK_TOTAL_MAX_JOB_FILES + 1, SQLITE3_INTEGER]],
            'folderTotals.size',
            $category,
        );
        if ($sizeResult->isFailure()) {
            return $sizeResult;
        }
        if ($sizeResult->getValue() > SettingsRegistry::FOLDER_TASK_TOTAL_MAX_JOB_FILES) {
            /** @var Result<FolderTaskTotals> $tooLarge */
            $tooLarge = Result::successWithObject(FolderTaskTotals::tooLarge($taskKey, $active), 'The run is too large to total by folder.', LogLevel::Debug)->withCategory($category);
            return $tooLarge;
        }

        $wanted = array_fill_keys($folders, true);
        /** @var array<string, array{0: int, 1: int, 2: int}> $counts */
        $counts = [];
        $streamResult = $this->runner->fetchUntil(
            "SELECT mf.directory AS directory,
                    COUNT(*) AS total,
                    SUM(l.state >= 2) AS finished,
                    SUM(l.state = 5) AS failed
             FROM \"runtime\".\"job_listed_files\" l
             JOIN media_files mf ON mf.id = l.media_file_id
             WHERE l.job_id = :job AND l.media_file_id > 0
             GROUP BY mf.directory",
            [':job' => [$jobId, SQLITE3_INTEGER]],
            'folderTotals',
            static function (array $row) use (&$counts, $wanted, $subtree): bool {
                $directory = RowCast::string($row['directory'] ?? '');
                $add = [RowCast::int($row['total'] ?? 0), RowCast::int($row['finished'] ?? 0), RowCast::int($row['failed'] ?? 0)];
                foreach (self::foldersHolding($directory, $subtree) as $folder) {
                    if (!isset($wanted[$folder])) {
                        continue;
                    }
                    $sum = $counts[$folder] ?? [0, 0, 0];
                    $counts[$folder] = [$sum[0] + $add[0], $sum[1] + $add[1], $sum[2] + $add[2]];
                }
                return true;
            },
            $category,
        );
        if ($streamResult->isFailure()) {
            return $streamResult;
        }

        $byFolder = [];
        foreach ($counts as $folder => [$total, $finished, $failed]) {
            $byFolder[$folder] = ['total' => $total, 'finished' => $finished, 'failed' => $failed];
        }

        /** @var Result<FolderTaskTotals> $loaded */
        $loaded = Result::successWithObject(new FolderTaskTotals($taskKey, $active, $byFolder, false, $sizeResult->getValue() > 0), 'Folder task totals loaded.', LogLevel::Debug)->withCategory($category);
        return $loaded;
    }

    /**
     * The folders whose total counts a file in this directory: the directory, and with
     * subtrees every folder above it.
     *
     * @return list<string>
     */
    private static function foldersHolding(string $directory, bool $subtree): array
    {
        if ($directory === '') {
            return [];
        }
        if (!$subtree) {
            return [$directory];
        }
        $folders = [];
        $path = rtrim($directory, '/');
        while ($path !== '') {
            $folders[] = $path;
            $cut = strrpos($path, '/');
            if ($cut === false || $cut === 0) {
                break;
            }
            $path = substr($path, 0, $cut);
        }
        return $folders;
    }
}
