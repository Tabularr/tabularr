<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * How many of a run's files it found removed, in each folder and each title of one block of
 * the results view. A run that lists removed files marks each one it found so as matched, so
 * a folder row and a title card can say how many of their files went.
 */
class RunRemovedFileCounts
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $runnerFactory)
    {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * @param list<string> $folders
     * @return Result<array<int|string, int>> Each folder that holds a removed file, to how many it holds. A folder named by digits alone is an integer key, as PHP makes it.
     */
    public function byFolder(int $jobId, array $folders): Result
    {
        return $this->counts($jobId, $folders, SQLITE3_TEXT, 'mf.directory', '');
    }

    /**
     * @param list<int> $titleIds
     * @return Result<array<int|string, int>> Each title that holds a removed file, to how many it holds.
     */
    public function byTitle(int $jobId, array $titleIds): Result
    {
        return $this->counts($jobId, $titleIds, SQLITE3_INTEGER, 'mi.media_title_id', ' CROSS JOIN media_items mi ON mi.id = mf.media_item_id');
    }

    /**
     * @param list<int|string> $keys
     * @return Result<array<int|string, int>>
     */
    private function counts(int $jobId, array $keys, int $type, string $keyColumn, string $join): Result
    {
        if ($keys === []) {
            return Result::successWithArray([]);
        }
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::placeholders($keys, $allocator, $type);
        $job = SqlFragment::placeholders([$jobId], $allocator, SQLITE3_INTEGER);
        $rows = $this->runner->fetchAll(
            /* sql-identifier: the key column and the join are this class's own constants */
            'SELECT /* bulk-read-allow: one row per key the caller names */ ' . $keyColumn . ' AS k, COUNT(1) AS n
               FROM runtime.job_files jf CROSS JOIN media_files mf ON mf.id = jf.media_file_id' . $join . '
              WHERE jf.job_id = ' . $job->sql . ' AND jf.matched = 1 AND ' . $keyColumn . ' IN (' . $in->sql . ')
              GROUP BY ' . $keyColumn,
            $job->bindings + $in->bindings,
            'removed files of a run',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $counts = [];
        foreach ($rows->getValue() as $row) {
            $key = $row['k'] ?? null;
            if (is_int($key) || is_string($key)) {
                $counts[$key] = RowCast::int($row['n'] ?? null);
            }
        }

        return Result::successWithArray($counts);
    }
}
