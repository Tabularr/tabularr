<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Read-through cache for the media table's totals: the folder view's
 * FolderGroupQueryBuilder::buildGroupCountQuery() results (total file and directory counts),
 * and the flat view's file count, which
 * {@see \App\Web\Repositories\MediaTableRepository::countRows()} stores with no directories.
 *
 * It holds counts for the states {@see \App\Web\Models\MediaQueryState::isPersistable()}
 * accepts, whose WHERE reads files, paths, libraries and the identity chain alone, under the
 * stamp below. A filter, an additional files mode, a search or a task result reads mediainfo,
 * Servarr, Plex, release, title or job data, and those counts live in
 * {@see \App\Web\Query\TransientCountMemo}. One of them that the memo keeps on change counts is
 * stored here as well, under the stamp {@see \App\Web\Query\TransientCountMemo::sharedStamp()}
 * makes of those counts rather than under this one, so every worker finds it. The two stamps
 * never meet, because a filtered state's key is never a persistable state's key.
 *
 * Each row carries the {@see stamp()} read before the count ran. The schema's triggers advance
 * a library's generation in the same transaction as any change to an existing file or link
 * that can change which of its files a count includes, see
 * {@see \App\Core\Database\Schema\CurrentSchema::libraryFileGenerationStatements()}, and a new
 * file raises the `media_files` sequence in its own insert. A row whose stamp no longer
 * matches is ignored and overwritten by the next count. A writer therefore needs no
 * invalidation call, and an interrupted run or a write from outside the app cannot leave a
 * stale count behind. A count that raced a write carries the stamp from before the write, so
 * it is never served.
 *
 * Backed by the `cache_folder_counts` table in the main library database (its DDL
 * is owned by {@see \App\Core\Database\Schema\CacheSchema}), not an in-memory per-worker
 * store. An in-memory cache keyed by the filter, library and path combination grows one
 * entry per distinct combination for the lifetime of every FrankenPHP worker process, with
 * no eviction. A disk-backed table with an indexed PRIMARY KEY lookup costs the same
 * sub-millisecond read however many distinct combinations accumulate, and costs no
 * per-worker memory. Living in the main database rather than a separate attached cache.db
 * also means a backup or restore of the main DB carries these cached counts atomically
 * with the generations they were stamped with. A filtered view and a search each store a row of
 * their own, so the table keeps only the {@see SettingsRegistry::CACHED_COUNT_ROWS} rows stored
 * last, and a view whose row gave way is counted again the next time it is opened.
 */
class FolderGroupCountCacheRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase     $mainDatabase,
        private readonly LoggerInterface     $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly int $keptRows = SettingsRegistry::CACHED_COUNT_ROWS,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger);
    }

    /**
     * The stamp a count over $libraryIds is stored and found under: the sum of those
     * libraries' generations, or of every generation when the list is empty, plus the
     * `media_files` AUTOINCREMENT sequence. A change to a file raises a generation and a new
     * file raises the sequence, and neither ever falls, so a matching stamp means no counted
     * write landed since. A new file in any library therefore retires every stored count.
     *
     * @param int[] $libraryIds {@see \App\Web\Models\MediaQueryState::scopeLibraryIds()}
     * @return Result<int>
     */
    public function stamp(array $libraryIds): Result
    {
        $newestFile = "COALESCE((SELECT seq FROM sqlite_sequence WHERE name = 'media_files'), 0)";
        if ($libraryIds === []) {
            return $this->sqliteStatementRunner->fetchScalarInt(
                'SELECT COALESCE(SUM(generation), 0) + ' . $newestFile . ' FROM library_file_generations',
                [],
                'stamp',
                LogCategory::forClass(self::class),
            );
        }

        $in = SqlFragment::placeholders(array_values(array_unique($libraryIds)), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COALESCE(SUM(generation), 0) + ' . $newestFile . ' FROM library_file_generations WHERE library_id IN (' . $in->sql . ')',
            $in->bindings,
            'stamp',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @return Result<array{total_files: int, total_dirs: int}|null> Null means there is no
     *     entry stamped $stamp, so compute live.
     */
    public function find(string $cacheKey, int $stamp): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT total_files, total_dirs FROM cache_folder_counts WHERE cache_key = :cache_key AND stamp = :stamp',
            [
                ':cache_key'  => [$cacheKey, SQLITE3_TEXT],
                ':stamp'     => [$stamp, SQLITE3_INTEGER],
            ],
            'find',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        $row = $result->getValue();
        if ($row === null) {
            /** @var Result<array{total_files: int, total_dirs: int}|null> */
            return Result::success('No cache entry.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<array{total_files: int, total_dirs: int}|null> */
        return Result::successWithArray([
            'total_files' => RowCast::int($row['total_files'] ?? null),
            'total_dirs'  => RowCast::int($row['total_dirs'] ?? null),
        ], 'Cache hit.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a count of `$cacheKey` is stored under any stamp, current or not, which says a page
     * counted that view since its row was last trimmed away.
     *
     * @return Result<bool>
     */
    public function isKept(string $cacheKey): Result
    {
        $result = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 FROM cache_folder_counts WHERE cache_key = :cache_key',
            [':cache_key' => [$cacheKey, SQLITE3_TEXT]],
            'is kept',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithBool($result->getValue() !== null, 'Kept count looked up.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stores a count under the stamp {@see stamp()} returned before the count ran, and removes the
     * rows stored before the newest {@see $keptRows}. A row stored again replaces the old one, so
     * it takes a new rowid and counts as stored last, and the rows stored first are those with the
     * lowest rowids.
     *
     * @return Result<null>
     */
    public function store(string $cacheKey, int $stamp, int $totalFiles, int $totalDirs): Result
    {
        $result = $this->sqliteStatementRunner->execute(
            'INSERT OR REPLACE INTO cache_folder_counts (cache_key, total_files, total_dirs, stamp, computed_at)
             VALUES (:cache_key, :total_files, :total_dirs, :stamp, CURRENT_TIMESTAMP)',
            [
                ':cache_key'   => [$cacheKey, SQLITE3_TEXT],
                ':total_files' => [$totalFiles, SQLITE3_INTEGER],
                ':total_dirs'  => [$totalDirs, SQLITE3_INTEGER],
                ':stamp'       => [$stamp, SQLITE3_INTEGER],
            ],
            'store',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }
        $trimmed = $this->sqliteStatementRunner->execute(
            'DELETE FROM cache_folder_counts WHERE rowid <= (SELECT rowid FROM cache_folder_counts ORDER BY rowid DESC LIMIT 1 OFFSET :kept)',
            [':kept' => [$this->keptRows, SQLITE3_INTEGER]],
            'trim',
            LogCategory::forClass(self::class),
        );
        if ($trimmed->isFailure()) {
            return $trimmed;
        }

        /** @var Result<null> */
        return Result::success('Stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes every stored count, so the next load of each view counts live. The table
     * benchmark uses it to measure the computed path. No writer needs it.
     *
     * @return Result<int> Number of rows deleted.
     */
    public function clear(): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM cache_folder_counts',
            [],
            'clear',
            LogCategory::forClass(self::class),
        );
    }
}
