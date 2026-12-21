<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteBusyRetry;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Identity\MediaIdentityRepository;

/**
 * The shared write-transaction boundary for the main database.
 *
 * Every media repository, including {@see MediaFileRepository}, {@see MediaIdentityRepository}
 * and {@see LiveFileSnapshotRepository}, shares the one {@see SqliteConnection} owned by
 * {@see MainDatabase}. A `BEGIN IMMEDIATE` and `COMMIT` issued on that connection covers
 * statements from any of them, so a single transaction opened here wraps writes that span
 * several repositories in one atomic unit. This collaborator is the single home for that
 * boundary.
 *
 * It invalidates no cache, and must not start. Bumping
 * {@see \App\Core\Cache\CacheNamespace::FIELD_POPULATION} on every commit, so the builders'
 * hint cache refreshes across workers, runs once per committed row. During a scan that is a
 * `cache_versions` upsert per file, contending for the writer lock the scan needs, and it
 * drove that counter past 2.1M on a 700k-file library. A coalescing `bumpDeferred()` did not
 * save it either. The hint cache ages out on its own and is bumped once, at the end of an
 * unscoped scan. See {@see \App\Core\Cache\CacheNamespace::ttlSeconds()}.
 */
class MediaWriteTransaction
{
    private readonly SqliteConnection $db;
    private readonly SqliteTransactionRunner $sqliteTransactionRunner;

    public function __construct(
        private readonly MainDatabase                   $mainDatabase,
        private readonly LoggerInterface                   $logger,
        SqliteRunnerFactory               $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteTransactionRunner = $sqliteRunnerFactory->createTransactionRunner($this->db, $this->logger, $policy);
    }

    /**
     * Runs `$operation` as a savepoint of the transaction {@see run()} holds, or as a transaction of
     * its own when none is open, so a failure rolls back what it wrote and nothing written before it
     * in the same transaction.
     *
     * @template T
     * @param callable(): Result<T> $operation
     * @return Result<T>
     */
    public function savepoint(callable $operation): Result
    {
        return $this->sqliteTransactionRunner->runSavepoint($operation, 'MediaRepository savepoint');
    }

    /**
     * Runs a short write transaction with bounded retry for SQLITE_BUSY and SQLITE_LOCKED.
     *
     * The underlying runner's abort sentinel is `false`, and a callback in this codebase is
     * written in the Result idiom and signals failure by returning a failure {@see Result}, which
     * is a truthy object. Treating that as a commit made every early return of a failure inside
     * a callback commit the partial writes that preceded it, defeating the atomicity the
     * transaction was opened for. A failure Result aborts, so the transaction rolls back and that
     * same Result, carrying its real message, is handed back to the caller.
     *
     * @template T
     * @param callable():T $operation
     * @return T|null
     */
    public function run(callable $operation): mixed
    {
        /** @var T|null $failure The callback's own failure, routed around the sentinel. */
        $failure = null;
        $result = $this->sqliteTransactionRunner->runImmediate(
            function () use ($operation, &$failure) {
                $value = $operation();
                if ($value instanceof Result && $value->isFailure()) {
                    $failure = $value; // Surfaced to the caller after the rollback.
                    return false;      // The abort sentinel, so it rolls back and does not retry.
                }

                return $value;
            },
            'MediaRepository write transaction',
        );
        if ($failure !== null) {
            return $failure;
        }
        if ($result === false) {
            $this->logger->error('Write transaction failed: '
                . SqliteBusyRetry::formatUserError(
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                    $this->mainDatabase->getDatabasePath(),
                    'write transaction',
                ), LogCategory::forClass(self::class));
            return null;
        }

        return $result;
    }

}
