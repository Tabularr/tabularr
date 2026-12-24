<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\Changes\SharedCounts;
use App\Core\Database\Changes\SharedCountSource;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Reads the extensions the library's live files carry, lowercase and most used first, for
 * the library half of the extension and subtitle format catalogs, which the filter builder and
 * the Scanning settings page show.
 *
 * The query scans the partial index `idx_media_files_sort_file_extension`, which holds only
 * live rows. The planner otherwise picks the `deleted_at` index and sorts every row: 32 ms
 * against 320 ms on a copy of a library of more than 500,000 files on 2026-10-03. It still reads one entry
 * for each live file, 1.04 s once the database's pages had left memory on a library of more than
 * 500,000 files, so the list is stored once for every process in {@see SharedCounts}, and the process
 * that changed the files counts it again, as the counts of the top bar are.
 */
class FileExtensionCountRepository implements SharedCountSource
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $runnerFactory,
        private readonly SharedCounts    $kept,
        private readonly ResultHandler   $resultHandler,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Each extension with its live file count, most used first.
     *
     * @return Result<list<array{extension: string, files: int}>>
     */
    public function extensions(): Result
    {
        /** @var Result<list<array{extension: string, files: int}>> */
        return $this->kept->remember('file-extensions', $this->read(...));
    }

    /** Counts the list again when a write left it stale. */
    #[Override]
    public function refreshSharedCounts(): void
    {
        $this->extensions()->log($this->resultHandler, __METHOD__);
    }

    /** @return Result<list<array{extension: string, files: int}>> */
    private function read(): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT LOWER(file_extension) AS extension, COUNT(*) AS files
               FROM media_files INDEXED BY idx_media_files_sort_file_extension
              WHERE deleted_at IS NULL AND file_extension IS NOT NULL AND file_extension != ''
              GROUP BY file_extension COLLATE NOCASE
              ORDER BY files DESC, extension
              LIMIT 500",
            [],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $extensions = [];
        foreach ($rows->getValue() as $row) {
            $extensions[] = [
                'extension' => Cast::toString($row['extension'] ?? ''),
                'files'     => Cast::toInt($row['files'] ?? 0),
            ];
        }

        /** @var Result<list<array{extension: string, files: int}>> $result */
        $result = Result::successWithArray($extensions);
        return $result;
    }
}
