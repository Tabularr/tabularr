<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Reads the extensions the library's live files carry, lowercase and most used first, for
 * the library half of the extension and subtitle format catalogs.
 *
 * The query scans the partial index `idx_media_files_sort_file_extension`, which holds only
 * live rows. The planner otherwise picks the `deleted_at` index and sorts every row: 32 ms
 * against 320 ms on the 710,000 files of the live copy on 2026-10-03. The list is cached
 * under {@see CacheNamespace::FIELD_POPULATION}, which a full library scan that changed something bumps.
 */
class FileExtensionCountRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $runnerFactory,
        private readonly VersionedCache  $cache,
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
        return $this->cache->get(
            CacheNamespace::FIELD_POPULATION,
            'file_extensions',
            $this->read(...),
            static fn(Result $read): bool => $read->isSuccess(),
        );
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
