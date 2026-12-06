<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * What the last scan could not open, which is the record the Settings Status page reads.
 *
 * It is a record rather than a probe. Statting the paths when the page renders is the wrong
 * implementation, because these paths are library roots: SMB and NFS mounts, external disks, a
 * share whose server is off. `stat()` on a dead NFS mount does not answer false, it answers
 * eventually, and a health check runs on the request path behind the topbar badge on every page.
 * The scan is the one part of the app allowed to take as long as the filesystem does, so the scan
 * writes down what it found and the page reads a row.
 *
 * That also gets the semantics right. A share unplugged for ten minutes is not a fault to
 * announce at page load. It is a fault the next scan either confirms or clears, which is what
 * {@see recordScanResult()} does.
 *
 * A scan replaces the rows for the scope it walked and leaves every other row alone. Replacing
 * the whole table each run is wrong on any install with more than one library, because the
 * watcher enqueues a path-scoped scan for a single touched folder every time a file lands, in
 * {@see \App\Library\Watch\WatchDuty}, and such a run has no opinion about the shares it
 * did not visit. Clearing them would make the warning flicker off on the first unrelated file
 * copy.
 *
 * Rows live in `runtime.db` under the placement rule on
 * {@see \App\Core\Database\RuntimeDatabase}, because the app produces them, losing them costs
 * nothing since the next scan writes them again, and they have no business in a backup.
 */
class UnreadableScanPathRepository
{
    /**
     * A ceiling on stored rows, per scan.
     *
     * One share with the wrong group can contribute a directory per folder beneath it, which is
     * thousands on a real library, and none of them tell the user anything the first ten did not.
     * The count reported to the user is the true one, and only the list is capped.
     */
    private const int MAX_STORED_PATHS = 50;

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records one scan's verdict, that within `$scopeRoots` these `$unreadable` directories and
     * no others could not be opened.
     *
     * It is idempotent and self-clearing. A path that is unreadable again keeps its
     * `first_seen_at`, so the row can say how long that has been true, and a path that has become
     * readable is deleted, which is how the Status row clears itself on the next successful scan
     * rather than needing to be dismissed.
     *
     * @param list<string> $scopeRoots  Directories this run actually walked. Rows under
     *        them are this run's to rewrite; rows elsewhere belong to a scan that is not
     *        this one and are left exactly as they are.
     * @param list<string> $unreadable  Directories the walk could not open.
     * @return Result<null>
     */
    public function recordScanResult(array $scopeRoots, array $unreadable): Result
    {
        if ($scopeRoots === []) {
            // A run with no roots walked nothing, so it has learned nothing about readability
            // and must not clear a record it did not re-test.
            return Result::success(
                'No walked scope: the unreadable-path record was left alone.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $keep = [];
        foreach (array_slice($unreadable, 0, self::MAX_STORED_PATHS) as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized !== '') {
                $keep[$normalized] = true;
            }
        }

        $existingResult = $this->listPaths();
        if ($existingResult->isFailure()) {
            return Result::databaseFailure(
                'Could not read the unreadable-path record: ' . $existingResult->getMessage(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $roots = [];
        foreach ($scopeRoots as $root) {
            $normalizedRoot = PathNormalizer::normalize($root);
            if ($normalizedRoot !== '') {
                $roots[] = $normalizedRoot;
            }
        }

        // Delete first and then insert, because a stored path inside this run's scope that the
        // run did not report is a path that opened this time.
        foreach (array_keys($existingResult->getValue()) as $storedPath) {
            if (isset($keep[$storedPath]) || !self::isWithinScope($storedPath, $roots)) {
                continue;
            }
            $deleteResult = $this->delete($storedPath);
            if ($deleteResult->isFailure()) {
                return $deleteResult;
            }
        }

        $now = DbClock::now();
        foreach (array_keys($keep) as $path) {
            $upsertResult = $this->upsert($path, $now);
            if ($upsertResult->isFailure()) {
                return $upsertResult;
            }
        }

        return Result::success(
            sprintf(
                'Unreadable-path record updated: %s within %s.',
                CountFormatter::withNoun(count($keep), 'path', 'paths'),
                CountFormatter::withNoun(count($roots), 'walked root', 'walked roots'),
            ),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every recorded path, newest first-seen last, as `path => first_seen_at`.
     *
     * It returns the whole table by design, because it holds a handful of rows on a healthy
     * install and nothing on most, so the health check does one read and no per-path lookup.
     *
     * @return Result<array<string, string>>
     */
    public function listPaths(): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT path, first_seen_at FROM "runtime"."scan_unreadable_paths" ORDER BY first_seen_at, path',
            [],
            'listPaths',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $paths = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? null);
            if ($path === '') {
                continue;
            }
            $paths[$path] = RowCast::string($row['first_seen_at'] ?? null);
        }

        return Result::successWithArray(
            $paths,
            'Unreadable scan paths loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether `$path` sits under one of the roots this run walked.
     *
     * A root is its own descendant here, because a library root the scan could not open at all
     * makes the unreadable path and the walked root the same string.
     *
     * @param list<string> $roots
     */
    private static function isWithinScope(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($path === $root || str_starts_with($path, rtrim($root, '/') . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @return Result<null> */
    private function upsert(string $path, string $now): Result
    {
        // first_seen_at survives the conflict, because this is the same fault continuing rather
        // than a new one, and how long it has been true is the useful half of it.
        $stmt = $this->db->prepare(
            'INSERT INTO "runtime"."scan_unreadable_paths" (path, first_seen_at, last_seen_at)
             VALUES (:path, :now, :now)
             ON CONFLICT(path) DO UPDATE SET last_seen_at = excluded.last_seen_at',
        );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Failed to prepare the unreadable-path write.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'UnreadableScanPathRepository upsert') === false) {
            return Result::databaseFailure(
                'Failed to store an unreadable scan path.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Unreadable scan path stored.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private function delete(string $path): Result
    {
        $stmt = $this->db->prepare(
            'DELETE FROM "runtime"."scan_unreadable_paths" WHERE path = :path',
        );
        if ($stmt === false) {
            return Result::databaseFailure(
                'Failed to prepare the unreadable-path delete.',
            )->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);

        if ($this->sqliteStatementRunner->executeWrite($stmt, 'UnreadableScanPathRepository delete') === false) {
            return Result::databaseFailure(
                'Failed to clear an unreadable scan path.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->debug('Cleared unreadable scan path: ' . LogText::path($path), LogCategory::forClass(self::class));

        return Result::success('Unreadable scan path cleared.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
