<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\PurgeWorkTables;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Libraries\LibraryPathAffinitySql;
use App\Library\Libraries\LibraryRepository;

/**
 * Removes media_files rows in bulk: duplicate live rows at one path, the soft-delete under a
 * removed library path, and the purge's collection and hard delete.
 *
 * A soft-delete keeps `media_item_id`, so a returning file reconnects to its identity. Only
 * {@see \App\Library\Cleanup\LibraryDataPurger} runs the hard delete. See
 * `docs/MEDIA_IDENTITY.md`.
 */
class MediaFileRemovalRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteTransactionRunner $transactions;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
    }

    /**
     * The reason an orphan collection came back empty on an install with no library path.
     *
     * There is one spelling, because the purge dialog states it before the run and the run's own
     * outcome states it after, and two wordings of one refusal read as two refusals.
     */
    public const string NO_ORPHAN_SCOPE = 'No library paths are configured, so no file can be identified as orphaned.';

    /**
     * When several live rows exist for the same absolute file_path, it keeps the best candidate,
     * preferring an episodic link, and soft-deletes the rest.
     *
     * @return Result<array{count: int, purged_ids: list<int>}>
     */
    public function dedupeLiveRowsForPath(string $path, string $now): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT mf.id
             FROM media_files mf
             LEFT JOIN media_items mi ON mi.id = mf.media_item_id
             WHERE mf.deleted_at IS NULL
               AND mf.file_path = :file_path
             ORDER BY CASE WHEN EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id) THEN 0 ELSE 1 END,
                      mf.id DESC',
            [':file_path' => [$path, SQLITE3_TEXT]],
            'dedupeLiveRowsForPath keep-select',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::successWithArray(['count' => 0, 'purged_ids' => []]);
        }
        $keepRow = $fetchResult->getValue();
        if ($keepRow === null) {
            return Result::successWithArray(['count' => 0, 'purged_ids' => []]);
        }

        $keepId = RowCast::int($keepRow['id'] ?? 0);
        if ($keepId < 1) {
            return Result::successWithArray(['count' => 0, 'purged_ids' => []]);
        }

        // Capture the ids that are about to be soft-deleted.
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id FROM media_files
              WHERE deleted_at IS NULL
                AND file_path = :file_path
                AND id != :keep_id',
            [':file_path' => [$path, SQLITE3_TEXT], ':keep_id' => [$keepId, SQLITE3_INTEGER]],
            'dedupeLiveRowsForPath capture-purged',
            LogCategory::forClass(self::class),
        );
        $purgedIds = [];
        if ($fetchResult->isSuccess()) {
            foreach ($fetchResult->getValue() as $row) {
                $purgedIds[] = RowCast::int($row['id'] ?? 0);
            }
        }

        $dedupeStmt = $this->db->prepare(
            'UPDATE media_files
             SET deleted_at = :deleted_at,
                 deleted_reason = :deleted_reason
             WHERE deleted_at IS NULL
               AND file_path = :file_path
               AND id != :keep_id',
        );
        if ($dedupeStmt === false) {
            $this->logger->error('dedupeLiveRowsForPath dedupeStmt prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
            return Result::databaseFailure('dedupeLiveRowsForPath prepare failed: ' . $this->db->lastErrorMsg());
        }

        $dedupeStmt->bindValue(':deleted_at', $now, SQLITE3_TEXT);
        $dedupeStmt->bindValue(':deleted_reason', 'duplicate_live_path', SQLITE3_TEXT);
        $dedupeStmt->bindValue(':file_path', $path, SQLITE3_TEXT);
        $dedupeStmt->bindValue(':keep_id', $keepId, SQLITE3_INTEGER);
        $write = $this->sqliteStatementRunner->executePreparedWrite($dedupeStmt, 'dedupeLiveRowsForPath', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }

        // The line names every file id, because the removed ones are the path's earlier files,
        // and a replace that landed while a scan was reading the folder is the usual cause.
        $updated = $this->db->changes();
        if ($updated > 0) {
            $this->logger->warning(sprintf(
                '%s held one path, %s. File ID %d stays and %s %s removed.',
                CountFormatter::withNoun($updated + 1, 'live row', 'live rows'),
                LogText::path($path),
                $keepId,
                CountFormatter::noun(count($purgedIds), 'file ID', 'file IDs'),
                implode(', ', $purgedIds),
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['count' => $updated, 'purged_ids' => $purgedIds]);
    }

    /**
     * Deduplicates live file_path rows in one pass over the current scan scope. The scope is
     * explicit directories and files, and when both are empty the full live dataset is
     * considered.
     *
     * @param string[] $directories
     * @param string[] $files
     * @return Result<array{count: int, purged_ids: list<int>}>
     */
    public function dedupeDuplicateLivePathsInScope(array $directories, array $files, string $now): Result
    {
        return $this->transactions->runSavepoint(function () use ($directories, $files, $now): Result {
            // The scope is made comparable and never re-resolved.
            // {@see \App\Library\Scanner\ScanScopeResolver} has already resolved and spelled
            // it, and it is the one authority for how a scan spells a path, and everything below
            // matches it against stored `file_path` values, which are normalized. The only work left
            // is the normalize.
            //
            // Sending it back through realpath() undoes both halves of that. It re-cases the scope on
            // Windows, where stored rows carry the configured casing and PathScopeCondition's ranges
            // are case-sensitive by construction, so on an install whose casing differs, such as any
            // VirtualBox share, this scopes to zero rows and the dedupe does nothing. It also drops
            // any entry not on disk, which for a scope whose share is offline empties the list, and
            // an empty list here means the unscoped whole-library form below rather than no scope.
            //
            // An empty entry is still dropped, because normalize('') is '' and prefixRange('') is
            // ['/', '0'], a scope entry that means most of the library.
            $normalizedDirs = [];
            foreach ($directories as $dir) {
                $normalized = PathNormalizer::normalize($dir);
                if ($normalized !== '') {
                    $normalizedDirs[] = $normalized;
                }
            }

            $normalizedFiles = [];
            foreach ($files as $file) {
                $normalized = PathNormalizer::normalize($file);
                if ($normalized !== '') {
                    $normalizedFiles[] = $normalized;
                }
            }

            // One statement per scope chunk, plus the unscoped whole-library form when the scan
            // named no directories or files. A scope built as one `replace(file_path,'\','/') LIKE …`
            // per entry is function-wrapped and LIKE-spelled, so it scans every live row, taking
            // 267 ms at the start of every scoped scan, and being unchunked a scope of more than
            // about 998 entries cannot prepare, which skips the dedupe with no symptom.
            //
            // Alone among the path-scoped statements, this one joins the scope in rather than
            // filtering with an OR list, because it is the only one that groups by the scoped column.
            // `GROUP BY file_path` lets SQLite retire the temp B-tree by walking
            // idx_media_files_path_range in order, and it prefers that to the multi-index OR seek, so
            // past about 6 scope entries the scope stops being a lookup and becomes a filter over all
            // live rows, costing rows times OR branches: 3803 ms per 200-entry chunk on a large
            // library, which is about 24 minutes across the directories of a full
            // scan. Driving from the scope seeks once per entry, at 18 ms per chunk. See
            // PathScopeCondition::valueRowChunks() for the measured table.
            //
            // It counts DISTINCT mf.id rather than rows, because chunk rows are OR branches of one
            // predicate, so a file under two nested scopes joins twice and a plain count would report
            // every such single-copy file as a duplicate, and this feeds a soft-delete.
            //
            // The CROSS JOIN is insurance rather than the fix. The CTE materializes as a co-routine,
            // which already drives from the scope side, and a plain join measured the same 18 ms. It
            // pins the order so a future planner that chooses to materialize the CTE cannot invert
            // it.
            $scopeChunks = PathScopeCondition::valueRowChunks($normalizedDirs, $normalizedFiles);
            $statements = [];
            if ($scopeChunks === []) {
                $statements[] = ['SELECT file_path FROM media_files WHERE deleted_at IS NULL'
                    . ' GROUP BY file_path HAVING COUNT(*) > 1', []];
            }
            foreach ($scopeChunks as $scope) {
                $statements[] = ['WITH ' . PathScopeCondition::SCOPE_CTE . '(lo, hi, eq) AS (VALUES ' . $scope->sql . ')'
                    . ' SELECT mf.file_path FROM ' . PathScopeCondition::SCOPE_CTE
                    . ' CROSS JOIN media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
                    . ' WHERE mf.deleted_at IS NULL AND ' . PathScopeCondition::matchesScopeRow('mf.file_path')
                    . ' GROUP BY mf.file_path HAVING COUNT(DISTINCT mf.id) > 1', $scope->bindings];
            }

            // It is path-keyed, because chunks are OR branches of one predicate and a path under two
            // nested scopes comes back from more than one of them.
            $seen = [];
            foreach ($statements as [$sql, $bindings]) {
                /* sql-identifier: each statement above is a literal over a PathScopeCondition fragment */
                $fetchResult = $this->sqliteStatementRunner->fetchAll(
                    $sql,
                    $bindings,
                    'dedupeDuplicateLivePathsInScope',
                    LogCategory::forClass(self::class),
                );
                if ($fetchResult->isFailure()) {
                    return Result::successWithArray(['count' => 0, 'purged_ids' => []]);
                }

                foreach ($fetchResult->getValue() as $row) {
                    /** @var array{file_path: string} $row */
                    $path = RowCast::string($row['file_path'] ?? '');
                    if ($path !== '') {
                        $seen[$path] = true;
                    }
                }
            }

            $paths = array_keys($seen);
            if ($paths === []) {
                return Result::successWithArray(['count' => 0, 'purged_ids' => []]);
            }

            $totalPurgedIds = [];
            $totalDeduped = 0;
            foreach ($paths as $path) {
                $result = $this->dedupeLiveRowsForPath($path, $now);
                if ($result->isFailure()) {
                    return $result;
                }
                $data = $result->getValue();
                $totalDeduped += $data['count'];
                array_push($totalPurgedIds, ...$data['purged_ids']);
            }

            // Each path has its own warning above, so the total is a verbose line.
            if ($totalDeduped > 0) {
                $this->logger->verbose(sprintf(
                    'Scoped duplicate live-path cleanup complete: paths=%s rows_removed=%s',
                    CountFormatter::format(count($paths)),
                    CountFormatter::format($totalDeduped),
                ), LogCategory::forClass(self::class));
            }

            return Result::successWithArray(['count' => $totalDeduped, 'purged_ids' => $totalPurgedIds]);
        }, 'dedupeDuplicateLivePathsInScope');
    }

    /**
     * Soft-deletes every live media_files row whose file_path falls under the given path, using
     * the path-matching predicate {@see LibraryRepository::recomputeMediaFileLibraryAffinity}
     * uses.
     *
     * An empty or whitespace path is refused with an invalid-argument failure, because this
     * method never acts on every row. Files under any of `$keptPaths` are left live.
     *
     * @param list<string> $keptPaths
     * @return Result<list<int>>  The ids of the soft-deleted rows.
     */
    public function softDeleteFilesUnderPath(string $path, string $now, string $reason, array $keptPaths = []): Result
    {
        if (PathNormalizer::isBlank($path)) {
            return Result::invalidArgumentFailure(
                'softDeleteFilesUnderPath requires a non-empty path.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $normalized = PathNormalizer::toUnix($path);
        $allocator = new SqlPlaceholderAllocator();
        $removed = PathScopeCondition::directoryFragment($normalized, $allocator);
        if ($removed === null) {
            return Result::invalidArgumentFailure(
                'softDeleteFilesUnderPath requires a non-empty path.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $scopeSql = $removed->sql;
        $scopeBindings = $removed->bindings;
        foreach ($keptPaths as $keptPath) {
            $kept = PathScopeCondition::directoryFragment($keptPath, $allocator);
            if ($kept !== null) {
                $scopeSql .= ' AND NOT ' . $kept->sql;
                $scopeBindings += $kept->bindings;
            }
        }
        $scope = new SqlFragment($scopeSql, $scopeBindings);

        // The candidate ids are selected before the UPDATE. The hint is safe and needed,
        // because the guard above makes $scope non-null, so this statement always carries a path
        // range for the forced index to seek. See PathScopeCondition::LIVE_SCOPE_INDEX_HINT.
        $selectSql = 'SELECT /* bulk-read-allow: one id per file under the path a library removal takes away, which the removal marks */ id FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE deleted_at IS NULL AND (' . $scope->sql . ')';

        /* sql-identifier: the index hint is a class constant and the scope is a PathScopeCondition fragment */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            $selectSql,
            $scope->bindings,
            'softDeleteFilesUnderPath select',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage());
        }

        $ids = [];
        foreach ($fetchResult->getValue() as $row) {
            $ids[] = RowCast::int($row['id'] ?? 0);
        }

        if ($ids === []) {
            $this->logger->debug('softDeleteFilesUnderPath: no live files under path "' . $normalized . '".', LogCategory::forClass(self::class));

            return Result::successWithArray($ids);
        }

        // Soft-delete the identified rows. INDEXED BY is legal on an UPDATE's
        // qualified-table-name, and the same planner failure applies, because without it the
        // writer walks every live row.
        $updateSql = 'UPDATE media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' SET deleted_at = :now, deleted_reason = :reason'
            . ' WHERE deleted_at IS NULL AND (' . $scope->sql . ')';

        /* sql-identifier: the index hint is a class constant and the scope is a PathScopeCondition fragment */
        $updateStmt = $this->db->prepare($updateSql);
        if ($updateStmt === false) {
            return Result::databaseFailure(sprintf(
                'softDeleteFilesUnderPath update prepare failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $updateStmt->bindValue(':now', $now, SQLITE3_TEXT);
        $updateStmt->bindValue(':reason', $reason, SQLITE3_TEXT);
        foreach ($scope->bindings as $name => [$value, $type]) {
            $updateStmt->bindValue($name, $value, $type);
        }
        $write = $this->sqliteStatementRunner->executePreparedWrite($updateStmt, 'softDeleteFilesUnderPath', LogCategory::forClass(self::class));
        if ($write->isFailure()) {
            return $write;
        }

        $updated = $this->db->changes();
        $this->logger->debug(sprintf(
            'softDeleteFilesUnderPath: soft-deleted %s under "%s" (reason=%s).',
            CountFormatter::withNoun($updated, 'file', 'files'),
            $normalized,
            $reason,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray($ids);
    }

    /**
     * The configured paths of libraries and work folders that lie strictly inside `$path`, as
     * they are stored.
     *
     * Two libraries may name folders one inside the other, such as `/Series` and
     * `/Series/Anime`, and a file under the inner one belongs to the inner library by the
     * longest-match rule of {@see LibraryPathAffinitySql}. A purge of the outer path leaves
     * these out, as removing the outer path without a purge keeps their files.
     *
     * @return Result<list<string>>
     */
    public function configuredPathsInside(string $path): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT lp.path FROM library_paths lp
              INNER JOIN libraries l ON l.id = lp.library_id
              WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL
              ORDER BY lp.path',
            [],
            'configuredPathsInside',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $inside = [];
        foreach ($fetchResult->getValue() as $row) {
            $configured = RowCast::string($row['path'] ?? '');
            if ($configured !== ''
                && PathNormalizer::isAncestorOrEqualOnDisk($path, $configured)
                && !PathNormalizer::equalsOnDisk($path, $configured)) {
                $inside[] = $configured;
            }
        }

        return Result::successWithArray($inside);
    }

    /**
     * Collects every media_files.id under the given path, live and soft-deleted rows alike.
     * Purge uses it, and purge hard-deletes regardless of the current deleted_at state.
     *
     * An empty or whitespace path is refused with an invalid-argument failure, because this
     * method never acts on every row.
     *
     * @param list<string> $keptPaths Configured paths inside $path, from
     *        {@see configuredPathsInside()}. Their rows are left out, because they answer to
     *        their own library.
     * @return Result<list<int>>
     */
    public function collectFileIdsUnderPath(string $path, array $keptPaths = []): Result
    {
        $scope = $this->underPathScope($path, $keptPaths, 'collectFileIdsUnderPath');
        if ($scope->isFailure()) {
            return $scope;
        }
        $condition = $scope->getValue();

        // There is no index hint, because this reads live and soft-deleted rows alike, so there
        // is no `deleted_at IS NULL` for the planner to prefer wrongly, and it picks
        // idx_media_files_path_range as a covering index on its own.
        //
        // It carries `/* bulk-read-allow */` because the scope can be a library root, so this can
        // be a whole library's ids. It is bounded by width rather than by row count: a packed int list is
        // about 16 bytes an entry, or about 2 MB at whole-library scale, against about 600 for a
        // row. A purge stages the same set in SQLite with {@see stageFilesUnderPath()} instead.
        /* sql-identifier: the scope is a PathScopeCondition fragment */
        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT /* bulk-read-allow */ id FROM media_files WHERE (' . $condition->sql . ')',
            $condition->bindings,
            'collectFileIdsUnderPath',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray($fetchResult->getValue());
    }

    /**
     * Adds every media_files.id under the given path to the purge's files, live and soft-deleted
     * rows alike, as {@see collectFileIdsUnderPath()} reads them, without a row reaching PHP.
     *
     * @param list<string> $keptPaths Configured paths inside $path, whose rows are left out.
     * @return Result<int> the files added
     */
    public function stageFilesUnderPath(string $path, array $keptPaths = []): Result
    {
        $scope = $this->underPathScope($path, $keptPaths, 'stageFilesUnderPath');
        if ($scope->isFailure()) {
            return $scope;
        }
        $condition = $scope->getValue();

        /* sql-identifier: the TEMP table is a class constant and the scope a PathScopeCondition fragment */
        return $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO temp.' . PurgeWorkTables::FILES . ' (id) SELECT id FROM media_files WHERE (' . $condition->sql . ')',
            $condition->bindings,
            'stageFilesUnderPath',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The condition on `media_files` that names every row under `$path` and none under a kept
     * path, refused for an empty path, because a purge never acts on every row.
     *
     * @param list<string> $keptPaths
     * @return Result<SqlFragment>
     */
    private function underPathScope(string $path, array $keptPaths, string $context): Result
    {
        $refusal = Result::invalidArgumentFailure($context . ' requires a non-empty path.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        if (PathNormalizer::isBlank($path)) {
            return $refusal;
        }

        $allocator = new SqlPlaceholderAllocator();
        $scope = PathScopeCondition::directoryFragment(PathNormalizer::toUnix($path), $allocator);
        if ($scope === null) {
            return $refusal;
        }
        foreach ($keptPaths as $keptPath) {
            $kept = PathScopeCondition::directoryFragment($keptPath, $allocator);
            if ($kept !== null) {
                $scope = new SqlFragment($scope->sql . ' AND NOT ' . $kept->sql, $scope->bindings + $kept->bindings);
            }
        }

        return Result::successWithObject($scope, '', LogLevel::Debug);
    }

    /**
     * Collects every media_files.id belonging to the given library, live and soft-deleted rows
     * alike. Purge uses it, and purge hard-deletes regardless of the current deleted_at state.
     *
     * It resolves by path affinity, through {@see LibraryPathAffinitySql}, rather than by the
     * media_files.library_id column, because that column is computed only for live rows, so a
     * soft-deleted row sitting under this library's path can carry a stale or NULL library_id.
     * Scoping by the column would skip it with no symptom. A library path purge reaches every row
     * under its path whatever its deleted_at says.
     *
     * A library id of 0 or below is refused with an invalid-argument failure.
     *
     * @return Result<list<int>>
     */
    public function collectFileIdsForLibrary(int $libraryId): Result
    {
        if ($libraryId <= 0) {
            return $this->noLibrary('collectFileIdsForLibrary');
        }

        $resolvedLibraryId = LibraryPathAffinitySql::resolvedLibraryIdSubquery('mf.file_path');
        // It carries `/* bulk-read-allow */` because every file in one library is the method's
        // purpose, and a library is 63,400 files at the top end. `library_id` is the column that
        // looks bounding and is not, with 13 distinct values, which is why
        // SettingsRegistry::ROW_IDENTIFYING_COLUMNS excludes it. It is bounded by width instead,
        // as a packed int list of about 1 MB. A purge stages the same set in SQLite with
        // {@see stageFilesForLibrary()} instead.
        /* sql-identifier: the subquery is built by LibraryPathAffinitySql from the literal column above */
        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT /* bulk-read-allow */ id FROM media_files mf WHERE {$resolvedLibraryId} = :library_id",
            [':library_id' => [$libraryId, SQLITE3_INTEGER]],
            'collectFileIdsForLibrary',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray($fetchResult->getValue());
    }

    /**
     * Adds every media_files.id belonging to the given library to the purge's files, live and
     * soft-deleted rows alike, resolved by path affinity as {@see collectFileIdsForLibrary()}
     * resolves them, without a row reaching PHP.
     *
     * It reads only the rows under the paths the library's paths lie in and between the active
     * paths, through {@see LibraryPathAffinitySql::libraryRowIdsSql()}, rather than resolving
     * every file of the database, which took 23 s of the purge of a library of 317,117 files on a
     * database of a million.
     *
     * @return Result<int> the files added
     */
    public function stageFilesForLibrary(int $libraryId): Result
    {
        if ($libraryId <= 0) {
            return $this->noLibrary('stageFilesForLibrary');
        }

        $libraryFiles = LibraryPathAffinitySql::libraryRowIdsSql('media_files', 'file_path', 'idx_media_files_path_range');
        /* sql-identifier: the TEMP table is a class constant and the read is built by LibraryPathAffinitySql from literal names */
        return $this->sqliteStatementRunner->execute(
            'INSERT OR IGNORE INTO temp.' . PurgeWorkTables::FILES . ' (id) ' . $libraryFiles,
            [':library_id' => [$libraryId, SQLITE3_INTEGER]],
            'stageFilesForLibrary',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<never> */
    private function noLibrary(string $context): Result
    {
        return Result::invalidArgumentFailure($context . ' requires a library ID > 0.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every media_files row belonging to the given titles, live and soft-deleted alike.
     *
     * The purger needs it to remove a title's rows along with the title. Soft-deleted rows are
     * included because they are the whole of what an emptied title holds, and leaving them
     * behind would point them at an item the same purge is about to delete. A tombstone is
     * history only while the title that gives it meaning is still there.
     *
     * Chunked at 500 ids, matching
     * {@see MediaIdentityPurgeRepository::getAllItemIdsForTitles()}, which is the other half of the
     * same walk.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function collectFileIdsForTitles(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([]);
        }

        $fileIds = [];
        foreach (array_chunk($titleIds, 500) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT mf.id FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE mi.media_title_id IN (' . $in->sql . ')',
                $in->bindings,
                'collectFileIdsForTitles',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return $fetchResult;
            }
            foreach ($fetchResult->getValue() as $fileId) {
                $fileIds[] = $fileId;
            }
        }

        return Result::successWithArray(array_values(array_unique($fileIds)));
    }

    /**
     * Collects every media_files.id whose file_path does not fall under any currently configured
     * library path that is not deleted, live and soft-deleted rows alike. That happens when a
     * library path is changed or removed after files were scanned, and those rows are never
     * cleaned up automatically. It mirrors the match predicate
     * {@see LibraryRepository::recomputeMediaFileLibraryAffinity()} and
     * {@see self::collectFileIdsForLibrary()} use through {@see LibraryPathAffinitySql}.
     *
     * It is conservative. A file whose path resolves to any active library, even a soft-deleted
     * file, is never touched here however old its deleted_at is, because a soft-delete tombstone
     * is history rather than consent to purge. Only a scoped, user-confirmed purge of that
     * specific library, through collectFileIdsForLibrary(), may remove it.
     *
     * An install with no configured library path collects nothing and the message says so. See
     * {@see self::orphanScopeExists()}. The returned message is empty in every other case, so a
     * caller may show it as the reason nothing was collected.
     *
     * @return Result<list<int>>
     */
    public function collectOrphanedFileIds(): Result
    {
        $scopeResult = $this->orphanScopeExists();
        if ($scopeResult->isFailure()) {
            return Result::databaseFailure($scopeResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ($scopeResult->getValue() === false) {
            return Result::successWithArray([], self::NO_ORPHAN_SCOPE, LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // It carries `/* bulk-read-allow */` because the guard above bounds it, since the config
        // that would orphan the whole table is the one this method refuses, and because it is
        // bounded by width anyway, as a packed int list of about 11 MB at library scale, with the
        // caller purging the set as one unit. In practice it returns the handful of rows no
        // active library claims.
        /* sql-identifier: LibraryPathAffinitySql builds the statement from its own literals */
        $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
            LibraryPathAffinitySql::unclaimedFilesCte()
            . ' SELECT /* bulk-read-allow */ mf.id '
            . LibraryPathAffinitySql::unclaimedFilesSource(false),
            [],
            'collectOrphanedFileIds',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        return Result::successWithArray($fetchResult->getValue());
    }

    /**
     * Adds every orphaned media_files.id to the purge's files, as {@see collectOrphanedFileIds()}
     * reads them, without a row reaching PHP.
     *
     * An install with no configured library path adds nothing, and the message says so, as the
     * collector's does.
     *
     * @return Result<int> the files added
     */
    public function stageOrphanedFiles(): Result
    {
        $scopeResult = $this->orphanScopeExists();
        if ($scopeResult->isFailure()) {
            return Result::databaseFailure($scopeResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ($scopeResult->getValue() === false) {
            return Result::successWithInt(0, self::NO_ORPHAN_SCOPE, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        /* sql-identifier: the TEMP table is a class constant and LibraryPathAffinitySql builds the rest from its own literals */
        return $this->sqliteStatementRunner->execute(
            LibraryPathAffinitySql::unclaimedFilesCte()
            . ' INSERT OR IGNORE INTO temp.' . PurgeWorkTables::FILES . ' (id) SELECT mf.id '
            . LibraryPathAffinitySql::unclaimedFilesSource(false),
            [],
            'stageOrphanedFiles',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many rows {@see collectOrphanedFileIds()} would collect, for the confirmation that
     * runs before the purge.
     *
     * It is the same predicate, counted rather than listed, so the number the user confirms is
     * the number the purge acts on.
     *
     * It returns 0 with {@see self::NO_ORPHAN_SCOPE} as its message on an install with no
     * configured library path, matching the collector rather than reporting the whole table as
     * removable.
     *
     * @return Result<int>
     */
    public function countOrphanedFiles(): Result
    {
        $scopeResult = $this->orphanScopeExists();
        if ($scopeResult->isFailure()) {
            return Result::databaseFailure($scopeResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if ($scopeResult->getValue() === false) {
            return Result::successWithInt(0, self::NO_ORPHAN_SCOPE, LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        /* sql-identifier: LibraryPathAffinitySql builds the statement from its own literals */
        $countResult = $this->sqliteStatementRunner->fetchOne(
            LibraryPathAffinitySql::unclaimedFilesCte()
            . ' SELECT COUNT(*) AS c '
            . LibraryPathAffinitySql::unclaimedFilesSource(false),
            [],
            'countOrphanedFiles',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return Result::databaseFailure($countResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $countResult->getValue();

        return Result::successWithInt(RowCast::int($row['c'] ?? 0), '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many live rows no active library path claims, counted up to $limit.
     *
     * It is the live half of {@see collectOrphanedFileIds()}, for a health check that runs on
     * every page. The cost grows with the rows it counts, so the limit bounds a page render
     * on an install where most of the library is unclaimed. An install with no library path
     * counts 0, because there is nothing to measure against.
     *
     * @return Result<int>
     */
    public function countLiveOrphanedFiles(int $limit): Result
    {
        /* sql-identifier: LibraryPathAffinitySql builds the statement from its own literals */
        $countResult = $this->sqliteStatementRunner->fetchOne(
            LibraryPathAffinitySql::unclaimedFilesCte()
            . ' SELECT COUNT(*) AS c FROM (SELECT 1 '
            . LibraryPathAffinitySql::unclaimedFilesSource(true)
            . ' LIMIT :limit)',
            [':limit' => [max(0, $limit), SQLITE3_INTEGER]],
            'countLiveOrphanedFiles',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return Result::databaseFailure($countResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $countResult->getValue();

        return Result::successWithInt(RowCast::int($row['c'] ?? 0), '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many rows of the given titles an active library path claims, live and soft-deleted.
     *
     * The orphan purge removes every row of a title with an empty `title_path`, and these are
     * the rows it removes that are not orphans. The confirmation states them apart, because
     * a live one is a file in a library that the next scan registers again.
     *
     * @param list<int> $titleIds
     * @return Result<array{live: int, deleted: int}>
     */
    public function countClaimedFilesForTitles(array $titleIds): Result
    {
        $live = 0;
        $deleted = 0;
        $resolvedLibraryId = LibraryPathAffinitySql::resolvedLibraryIdSubquery('mf.file_path');
        foreach (array_chunk($titleIds, 500) as $chunk) {
            $in = SqlFragment::placeholders(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            /* sql-identifier: the subquery is built by LibraryPathAffinitySql from a literal column, over a run of named placeholders */
            $countResult = $this->sqliteStatementRunner->fetchOne(
                'SELECT COALESCE(SUM(mf.deleted_at IS NULL), 0) AS live,
                        COALESCE(SUM(mf.deleted_at IS NOT NULL), 0) AS deleted
                   FROM media_files mf
                   JOIN media_items mi ON mi.id = mf.media_item_id
                  WHERE mi.media_title_id IN (' . $in->sql . ')
                    AND ' . $resolvedLibraryId . ' IS NOT NULL',
                $in->bindings,
                'countClaimedFilesForTitles',
                LogCategory::forClass(self::class),
            );
            if ($countResult->isFailure()) {
                return Result::databaseFailure($countResult->getMessage())->withCategory(LogCategory::forClass(self::class));
            }

            $row = $countResult->getValue();
            $live += RowCast::int($row['live'] ?? 0);
            $deleted += RowCast::int($row['deleted'] ?? 0);
        }

        return Result::successWithArray(['live' => $live, 'deleted' => $deleted]);
    }

    /**
     * Whether any active library path exists to measure orphanhood against.
     *
     * Being orphaned is defined by subtraction, because a row is orphaned when no configured
     * library path claims it. An empty `library_paths` therefore does not mean every file is
     * orphaned, it means the question has no answer, and the config mishaps that empty the table,
     * such as an import that does not know this database or a first boot against an existing
     * library, are the ones that must not be handed the whole library as a confirmable delete. A
     * read that fails is not permission either, so the failure travels to the caller rather than
     * a false.
     *
     * @return Result<bool>
     */
    private function orphanScopeExists(): Result
    {
        /* sql-identifier: LibraryPathAffinitySql builds the statement from its own literals */
        $countResult = $this->sqliteStatementRunner->fetchOne(
            LibraryPathAffinitySql::activePathCountSql(),
            [],
            'orphanScopeExists',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return Result::databaseFailure($countResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $countResult->getValue();

        return Result::successWithBool(RowCast::int($row['c'] ?? 0) > 0, '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes onto each file's trash entry what the file row and its events say now, because a
     * purge is about to delete them and the entry stays so its copy stays listed. It runs before
     * the purge deletes the events, which name the task.
     *
     * @param int[] $mediaFileIds
     * @return Result<int> Rows-affected count.
     */
    public function carryTrashRecordFacts(array $mediaFileIds): Result
    {
        $total = 0;
        foreach (array_chunk($mediaFileIds, 500) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            /* sql-identifier: the fragments are literal subqueries and the IN list is bound */
            $updated = $this->sqliteStatementRunner->execute(
                'UPDATE media_file_trash_entries
                    SET source_path    = mf.file_path,
                        filename       = mf.filename,
                        file_size      = mf.file_size,
                        trashed_at     = COALESCE(mf.deleted_at, media_file_trash_entries.deleted_at),
                        trashed_reason = mf.deleted_reason,
                        library_root   = ' . TrashRecordSql::libraryRootOf('mf.file_path') . ',
                        task_key       = ' . TrashRecordSql::changeTaskKey('mf.id', 'mf.deleted_reason') . '
                   FROM media_files mf
                  WHERE mf.id = media_file_trash_entries.media_file_id
                    AND media_file_trash_entries.media_file_id IN (' . $in->sql . ')',
                $in->bindings,
                'carry trash record facts',
                LogCategory::forClass(self::class),
            );
            if ($updated->isFailure()) {
                return $updated;
            }
            $total += $updated->getValue();
        }

        return Result::successWithInt($total, 'Trash record facts carried.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Hard-deletes media_files rows by id. Purge uses it, and where
     * {@see softDeleteFilesUnderPath()} keeps the rows, this removes them permanently so a later
     * scan discovers the files as new rather than restoring them from missing.
     *
     * A row's `media_file_trash_entries` entry stays, as {@see carryTrashRecordFacts()} left it.
     * Its `media_file_checksums` row goes first, in the same statement run, because the checksum
     * describes this version of the file alone and its foreign key refuses to outlive the row.
     *
     * An empty array is a success that does nothing and returns 0.
     *
     * @param int[] $mediaFileIds
     * @return Result<int>  Rows-affected count.
     */
    public function deleteFilesByIds(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithInt(0);
        }

        $total = 0;
        foreach (array_chunk($mediaFileIds, 500) as $chunk) {
            $run = SqlFragment::positional(count($chunk));

            $checksums = $this->db->prepare("DELETE FROM media_file_checksums WHERE media_file_id IN ({$run->sql})");
            if ($checksums === false) {
                return Result::databaseFailure('deleteFilesByIds could not prepare the checksum delete: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $checksums->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($checksums->execute() === false) {
                return Result::databaseFailure('deleteFilesByIds could not delete the checksums: ' . $this->db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }

            $stmt = $this->db->prepare("DELETE FROM media_files WHERE id IN ({$run->sql})");
            if ($stmt === false) {
                return Result::databaseFailure(sprintf(
                    'deleteFilesByIds prepare failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            foreach (array_values($chunk) as $i => $id) {
                $stmt->bindValue($i + 1, $id, SQLITE3_INTEGER);
            }
            if ($stmt->execute() === false) {
                return Result::databaseFailure(sprintf(
                    'deleteFilesByIds execute failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            $total += $this->db->changes();
        }

        if ($total > 0) {
            $this->logger->debug('Hard-deleted ' . CountFormatter::withNoun($total, 'media_files row', 'media_files rows') . '.', LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total);
    }

    /**
     * The distinct, non-null media_item_ids for a list of media_file_ids.
     *
     * @param int[] $mediaFileIds
     * @return Result<list<int>>
     */
    public function getDistinctMediaItemIdsForFiles(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithArray([]);
        }

        $ids = [];
        foreach (array_chunk($mediaFileIds, 500) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

            $fetchResult = $this->sqliteStatementRunner->fetchColumnList(
                'SELECT DISTINCT media_item_id FROM media_files
                  WHERE id IN (' . $in->sql . ') AND media_item_id IS NOT NULL',
                $in->bindings,
                'getDistinctMediaItemIdsForFiles',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage());
            }
            foreach ($fetchResult->getValue() as $id) {
                $ids[] = $id;
            }
        }

        return Result::successWithArray(array_values(array_unique($ids)));
    }

}
