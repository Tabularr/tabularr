<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Reads the paths a batch run's library query gives, one at a time, on a read-only connection of
 * its own, which it closes when the read ends.
 *
 * A read that stays open holds its snapshot of the library database for as long as it lasts, and
 * a run that lists its files writes its list while the read is open. On the run's own connection
 * that read would keep the connection inside a transaction, so its writes to runtime.db would hold
 * the write lock for the whole listing, and a write to the library database, such as the run's
 * counts, could fail with SQLITE_BUSY_SNAPSHOT once another process wrote to it. A connection of
 * its own reads while the run's connection writes.
 */
class LibraryListingReader
{
    public function __construct(
        private readonly MainDatabase $mainDatabase,
        private readonly SqliteConnectionFactory $connectionFactory,
        private readonly SqliteRunnerFactory $runnerFactory,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Hands `$onPath` each non-empty `file_path` the query gives, in the query's order.
     *
     * @param \Closure(string): void $onPath
     * @return Result<null>
     */
    public function eachPath(BuiltQuery $query, \Closure $onPath): Result
    {
        $validated = SearchQueryValidator::validate($query->sql);
        if ($validated->isFailure()) {
            return $validated;
        }
        $db = $this->connectionFactory->open($this->mainDatabase->getDatabasePath(), $this->logger, flags: SQLITE3_OPEN_READONLY);
        try {
            $read = $this->runnerFactory->createStatementRunner($db, $this->logger, SqliteRetryPolicy::defaultRead())->fetchUntil(
                $query->sql,
                $query->bindings,
                'LibraryListingReader eachPath',
                static function (array $row) use ($onPath): bool {
                    $path = $row['file_path'] ?? null;
                    if (is_string($path) && $path !== '') {
                        $onPath($path);
                    }

                    return true;
                },
                LogCategory::forClass(self::class),
            );
        } finally {
            $db->close();
        }
        if ($read->isFailure()) {
            return $read;
        }

        return Result::success('Library paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
