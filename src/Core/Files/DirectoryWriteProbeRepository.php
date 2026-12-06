<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use Override;

/**
 * What the last write probe found out about each directory, which is the record the health
 * checks and the by-name refusals read.
 *
 * It is a record rather than a probe on demand, for the reason
 * {@see \App\Library\Scanner\UnreadableScanPathRepository} states about unreadable
 * paths. A health check runs on the request path behind the topbar badge and a refusal runs
 * when a user presses Play, and neither may write a file into a directory that might be a
 * mount which answers late. The boot probed the app's own directories and the scan probes a
 * library root, both of which are allowed to take as long as the filesystem does, and
 * everything downstream reads a row.
 *
 * Rows live in `runtime.db` under the placement rule on
 * {@see \App\Core\Database\RuntimeDatabase}: the app produced them about this machine, the
 * next probe writes them again, and they have no business in a backup.
 *
 * A path with no row has never been probed, and {@see all()} does not return it. Never
 * probed means allowed everywhere that reads this, because blocking a feature on a directory
 * nobody has measured would make a fresh install refuse work it can do, and a write that
 * fails anyway fails with the filesystem's own message.
 */
class DirectoryWriteProbeRepository implements DirectoryWriteAccess
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase                  $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler   $resultHandler,
        private readonly VersionedCache  $cache,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger);
    }

    /**
     * Stores what one probe saw, replacing whatever the last one saw about the same path.
     *
     * There is no history. The question a reader asks is whether the directory is writable
     * now, and a row per attempt would grow without bound on an install that boots often
     * while answering the same thing every time.
     *
     * A probe that saw what the row already says writes nothing and leaves the cache alone,
     * so `probed_at` is when the directory started answering that way. A root that stays
     * missing is asked about every minute, and a commit per answer would drop every TEMP set
     * a web worker keeps on its connection.
     *
     * With `$unlessBusy`, which a web worker's start passes, the write waits at most
     * {@see SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS} for runtime.db's write lock and is
     * left out after it, because the next start probes the folders again, and a start that waited
     * out the whole busy timeout for each folder kept the worker from every page for minutes
     * while another process held runtime.db.
     *
     * @return Result<null>
     */
    public function record(string $path, WriteProbeKind $kind, WriteProbeResult $result, bool $unlessBusy = false): Result
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return Result::invalidArgumentFailure(
                'A write probe cannot be recorded against an empty path.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."directory_write_probes"
                 (path, kind, status, detail, probed_at, probed_by)
             VALUES (:path, :kind, :status, :detail, :now, :by)
             ON CONFLICT(path) DO UPDATE SET
                 kind      = excluded.kind,
                 status    = excluded.status,
                 detail    = excluded.detail,
                 probed_at = excluded.probed_at,
                 probed_by = excluded.probed_by
             WHERE kind IS NOT excluded.kind
                OR status IS NOT excluded.status
                OR detail IS NOT excluded.detail',
        );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Failed to prepare the write-probe record.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $normalized, SQLITE3_TEXT);
        $stmt->bindValue(':kind', $kind->value, SQLITE3_TEXT);
        $stmt->bindValue(':status', $result->status->value, SQLITE3_TEXT);
        $stmt->bindValue(':detail', $result->detail, SQLITE3_TEXT);
        $stmt->bindValue(':now', DbClock::now(), SQLITE3_TEXT);
        $stmt->bindValue(':by', $this->config->getScriptName(), SQLITE3_TEXT);

        $changed = null;
        $write = function () use ($stmt, &$changed): bool {
            if ($this->sqliteStatementRunner->executeWrite($stmt, 'DirectoryWriteProbeRepository record') === false) {
                return false;
            }
            $changed = $this->db->changes();

            return true;
        };
        $written = $unlessBusy
            ? $this->transactions->runImmediateOnUnlessBusy('runtime', 'directory_write_probes', $write, 'record a write probe', SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS)
            : $write();
        // A write that never ran was left out while another connection held runtime.db, and
        // any other reason it could not begin is logged as an error by the transaction runner.
        if ($written !== true && $unlessBusy && $changed === null) {
            return Result::noOp('The write probe for ' . $normalized . ' was not stored, because another connection is writing runtime.db, so the next start stores it.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($written !== true) {
            return Result::databaseFailure(
                'Failed to store a write probe for ' . $normalized,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($changed === 0) {
            return Result::success('Write probe unchanged.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $this->invalidate();

        return Result::success('Write probe stored.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every recorded probe, keyed on the normalized path.
     *
     * It returns the whole table by design. An install has a handful of app directories and
     * a handful of library roots, so a check does one read and no per-path lookup, which is
     * what keeps the per-item question in a batch loop a lookup in an array.
     *
     * The read goes through {@see VersionedCache}, because
     * {@see \App\Library\Access\LibraryWriteAccess} asks it once per item of a batch and
     * a thousand-file run would otherwise be a thousand queries for a table that changes at
     * boot and at the end of a scan. A failure is not stored, so a transient read error is
     * not pinned as the answer.
     *
     * @return Result<array<string, DirectoryWriteProbeRecord>>
     */
    public function all(): Result
    {
        return $this->cache->get(
            CacheNamespace::DIRECTORY_WRITE_PROBES,
            'all',
            fn(): Result => $this->loadAll(),
            static fn(Result $result): bool => $result->isSuccess(),
        );
    }

    /**
     * Reads every row, which is what {@see all()} caches.
     *
     * @return Result<array<string, DirectoryWriteProbeRecord>>
     */
    private function loadAll(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT path, kind, status, detail, probed_at, probed_by
               FROM "runtime"."directory_write_probes"
              ORDER BY path',
            [],
            'all',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $records = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? null);
            if ($path === '') {
                continue;
            }

            // A value this app does not recognize is skipped rather than guessed at. It can
            // only come from a newer version writing the same table, and a downgrade
            // reporting an unknown status as a fault would invent one.
            $kind = WriteProbeKind::tryFrom(RowCast::string($row['kind'] ?? null));
            $status = WriteProbeStatus::tryFrom(RowCast::string($row['status'] ?? null));
            if ($kind === null || $status === null) {
                continue;
            }

            $records[$path] = new DirectoryWriteProbeRecord(
                path    : $path,
                kind    : $kind,
                status  : $status,
                detail  : RowCast::string($row['detail'] ?? null),
                probedAt: RowCast::string($row['probed_at'] ?? null),
                probedBy: RowCast::string($row['probed_by'] ?? null),
            );
        }

        return Result::successWithArray(
            $records,
            'Write probes loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The recorded reason this directory cannot be written, or null when it can be.
     *
     * This is the question the by-name refusals ask, and it answers null in every case that
     * is not a measured refusal: a directory that probed writable, one nothing has probed,
     * one whose probe was skipped, and one whose record could not be read at all. Failing
     * open is deliberate. A feature stopped because a record was missing would be a fault
     * invented by the bookkeeping, and a write into a directory that really is unwritable
     * fails on its own with the filesystem's message.
     *
     * The answer is the operating system's own reason, so a caller can put it in the
     * sentence it shows rather than saying only that something is wrong. It is an empty
     * string when the probe recorded no reason, which is still a refusal.
     */
    #[Override]
    public function notWritableDetail(string $path): ?string
    {
        $recordsResult = $this->all()->log($this->resultHandler, __METHOD__);
        if ($recordsResult->isFailure()) {
            return null;
        }

        $record = $recordsResult->getValue()[PathNormalizer::normalize($path)] ?? null;
        if ($record === null || $record->status !== WriteProbeStatus::NotWritable) {
            return null;
        }

        return $record->detail;
    }

    /**
     * Drops the row for a path that is no longer the app's business, which is a library the
     * user removed from the configuration or marked read only.
     *
     * A user who chose read only has nothing to fix, so the row goes rather than staying to
     * report a fault about a directory nobody intends to write.
     *
     * @return Result<null>
     */
    public function forget(string $path): Result
    {
        $normalized = PathNormalizer::normalize($path);
        if ($normalized === '') {
            return Result::success('No path to forget.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $stmt = $this->db->prepare(
            'DELETE FROM "runtime"."directory_write_probes" WHERE path = :path',
        );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Failed to prepare the write-probe delete.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $normalized, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'DirectoryWriteProbeRepository forget') === false) {
            return Result::databaseFailure(
                'Failed to clear the write probe for ' . $normalized,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->db->changes() === 0) {
            return Result::success('No write probe to clear.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $this->invalidate();
        $this->logger->debug('Cleared the write probe for ' . $normalized, LogCategory::forClass(self::class));

        return Result::success('Write probe cleared.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Drops the cached table after a write, so every worker re-reads it.
     *
     * A failed bump is logged and nothing else. The row is already stored, and refusing the
     * write because the cache could not be told would turn a bookkeeping fault into a lost
     * measurement. The stale window closes at the next successful bump.
     */
    private function invalidate(): void
    {
        $this->cache->bump(CacheNamespace::DIRECTORY_WRITE_PROBES)
            ->log($this->resultHandler, __METHOD__);
    }
}
