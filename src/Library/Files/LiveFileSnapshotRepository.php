<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Scanner\LiveFileSnapshot;
use App\Library\Scanner\LiveFileSnapshotBuilder;

/**
 * Builds in-memory {@see LiveFileSnapshot} projections of the live media_files table, over the
 * whole library or a scoped subset, so the scanner answers the per-file unchanged check from
 * memory rather than with one query per file. It also reconciles missing files, by soft-deleting
 * paths that are no longer on disk.
 */
class LiveFileSnapshotRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteTransactionRunner $transactions;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(MainDatabase $mainDatabase, private readonly LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->db = $mainDatabase->getDb();
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($this->db, $logger, SqliteRetryPolicy::defaultWrite());
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
    }

    /**
     * Builds an in-memory {@see LiveFileSnapshot} of every live media_files row, unscoped and
     * over the full library.
     *
     * A focused scan uses getLiveFileSnapshotForScope() instead, so the entire table does not
     * land in PHP memory. The snapshot carries file_size, file_mtime and the joined title_path,
     * so the scanner answers the per-file fast-path check from memory rather than with one query
     * per file.
     */
    public function getLiveFileSnapshot(): LiveFileSnapshot
    {
        $this->logger->debug('Loading live file snapshot from database...', LogCategory::forClass(self::class));

        $snapshot = $this->streamLiveFileSnapshot(
            self::LIVE_FILE_SNAPSHOT_SELECT . ' WHERE mf.deleted_at IS NULL',
            [],
            'getLiveFileSnapshot',
        );

        if ($snapshot === null) {
            return LiveFileSnapshot::empty();
        }

        $this->logger->verbose('Live file snapshot loaded: ' . $snapshot->count() . ' tracked live files.', LogCategory::forClass(self::class));

        return $snapshot;
    }

    /**
     * Builds a {@see LiveFileSnapshot} scoped to the given directories and files. The filtering
     * happens in SQL, so only matching rows reach PHP.
     *
     * When both arrays are empty it returns the full live snapshot, which is the full-library
     * scan.
     *
     * A directory is matched as a path prefix, so every descendant is included. A `--file` entry
     * that no longer exists on disk is passed as its normalized raw path, and the parent
     * directory is used as the prefix, so the row is still found and can be soft-deleted.
     *
     * @param string[] $directories Normalized directory paths (no trailing separator).
     * @param string[] $files Normalized individual file paths.
     */
    public function getLiveFileSnapshotForScope(array $directories, array $files): LiveFileSnapshot
    {
        // No scope means the full library, as getLiveFileSnapshot() returns.
        if ($directories === [] && $files === []) {
            return $this->getLiveFileSnapshot();
        }

        // A scope built as one `replace(mf.file_path,'\','/') LIKE …` per entry wraps the
        // column in a function and matches with LIKE, so the planner refuses every file_path
        // index and snapshotting one directory walks all 137k live rows, taking about 53 ms. It is
        // also unchunked, so a scope past SQLite's expression-depth cap cannot prepare at all.
        // The REPLACE is not reinstated, because file_path is stored forward-slash-normalized on
        // ingestion and PathScopeCondition normalizes the scope through the same PathNormalizer
        // that wrote it.
        $scopeChunks = PathScopeCondition::chunks($directories, $files);
        if ($scopeChunks === []) {
            return $this->getLiveFileSnapshot();
        }

        // One builder covers every chunk, because the chunks are OR branches of one predicate
        // and a file under two nested scopes arrives more than once. The builder is path-keyed,
        // so the repeat collapses onto the same entry.
        $builder = new LiveFileSnapshotBuilder();
        foreach ($scopeChunks as $scope) {
            $ok = $this->streamInto(
                $builder,
                self::LIVE_FILE_SNAPSHOT_SELECT_SCOPED . ' WHERE mf.deleted_at IS NULL AND (' . $scope->sql . ')',
                $scope->bindings,
                'getLiveFileSnapshotForScope',
            );
            if (!$ok) {
                return LiveFileSnapshot::empty();
            }
        }
        $snapshot = $builder->build();

        $this->logger->verbose(sprintf(
            'getLiveFileSnapshotForScope: dirs=%s files=%s → %s in scope.',
            CountFormatter::format(count($directories)),
            CountFormatter::format(count($files)),
            CountFormatter::withNoun($snapshot->count(), 'live row', 'live rows'),
        ), LogCategory::forClass(self::class));

        return $snapshot;
    }

    /**
     * How many live rows sit under `$directory`, including the directory's own path.
     *
     * It is the reconcile slice planner's sizing probe. It counts with the half-open path range,
     * so the partial live-path index answers it as a range count rather than a table scan. See
     * {@see \App\Core\Utils\PathNormalizer::prefixRange()}.
     */
    public function countLiveFilesUnderDirectory(string $directory): int
    {
        $normalized = PathNormalizer::normalize($directory);
        if ($normalized === '') {
            return 0;
        }

        [$lo, $hi] = PathNormalizer::prefixRange($normalized);
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS file_count
             FROM media_files ' . self::LIVE_PATH_INDEX_HINT . '
             WHERE deleted_at IS NULL AND ((file_path >= :lo AND file_path < :hi) OR file_path = :eq)',
            [
                ':lo' => [$lo, SQLITE3_TEXT],
                ':hi' => [$hi, SQLITE3_TEXT],
                ':eq' => [$normalized, SQLITE3_TEXT],
            ],
            'countLiveFilesUnderDirectory',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            $this->logger->error('countLiveFilesUnderDirectory failed: ' . $fetchResult->getMessage(), LogCategory::forClass(self::class));
            return 0;
        }

        $row = $fetchResult->getValue();
        return $row === null ? 0 : max(0, RowCast::int($row['file_count'] ?? null));
    }

    /**
     * How many live video and audio rows sit under `$directory`, the files a media server counts
     * as items, and not the NFO files, images, and subtitles beside them. It reads the same range
     * as {@see countLiveFilesUnderDirectory()}.
     */
    public function countLiveMediaFilesUnderDirectory(string $directory): int
    {
        $normalized = PathNormalizer::normalize($directory);
        if ($normalized === '') {
            return 0;
        }

        [$lo, $hi] = PathNormalizer::prefixRange($normalized);
        $extensions = SqlFragment::inList('lower(file_extension)', FileTypeService::primaryMediaExtensions(), new SqlPlaceholderAllocator());
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS file_count
             FROM media_files ' . self::LIVE_PATH_INDEX_HINT . '
             WHERE deleted_at IS NULL AND ((file_path >= :lo AND file_path < :hi) OR file_path = :eq)
               AND ' . $extensions->sql,
            [
                ':lo' => [$lo, SQLITE3_TEXT],
                ':hi' => [$hi, SQLITE3_TEXT],
                ':eq' => [$normalized, SQLITE3_TEXT],
                ...$extensions->bindings,
            ],
            'countLiveMediaFilesUnderDirectory',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            $this->logger->error('countLiveMediaFilesUnderDirectory failed: ' . $fetchResult->getMessage(), LogCategory::forClass(self::class));
            return 0;
        }

        $row = $fetchResult->getValue();
        return $row === null ? 0 : max(0, RowCast::int($row['file_count'] ?? null));
    }

    /**
     * The immediate children of `$directory` as the live table knows them: the subdirectory
     * paths that contain at least one live row, and the live rows sitting directly in the
     * directory itself. That includes a row stored at the directory's own exact path, which a
     * directory scope matches and the child range does not.
     *
     * This is what makes a sliced reconcile safe. A slice planner that enumerated children from
     * disk alone would build scopes covering only what still exists, so a live row under a
     * directory that has since been deleted outright would fall into no slice, never be seeded
     * into any missing-path index and never be soft-deleted, and whole-folder deletions would
     * stop being detected with no symptom. Taking the child set from the database as well as from
     * disk makes the slices a partition of the live rows by construction.
     *
     * It is a loose index scan rather than a `DISTINCT substr(...)`. Each step seeks the first
     * live path at or after a boundary, then jumps the boundary past that child's entire subtree,
     * so the cost is one seek per child rather than one row read per file. Against a real
     * 136,000-row library on the `Series` root, which has 16 children, it took 0 ms and 17 seeks
     * against about 37 ms for the `DISTINCT` form, which has to touch every row in the range.
     *
     * `$directFileLimit` bounds the one unbounded part, because direct files are enumerated one
     * seek each, each being its own boundary. Exceeding it returns `truncated: true` and the
     * caller keeps the directory whole rather than splitting it on an incomplete file list.
     *
     * @return array{directories: list<string>, files: list<string>, truncated: bool}
     */
    public function liveChildEntriesUnderDirectory(string $directory, int $directFileLimit): array
    {
        $empty = ['directories' => [], 'files' => [], 'truncated' => false];

        $normalized = PathNormalizer::normalize($directory);
        if ($normalized === '') {
            return $empty;
        }

        [$lo, $hi] = PathNormalizer::prefixRange($normalized);
        $prefixLength = strlen($lo);

        $directories = [];
        $files = [];

        // A directory scope also matches its exact path, because PathScopeCondition lets a
        // scope entry that is really a single file purge that file's rows, and the range below
        // starts at `$lo`, which is the directory plus a separator. A live row stored at the
        // directory's own path is therefore in the scope and not in the range. It is surfaced as
        // a direct file, or splitting the directory would leave that row in no slice's snapshot
        // and it could never be marked missing. The walk side is unaffected, because on disk the
        // path is a directory and the explicit file scope it becomes matches nothing there.
        $exactResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT file_path
             FROM media_files ' . self::LIVE_PATH_INDEX_HINT . '
             WHERE deleted_at IS NULL AND file_path = :eq',
            [':eq' => [$normalized, SQLITE3_TEXT]],
            'liveChildEntriesUnderDirectory (exact path)',
            LogCategory::forClass(self::class),
        );
        if ($exactResult->isFailure()) {
            $this->logger->error('liveChildEntriesUnderDirectory failed: ' . $exactResult->getMessage(), LogCategory::forClass(self::class));
            return ['directories' => [], 'files' => [], 'truncated' => true];
        }
        if ($exactResult->getValue() !== null) {
            $files[] = $normalized;
        }

        $boundary = $lo;

        while (true) {
            $fetchResult = $this->sqliteStatementRunner->fetchOne(
                // The ORDER BY is what makes this a seek.
                'SELECT file_path
                 FROM media_files ' . self::LIVE_PATH_INDEX_HINT . '
                 WHERE deleted_at IS NULL AND file_path >= :from AND file_path < :hi
                 ORDER BY file_path',
                [
                    ':from' => [$boundary, SQLITE3_TEXT],
                    ':hi'   => [$hi, SQLITE3_TEXT],
                ],
                'liveChildEntriesUnderDirectory',
                LogCategory::forClass(self::class),
            );

            if ($fetchResult->isFailure()) {
                $this->logger->error('liveChildEntriesUnderDirectory failed: ' . $fetchResult->getMessage(), LogCategory::forClass(self::class));
                // A failed probe must not read as the directory having no children, because
                // that hands the caller a scope covering nothing. It reports truncation instead,
                // so the caller keeps the directory whole.
                return ['directories' => [], 'files' => [], 'truncated' => true];
            }

            $row = $fetchResult->getValue();
            if ($row === null) {
                break;
            }

            $path = RowCast::string($row['file_path'] ?? '');
            if ($path === '' || !str_starts_with($path, $lo)) {
                break;
            }

            $remainder = substr($path, $prefixLength);
            $separatorAt = strpos($remainder, '/');

            if ($separatorAt === false) {
                // A live row directly inside $directory is its own boundary, so the step goes
                // past exactly this path.
                if (count($files) >= $directFileLimit) {
                    return ['directories' => [], 'files' => [], 'truncated' => true];
                }
                $files[] = $path;
                $boundary = $path . "\x00";
                continue;
            }

            $segment = substr($remainder, 0, $separatorAt);
            if ($segment === '') {
                break;
            }
            $child = $lo . $segment;
            $directories[] = $child;
            // The whole child subtree is jumped in one step, which is what makes the scan
            // loose.
            $boundary = $child . '0';
        }

        return ['directories' => $directories, 'files' => $files, 'truncated' => false];
    }

    /**
     * The path-range index, named for the planner probes above.
     *
     * They are `deleted_at IS NULL` and range statements alone, which is the shape
     * {@see PathScopeCondition::LIVE_SCOPE_INDEX_HINT} exists for. Unhinted and with no
     * statistics, the planner walks a whole live index and applies the range as a filter.
     */
    private const string LIVE_PATH_INDEX_HINT = PathScopeCondition::LIVE_SCOPE_INDEX_HINT;

    /**
     * The projection every live-file snapshot query selects. The LEFT JOINs keep a row whose
     * media_item_id is NULL, as a Tier-2 purge leaves it, so it still participates in
     * missing-file detection. Its title_path comes back NULL, which
     * {@see LiveFileSnapshot::isUnchanged()} never treats as a fast-path hit, matching the INNER
     * JOIN semantics of hasLiveExactPathSizeMtime().
     */
    private const string LIVE_FILE_SNAPSHOT_SELECT
        = 'SELECT mf.id, mf.file_path, mf.file_size, mf.file_mtime, mt.title_path, mf.edge_hash IS NOT NULL AS has_edge_hash
         FROM media_files mf
         LEFT JOIN media_items mi ON mi.id = mf.media_item_id
         LEFT JOIN media_titles mt ON mt.id = mi.media_title_id';

    /**
     * The same projection with the path index forced, for the scoped form only. Without it and
     * with no statistics, the planner walks a whole live index and applies the path range as a
     * filter. `INDEXED BY` is a hard constraint,
     * which is why this is a separate constant rather than a flag on the one above: the unscoped
     * query has no path predicate and keeps its own plan. See
     * {@see PathScopeCondition::LIVE_SCOPE_INDEX_HINT}.
     */
    private const string LIVE_FILE_SNAPSHOT_SELECT_SCOPED
        = 'SELECT mf.id, mf.file_path, mf.file_size, mf.file_mtime, mt.title_path, mf.edge_hash IS NOT NULL AS has_edge_hash
         FROM media_files mf' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . '
         LEFT JOIN media_items mi ON mi.id = mf.media_item_id
         LEFT JOIN media_titles mt ON mt.id = mi.media_title_id';

    /**
     * Runs a snapshot query and hydrates its {@see LiveFileSnapshot} entries row by row. It
     * returns null when the read failed, and the caller substitutes an empty snapshot.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     */
    private function streamLiveFileSnapshot(string $sql, array $bindings, string $context): ?LiveFileSnapshot
    {
        $builder = new LiveFileSnapshotBuilder();

        return $this->streamInto($builder, $sql, $bindings, $context) ? $builder->build() : null;
    }

    /**
     * Streams one statement's rows into an existing builder, so a scope split across several
     * statements accumulates into a single snapshot. It returns false when the read failed.
     *
     * It uses fetchUntil() rather than fetchAll(), because materializing every row first and
     * hydrating afterwards keeps both structures alive at once. On a library-sized table of about
     * 137k live rows that peaked at about 148 MB against about 95 MB streamed, and the raw row
     * arrays are pure overhead once hydrated.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     */
    private function streamInto(
        LiveFileSnapshotBuilder $builder,
        string $sql,
        array $bindings,
        string $context,
    ): bool {
        /* sql-identifier: every caller's statement is a literal on this class over a PathScopeCondition fragment */
        $streamResult = $this->sqliteStatementRunner->fetchUntil(
            $sql,
            $bindings,
            $context,
            static function (array $row) use ($builder): bool {
                $titlePath = $row['title_path'] ?? null;
                $builder->add(
                    RowCast::string($row['file_path'] ?? ''),
                    RowCast::int($row['id'] ?? 0),
                    RowCast::int($row['file_size'] ?? 0),
                    RowCast::int($row['file_mtime'] ?? 0),
                    is_string($titlePath) ? $titlePath : null,
                    RowCast::int($row['has_edge_hash'] ?? 0) === 1,
                );

                return true;
            },
            LogCategory::forClass(self::class),
        );

        if ($streamResult->isFailure()) {
            $this->logger->error($context . ' failed: ' . $streamResult->getMessage(), LogCategory::forClass(self::class));
            return false;
        }

        return true;
    }

    /** @return Result<array<mixed>> */
    public function getLiveFilePathsFromQuery(?BuiltQuery $query): Result
    {
        if ($query === null || trim($query->sql) === '') {
            $this->logger->debug('Custom search query was empty; falling back to default live file path query.', LogCategory::forClass(self::class));
            return Result::successWithArray($this->getLiveFilePaths(), 'Using default paths.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $this->logger->debug('Loading live file paths from custom SQL query...', LogCategory::forClass(self::class));
        $validationResult = SearchQueryValidator::validate($query->sql);
        if ($validationResult->isFailure()) {
            return $validationResult;
        }

        $paths = [];
        $streamResult = $this->sqliteStatementRunner->fetchUntil(
            $query->sql,
            $query->bindings,
            'getLiveFilePathsFromQuery',
            static function (array $row) use (&$paths): bool {
                $filePath = $row['file_path'] ?? null;
                if (is_string($filePath) && $filePath !== '') {
                    $paths[] = $filePath;
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );

        if ($streamResult->isFailure()) {
            return $streamResult;
        }

        $this->logger->verbose('Live file paths loaded from custom query: ' . count($paths), LogCategory::forClass(self::class));

        return Result::successWithArray($paths, 'Live file paths loaded from query.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return string[] */
    public function getLiveFilePaths(): array
    {
        $this->logger->debug('Loading live file paths from database...', LogCategory::forClass(self::class));

        $paths = [];
        $streamResult = $this->sqliteStatementRunner->fetchUntil(
            'SELECT file_path FROM media_files WHERE deleted_at IS NULL',
            [],
            'getLiveFilePaths',
            static function (array $row) use (&$paths): bool {
                if (isset($row['file_path']) && $row['file_path'] !== '') {
                    $paths[] = RowCast::string($row['file_path']);
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );

        if ($streamResult->isFailure()) {
            $this->logger->error('getLiveFilePaths failed: ' . $streamResult->getMessage(), LogCategory::forClass(self::class));
            return [];
        }

        $this->logger->verbose('Live file paths loaded: ' . count($paths), LogCategory::forClass(self::class));

        return $paths;
    }

    /**
     * Counts the live-file scope without transferring every path to PHP, under
     * `$directories` when any are named. A query-mode task uses it before its own SQL
     * narrows the candidate set. A row under two named folders counts once.
     *
     * @param string[] $directories
     */
    public function getLiveFileCount(array $directories = []): int
    {
        $allocator = new SqlPlaceholderAllocator();
        $parts = [];
        foreach ($directories as $directory) {
            $part = PathScopeCondition::directoryFragment($directory, $allocator);
            if ($part !== null) {
                $parts[] = $part;
            }
        }
        $scope = $parts === []
            ? new SqlFragment('', [])
            : SqlFragment::merge('', SqlFragment::raw(' AND ('), SqlFragment::merge(' OR ', ...$parts), SqlFragment::raw(')'));

        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS file_count FROM media_files WHERE deleted_at IS NULL' . $scope->sql,
            $scope->bindings,
            'getLiveFileCount',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            $this->logger->error('getLiveFileCount failed: ' . $fetchResult->getMessage(), LogCategory::forClass(self::class));
            return 0;
        }

        $row = $fetchResult->getValue();
        return $row === null ? 0 : max(0, RowCast::int($row['file_count'] ?? null));
    }

    /**
     * Soft-deletes live rows by path.
     *
     * `$reason` lands in `media_files.deleted_reason`, and the two callers mean different things
     * by it. `missing` means the file is gone from disk, and `excluded` means it is still on disk
     * and a Tier-A rule on the Settings Scanning page says this install does not index it. See
     * {@see \App\Library\Exclusions\ScanExclusionPolicy}. Keeping them apart is what lets
     * someone tell a vanished file from one they hid, and, because a soft delete preserves
     * identity, lets the row come back untouched when the rule is removed.
     *
     * @param string[] $paths
     * @return Result<int>
     */
    public function markMissingLivePathsDeleted(array $paths, string $now, string $reason = 'missing'): Result
    {
        return $this->transactions->runSavepoint(function () use ($paths, $now, $reason): Result {
            if (empty($paths)) {
                $this->logger->verbose('No missing files to mark deleted.', LogCategory::forClass(self::class));
                return Result::successWithInt(0);
            }

            $this->logger->verbose('Marking ' . CountFormatter::withNoun(count($paths), 'missing file', 'missing files') . ' as deleted...', LogCategory::forClass(self::class));

            $updated = 0;
            foreach (array_chunk($paths, 500) as $chunk) {
                $scope = SqlFragment::inList('file_path', array_values($chunk), new SqlPlaceholderAllocator());

                $stmt = $this->db->prepare(
                    'UPDATE media_files
                 SET deleted_at = :deleted_at, deleted_reason = :deleted_reason
                 WHERE deleted_at IS NULL AND ' . $scope->sql,
                );
                if ($stmt === false) {
                    $this->logger->error('markMissingLivePathsDeleted prepare failed: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));
                    return Result::databaseFailure('markMissingLivePathsDeleted prepare failed: ' . $this->db->lastErrorMsg());
                }

                $stmt->bindValue(':deleted_at', $now, SQLITE3_TEXT);
                $stmt->bindValue(':deleted_reason', $reason, SQLITE3_TEXT);
                foreach ($scope->bindings as $key => [$value, $type]) {
                    $stmt->bindValue($key, $value, $type);
                }

                $write = $this->sqliteStatementRunner->executePreparedWrite($stmt, 'markMissingLivePathsDeleted', LogCategory::forClass(self::class));
                if ($write->isFailure()) {
                    return $write;
                }
                $updated += $this->db->changes();
            }

            $this->logger->debug('markMissingLivePathsDeleted: ' . $updated . ' rows updated.', LogCategory::forClass(self::class));

            return Result::successWithInt($updated);
        }, 'markMissingLivePathsDeleted');
    }

    /**
     * Which of the files a scan marked missing at exactly `$markedAt` gave way to another video of their
     * media item, as after an upgrade by Sonarr or Radarr, which puts the new file beside the old one
     * under another name and removes the old one.
     *
     * A scan marks its missing files a piece at a time, and asks only about the `$paths` of the piece
     * it just marked, because the files of the pieces before it are asked about already.
     *
     * @param list<string> $paths The paths of the files the scan just marked.
     * @return Result<list<int>>
     */
    public function missingButReplaced(string $markedAt, array $paths): Result
    {
        $replaced = [];
        foreach (array_chunk($paths, 500) as $chunk) {
            $among = SqlFragment::inList('gone.file_path', $chunk, new SqlPlaceholderAllocator());
            // Two files of one item that went at one time are few, and a share that is gone leaves no live one.
            $read = $this->sqliteStatementRunner->fetchAll(
                'SELECT /* bulk-read-allow */ gone.id, gone.file_path, gone.deleted_at, live.file_path AS live_path, live.created_at AS live_created_at
                   FROM media_files gone
                   JOIN media_files live ON live.media_item_id = gone.media_item_id AND live.deleted_at IS NULL
                  WHERE ' . $among->sql . ' AND gone.deleted_at = :at AND gone.deleted_reason = :missing AND gone.media_item_id > 0
                    AND EXISTS (SELECT 1 FROM mediainfo_general_tracks tracks WHERE tracks.media_file_id = gone.id)',
                [':at' => [$markedAt, SQLITE3_TEXT], ':missing' => [DeleteReason::MISSING, SQLITE3_TEXT], ...$among->bindings],
                'missingButReplaced',
                LogCategory::forClass(self::class),
            );
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $path = RowCast::string($row['file_path']);
                if (LiveFileFinder::canReplace(['deleted_at' => RowCast::string($row['deleted_at'])], ['file_path' => RowCast::string($row['live_path']), 'created_at' => RowCast::string($row['live_created_at'])], $path)) {
                    $replaced[RowCast::int($row['id'])] = true;
                }
            }
        }

        return Result::successWithArray(array_keys($replaced), 'Read the missing files another one replaced.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
