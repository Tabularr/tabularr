<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/** Measures history records without optional SQLite extensions or cached measurements. */
class FileHistoryStorageRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $runnerFactory,
        LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger);
    }

    /**
     * Measures value bytes and counts in one read snapshot. Live-only indexes hold no history entries.
     * The other indexes store the path, deletion time and item id with a rowid each. The index of the
     * replaced files stores the edge hash of those alone, with at most 24 bytes for the size, the rowid,
     * and the headers.
     *
     * @return Result<FileHistoryStorage>
     */
    public function measure(): Result
    {
        $result = $this->runner->fetchOne(
            'WITH history AS (
                SELECT COUNT(*) AS history_count,
                       COALESCE(SUM(length(CAST(file_path AS BLOB))
                           + length(CAST(filename AS BLOB))
                           + length(CAST(file_extension AS BLOB))
                           + COALESCE(length(CAST(edge_hash AS BLOB)), 0)
                           + length(CAST(deleted_at AS BLOB))
                           + COALESCE(length(CAST(deleted_reason AS BLOB)), 0)
                           + length(CAST(created_at AS BLOB))), 0) AS row_value_bytes,
                       COALESCE(SUM(length(CAST(file_path AS BLOB))
                           + length(CAST(deleted_at AS BLOB))
                           + CASE WHEN deleted_reason = \'changed\' THEN COALESCE(length(CAST(edge_hash AS BLOB)), 0) + 24 ELSE 0 END), 0) AS index_value_bytes
                FROM media_files WHERE deleted_at IS NOT NULL
             )
             SELECT (SELECT COUNT(*) FROM media_files) AS total_count, history.* FROM history',
            [],
            __METHOD__,
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        if ($row === null) {
            return Result::databaseFailure('File history storage measurement returned no counts.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(FileHistoryStorage::fromRow($row), 'File history storage measured.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
