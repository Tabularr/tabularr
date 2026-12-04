<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/** Which of the paths a service reported the library holds, as live files and as titles. */
class RecentChangeTargetRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * @param list<string> $filePaths
     * @return Result<array<string, true>> the paths a live `media_files` row holds
     */
    public function liveFilePaths(array $filePaths): Result
    {
        return $this->present('SELECT file_path AS path FROM media_files WHERE deleted_at IS NULL AND ', 'file_path', $filePaths, 'live files of reported changes');
    }

    /**
     * @param list<string> $titlePaths
     * @return Result<array<string, true>> the paths a `media_titles` row holds
     */
    public function heldTitlePaths(array $titlePaths): Result
    {
        return $this->present('SELECT title_path AS path FROM media_titles WHERE ', 'title_path', $titlePaths, 'titles of reported changes');
    }

    /**
     * @param 'file_path'|'title_path' $column
     * @param list<string> $paths
     * @return Result<array<string, true>>
     */
    private function present(string $select, string $column, array $paths, string $context): Result
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($paths)), 400) as $chunk) {
            $in = SqlFragment::inList($column, $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the select and the column are literals of this class */
                $select . $in->sql,
                $in->bindings,
                $context,
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $found[RowCast::string($row['path'] ?? null)] = true;
            }
        }

        return Result::successWithArray($found, 'Reported paths looked up.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
