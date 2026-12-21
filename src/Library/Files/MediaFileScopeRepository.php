<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;

/**
 * Reads live media_files rows over a path, folder or prefix scope: counts, existence checks,
 * the folder streams and summaries the move and copy dialogs use, and the files whose names
 * never parsed.
 */
class MediaFileScopeRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $policy = SqliteRetryPolicy::defaultWrite();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($this->db, $this->logger, $policy);
    }

    /**
     * How many live rows sit under a directory prefix. The batch-run identity prefetch uses it
     * to decide whether the scope is small enough to load into memory in one query. See
     * {@see findLiveFilesByPathPrefix()}.
     *
     * @return Result<int>
     */
    public function countLiveFilesByPathPrefix(string $directory): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange($directory);

        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(1) AS cnt FROM media_files mf
             WHERE mf.deleted_at IS NULL AND mf.file_path >= :lo AND mf.file_path < :hi',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'countLiveFilesByPathPrefix',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every live row under a directory prefix, in the joined shape of
     * {@see MediaFileRepository::findLiveFileByPath()} and keyed by file_path. It is one range
     * scan replacing a per-file identity SELECT on a large batch run. A file inserted after the
     * call, or one whose identity chain rows are missing, which the INNER JOINs exclude as the
     * per-file query does, misses the map, and the caller falls back to the per-file path for it.
     *
     * The prefix is matched as a half-open range on the file_path b-tree, at or after the
     * directory plus a separator and before the directory plus the next character, rather than
     * with LIKE, so the index is used regardless of case_sensitive_like.
     *
     * @return Result<array<string, array<string, mixed>>> keyed by file_path
     */
    public function findLiveFilesByPathPrefix(string $directory): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange($directory);

        // It carries `/* bulk-read-allow */` because a path range with a nine-column projection
        // is the shape that fataled twice, and it is safe here only because the one caller
        // refuses to call it above a ceiling. BatchItemProcessor counts the scope first, through
        // countLiveFilesByPathPrefix(), and falls back to the per-file lookup past
        // SettingsRegistry::TASK_IDENTITY_PREFETCH_MAX_ROWS, which is 100,000 rows at about 1 KB
        // each. That bound lives in PHP rather than in this statement, so no static check can see
        // it, which is what the marker is for. A second caller that skipped the count would
        // reinstate the fault.
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ mf.id AS media_file_id, mf.library_id, mf.file_path, mf.media_item_id,
                    mf.file_size, mf.file_mtime,
                    COALESCE((SELECT json_group_array(x) FROM (SELECT mei.media_entry_id AS x FROM media_entry_items mei WHERE mei.media_item_id = mi.id ORDER BY mei.position)), \'[]\') AS media_entry_ids,
                    (SELECT mei.media_entry_id FROM media_entry_items mei WHERE mei.media_item_id = mi.id AND mei.position = 1 LIMIT 1) AS primary_media_entry_id,
                    mt.title_path
             FROM media_files mf
             INNER JOIN media_items mi ON mi.id = mf.media_item_id
             INNER JOIN media_titles mt ON mt.id = mi.media_title_id
             WHERE mf.deleted_at IS NULL AND mf.file_path >= :lo AND mf.file_path < :hi',
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'findLiveFilesByPathPrefix',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $map = [];
        foreach ($fetchResult->getValue() as $row) {
            $path = RowCast::string($row['file_path'] ?? '');
            if ($path !== '') {
                $map[$path] = $row;
            }
        }

        return Result::successWithArray($map, 'Prefix identity map loaded (' . CountFormatter::withNoun(count($map), 'row', 'rows') . ').', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live rows of the given file IDs, in the joined shape of
     * {@see findLiveFilesByPathPrefix()} and keyed by file_path. A run that works a page of titles
     * at a time reads its identity rows here, one page of its own listed files at a time, so the
     * read is as large as a page whatever the size of the run's scope. An ID whose row is gone, or
     * whose identity chain rows are missing, misses the map, as it does there, and the caller
     * looks that file up on its own.
     *
     * @param list<int> $ids
     * @return Result<array<string, array<string, mixed>>> keyed by file_path
     */
    public function findLiveFilesByIds(array $ids): Result
    {
        $map = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0))), 500) as $chunk) {
            $in = SqlFragment::inList('mf.id', $chunk, new SqlPlaceholderAllocator());
            // It carries `/* bulk-read-allow */` because the IN list bounds it: one row for each of
            // at most 500 IDs.
            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT /* bulk-read-allow */ mf.id AS media_file_id, mf.library_id, mf.file_path, mf.media_item_id,
                        mf.file_size, mf.file_mtime,
                        COALESCE((SELECT json_group_array(x) FROM (SELECT mei.media_entry_id AS x FROM media_entry_items mei WHERE mei.media_item_id = mi.id ORDER BY mei.position)), \'[]\') AS media_entry_ids,
                        (SELECT mei.media_entry_id FROM media_entry_items mei WHERE mei.media_item_id = mi.id AND mei.position = 1 LIMIT 1) AS primary_media_entry_id,
                        mt.title_path
                 FROM media_files mf
                 INNER JOIN media_items mi ON mi.id = mf.media_item_id
                 INNER JOIN media_titles mt ON mt.id = mi.media_title_id
                 WHERE mf.deleted_at IS NULL AND ' . $in->sql,
                $in->bindings,
                'findLiveFilesByIds',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return $fetchResult;
            }
            foreach ($fetchResult->getValue() as $row) {
                $path = RowCast::string($row['file_path'] ?? '');
                if ($path !== '') {
                    $map[$path] = $row;
                }
            }
        }

        return Result::successWithArray($map, 'Identity rows of a page loaded (' . CountFormatter::withNoun(count($map), 'row', 'rows') . ').', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many live rows sit under $paths, counted with the predicate
     * {@see MediaFileRemovalRepository::softDeleteFilesUnderPath()} writes through.
     *
     * It exists for {@see \App\Library\Cleanup\BulkDeletionGuard}, which has to know the
     * size of a removal before it happens. Re-deriving the count from a cheaper predicate would
     * let the guard measure one set and the delete write another, which on the shapes this
     * protects against is the difference between 46% of the library and all of it.
     *
     * It counts per path and sums, matching the cleaner's own per-path loop. Library paths do not
     * overlap, because {@see \App\Library\Libraries\LibraryRepository::syncFromConfig()} refuses
     * a config in which they do, so no row is counted twice.
     *
     * @param list<string> $paths
     * @return Result<int>
     */
    public function countLiveFilesUnderPaths(array $paths): Result
    {
        $total = 0;

        foreach ($paths as $path) {
            if (PathNormalizer::isBlank($path)) {
                continue;
            }

            $scope = PathScopeCondition::directoryFragment(PathNormalizer::toUnix($path), new SqlPlaceholderAllocator());
            if ($scope === null) {
                continue;
            }

            $countResult = $this->sqliteStatementRunner->fetchOne(
                'SELECT COUNT(*) AS c FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
                . ' WHERE deleted_at IS NULL AND (' . $scope->sql . ')',
                $scope->bindings,
                'countLiveFilesUnderPaths',
                LogCategory::forClass(self::class),
            );
            if ($countResult->isFailure()) {
                return Result::databaseFailure($countResult->getMessage())->withCategory(LogCategory::forClass(self::class));
            }

            $row = $countResult->getValue();
            $total += RowCast::int($row['c'] ?? 0);
        }

        return Result::successWithInt($total, 'Counted live files under paths.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether any live row sits under $path.
     *
     * It is the ledger half of the empty-root rule in
     * {@see \App\Library\Scanner\ScanScopeResolver}. A library root that is on disk and
     * holds nothing is suspicious only when this database says it used to hold something. It uses
     * EXISTS rather than a count, because the rule needs a yes or a no and a root that is holding
     * 300,000 files should not pay to count them to be told it is fine.
     *
     * @return Result<bool>
     */
    public function hasLiveFilesUnderPath(string $path): Result
    {
        if (PathNormalizer::isBlank($path)) {
            return Result::successWithBool(false, 'Empty path holds nothing.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $scope = PathScopeCondition::directoryFragment(PathNormalizer::toUnix($path), new SqlPlaceholderAllocator());
        if ($scope === null) {
            return Result::successWithBool(false, 'Unscopeable path holds nothing.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $existsResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 AS present FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE deleted_at IS NULL AND (' . $scope->sql . ')',
            $scope->bindings,
            'hasLiveFilesUnderPath',
            LogCategory::forClass(self::class),
        );
        if ($existsResult->isFailure()) {
            return Result::databaseFailure($existsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(
            $existsResult->getValue() !== null,
            'Probed for live files under path.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Up to `$limit` live file paths under `$path`, spread evenly across the folder in path
     * order, so a sample reaches beyond the first title. Empty when nothing is indexed there.
     *
     * It reads every live path under the folder once, for
     * {@see \App\Library\Scanner\UnmountedSharePoints}, which asks only about an fstab mount
     * point with nothing mounted on it.
     *
     * @return Result<list<string>>
     */
    public function spreadLiveFilePathsUnderPath(string $path, int $limit): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $scope = PathScopeCondition::directoryFragment(PathNormalizer::toUnix($path), $allocator);
        if ($scope === null || $limit < 1) {
            return Result::successWithArray([], 'Nothing to sample.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $limitName = $allocator->next();
        $bindings = $scope->bindings;
        $bindings[$limitName] = [$limit, SQLITE3_INTEGER];
        /* sql-identifier: the scope is built from bound placeholders and the hint is a constant */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT file_path FROM (SELECT file_path, ROW_NUMBER() OVER (ORDER BY file_path) AS rn,'
            . ' COUNT(*) OVER () AS n FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
            . ' WHERE deleted_at IS NULL AND (' . $scope->sql . '))'
            . ' WHERE (rn - 1) % MAX(1, n / ' . $limitName . ') = 0 ORDER BY rn LIMIT ' . $limitName,
            $bindings,
            'spreadLiveFilePathsUnderPath',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure($fetchResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $paths = [];
        foreach ($fetchResult->getValue() as $row) {
            $filePath = RowCast::string($row['file_path'] ?? '');
            if ($filePath !== '') {
                $paths[] = $filePath;
            }
        }

        return Result::successWithArray($paths, 'Sampled live files under path.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a row, live or closed by a move or a deletion, is stored at exactly $path, which
     * tells {@see \App\Library\Scanner\ScanScopeResolver} that a scope entry gone from disk was a
     * file rather than a folder. A closed row counts because a loose film a task renamed leaves
     * only that row at its old name, which the watcher then names.
     *
     * @return Result<bool>
     */
    public function isStoredFile(string $path): Result
    {
        if (PathNormalizer::isBlank($path)) {
            return Result::successWithBool(false, 'Empty path names no file.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $existsResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT 1 AS present FROM media_files WHERE file_path = :path',
            [':path' => [PathNormalizer::normalize($path), SQLITE3_TEXT]],
            'isStoredFile',
            LogCategory::forClass(self::class),
        );
        if ($existsResult->isFailure()) {
            return Result::databaseFailure($existsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithBool(
            $existsResult->getValue() !== null,
            'Probed for a stored file at path.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many live rows the library holds, which is the denominator
     * {@see \App\Library\Cleanup\BulkDeletionAssessment} measures a removal against.
     *
     * @return Result<int>
     */
    public function countLiveFiles(): Result
    {
        $countResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT COUNT(*) AS c FROM media_files WHERE deleted_at IS NULL',
            [],
            'countLiveFiles',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return Result::databaseFailure($countResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $row = $countResult->getValue();

        return Result::successWithInt(RowCast::int($row['c'] ?? 0), 'Counted live files.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> Live files in libraries, excluding work folders. */
    public function countLibraryFiles(): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(*) FROM media_files mf JOIN libraries l ON l.id = mf.library_id
             WHERE mf.deleted_at IS NULL AND l.kind = 'library'",
            [],
            'countLibraryFiles',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Every file of a film under these paths, live or replaced, with its line's kind and its title's
     * path: the film's own lines, its extras' lines, and the lines of their side files.
     *
     * It is the read Re-read Names moves a film's extras from. Replaced versions come with the
     * live files, because an extra's history moves with it and no file is parted from its own
     * past. Which library kind a path belongs to is the caller's question, since the library
     * registry answers it and this read does not restate it.
     *
     * @param array<array-key, string> $paths
     * @return Result<list<array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}>>
     */
    public function findFilesOnTitleAndExtraItemsUnderPaths(array $paths): Result
    {
        $scopeChunks = PathScopeCondition::chunks($paths, []);
        if ($scopeChunks === []) {
            return Result::invalidArgumentFailure(
                'findFilesOnTitleAndExtraItemsUnderPaths requires at least one non-empty path.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<int, array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}> $byId */
        $byId = [];
        foreach ($scopeChunks as $scope) {
            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT /* bulk-read-allow: the files under the paths Re-read Names was given, read by its task worker */ media_files.id AS id,
                        media_files.file_path AS file_path,
                        media_files.file_extension AS file_extension,
                        media_files.deleted_at IS NULL AS live,
                        media_files.media_item_id AS media_item_id,
                        mi.kind AS item_kind,
                        mi.media_title_id AS media_title_id,
                        mt.title_path AS title_path
                 FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . '
                 JOIN media_items mi ON mi.id = media_files.media_item_id
                 JOIN media_titles mt ON mt.id = mi.media_title_id
                 WHERE (' . $scope->sql . ')
                   AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id)
                   AND mt.kind = :movie_kind
                   AND mt.title_path <> \'\'',
                $scope->bindings + [
                    ':movie_kind' => [MediaKind::Movie->titleKind(), SQLITE3_TEXT],
                ],
                'findFilesOnTitleAndExtraItemsUnderPaths',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage());
            }

            // Nested configured paths make chunks overlap, so one file can arrive twice and is
            // kept once.
            foreach ($fetchResult->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? null);
                if ($id < 1) {
                    continue;
                }
                $byId[$id] = [
                    'id'             => $id,
                    'file_path'      => RowCast::string($row['file_path'] ?? ''),
                    'file_extension' => RowCast::string($row['file_extension'] ?? ''),
                    'live'           => RowCast::int($row['live'] ?? null) === 1,
                    'media_item_id'  => RowCast::int($row['media_item_id'] ?? null),
                    'item_kind'      => RowCast::string($row['item_kind'] ?? ''),
                    'media_title_id' => RowCast::int($row['media_title_id'] ?? null),
                    'title_path'     => RowCast::string($row['title_path'] ?? ''),
                ];
            }
        }
        ksort($byId);

        return Result::successWithArray(array_values($byId));
    }

    /**
     * Every live file under these paths whose parse state is Unparsed, with the title it sits
     * under.
     *
     * Unparsed is the last branch of `calc_file.parse_state`, so the conditions here are that
     * branch spelled as SQL: a live file on the line of a video outside a film, carrying no entry
     * link, and not the file its own title is named after. The extension is returned rather than filtered
     * on, because what counts as a file carrying media is `FileTypeService`'s list and restating
     * it here would be a second copy of it.
     *
     * It is a bounded read rather than a stream. On a 139k-file library the whole set is about 28
     * rows, because a line that links nothing is made only for media whose entry would not resolve.
     *
     * @param array<array-key, string> $paths
     * @return Result<list<array{id: int, file_path: string, file_extension: string, media_item_id: int, media_title_id: int}>>
     */
    public function findUnparsedFilesUnderPaths(array $paths): Result
    {
        $scopeChunks = PathScopeCondition::chunks($paths, []);
        if ($scopeChunks === []) {
            return Result::invalidArgumentFailure(
                'findUnparsedFilesUnderPaths requires at least one non-empty path.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<int, array{id: int, file_path: string, file_extension: string, media_item_id: int, media_title_id: int}> $byId */
        $byId = [];
        foreach ($scopeChunks as $scope) {
            $fetchResult = $this->sqliteStatementRunner->fetchAll(
                'SELECT /* bulk-read-allow: the unparsed files under the paths, about 28 on a 139,000-file library */ media_files.id AS id,
                        media_files.file_path AS file_path,
                        media_files.file_extension AS file_extension,
                        media_files.media_item_id AS media_item_id,
                        mi.media_title_id AS media_title_id
                 FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT . '
                 JOIN media_items mi ON mi.id = media_files.media_item_id
                 JOIN media_titles mt ON mt.id = mi.media_title_id
                 WHERE media_files.deleted_at IS NULL
                   AND (' . $scope->sql . ')
                   AND mi.kind = \'' . MediaItemKind::MEDIA . '\' AND mt.kind IS NOT :movie_kind
                   AND NOT EXISTS (SELECT 1 FROM media_entry_items mei WHERE mei.media_item_id = mi.id)
                   AND NOT (mt.title_path <> \'\' AND mt.title_path = media_files.file_path)',
                $scope->bindings + [':movie_kind' => [MediaKind::Movie->titleKind(), SQLITE3_TEXT]],
                'findUnparsedFilesUnderPaths',
                LogCategory::forClass(self::class),
            );
            if ($fetchResult->isFailure()) {
                return Result::databaseFailure($fetchResult->getMessage());
            }

            // Nested configured paths make chunks overlap, so one file can arrive twice and is
            // kept once.
            foreach ($fetchResult->getValue() as $row) {
                $id = RowCast::int($row['id'] ?? null);
                if ($id < 1) {
                    continue;
                }
                $byId[$id] = [
                    'id'             => $id,
                    'file_path'      => RowCast::string($row['file_path'] ?? ''),
                    'file_extension' => RowCast::string($row['file_extension'] ?? ''),
                    'media_item_id'  => RowCast::int($row['media_item_id'] ?? null),
                    'media_title_id' => RowCast::int($row['media_title_id'] ?? null),
                ];
            }
        }

        return Result::successWithArray(array_values($byId));
    }

    /**
     * The ids of every live media file within $folderPath, covering its direct children and all
     * its subdirectories.
     *
     * It returns ids rather than rows. All three callers, the bulk-rename dialog, the trash
     * folder action and the track editor's selection guard, reduced the rows to the id and threw
     * the rest away, while a `SELECT *` over a whole-library folder cost hundreds of megabytes.
     * The track editor was the sharpest case, because it read every row before applying its own
     * ceiling on file count, so the guard could never fire on the folder that needed it.
     *
     * A failed read is a database failure rather than no ids, because a folder it did not reach
     * is not an empty one.
     *
     * @return Result<list<int>>
     */
    public function findLiveFileIdsByFolderPath(string $folderPath): Result
    {
        $ids = [];
        $read = $this->streamLiveFilesByFolderPaths(
            [$folderPath],
            static function (int $id) use (&$ids): bool {
                $ids[] = $id;

                return true;
            },
        );
        if (!$read) {
            return Result::databaseFailure('The files in the folder could not be read.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($ids, 'Read the live files in the folder.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The same subtree lookup for many folders at once, as one statement per
     * {@see PathScopeCondition} chunk rather than one per folder.
     *
     * The predicate shape is load-bearing. Spelled as `file_path = :exact OR file_path LIKE
     * 'dir/%'`, the LIKE is case-insensitive by default, so SQLite uses an index for it only when
     * that index is NOCASE, and every `media_files` path b-tree is BINARY. The predicate is then
     * invisible to the planner, which walks all of the roughly 137k live rows applying the
     * path test. On the live library that took about 29 ms to return an album folder's 15 files, and
     * the same 29 ms whether the folder holds 15 files or the whole library. The half-open
     * ranges {@see PathScopeCondition} emits are visible to the planner, and
     * {@see PathScopeCondition::LIVE_SCOPE_INDEX_HINT} keeps them seeking when the database has
     * no statistics.
     *
     * The batching is load-bearing too. A caller holding a selection of folders had no way to ask
     * for them together, so it looped and paid that full walk once per folder. The move and copy
     * dialog did it twice per folder, once for the source entries and once for the title-mode
     * preview, which is how selecting 30 folders turned a dialog that took about 0 ms into one
     * that took 11 s.
     *
     * Chunks are OR branches of one predicate and folders may nest, so a row can come back from
     * more than one chunk, and the id set below de-duplicates across them. Delivery order is the
     * scan's rather than sorted, so a caller that needs `file_path` order sorts what it kept,
     * which for the dialog is a capped preview rather than the whole subtree.
     *
     * It is streamed and returns two columns. As a `SELECT *` with a `fetchAll()`, collected into
     * an id-keyed row map and then passed through `array_values()` and `usort()`, it made four
     * copies of every row in a folder. On a large music folder the web request peaked at
     * 402 MB against the 256 MB limit and fataled inside `fetchAll()`, so a user who
     * right-clicked a large folder and picked Move got a dead dialog. The callers read only `id`
     * and `file_path`, and the 13-column rows alone cost 269 MB of that. See
     * {@see \App\Web\Services\PathActionPlanBuilder::liveFilesUnder()}.
     *
     * @param array<array-key, string> $folderPaths
     * @param callable(int, string): bool $onFile Called per file; return false to stop.
     * @return bool False when a read failed (the callback may already have run).
     */
    public function streamLiveFilesByFolderPaths(array $folderPaths, callable $onFile): bool
    {
        $scopeChunks = PathScopeCondition::chunks($folderPaths, []);
        if ($scopeChunks === []) {
            return true;
        }

        // Ids rather than rows, because nested folders make chunks overlap, so the same file can
        // arrive twice and the callback sees it once.
        /** @var array<int, true> $seen */
        $seen = [];
        foreach ($scopeChunks as $scope) {
            $stopped = false;
            $streamResult = $this->sqliteStatementRunner->fetchUntil(
                'SELECT id, file_path FROM media_files' . PathScopeCondition::LIVE_SCOPE_INDEX_HINT
                . ' WHERE deleted_at IS NULL AND (' . $scope->sql . ')',
                $scope->bindings,
                'streamLiveFilesByFolderPaths',
                static function (array $row) use ($onFile, &$seen, &$stopped): bool {
                    $id = RowCast::int($row['id'] ?? 0);
                    if ($id < 1 || isset($seen[$id])) {
                        return true;
                    }
                    $seen[$id] = true;

                    if ($onFile($id, RowCast::string($row['file_path'] ?? '')) === false) {
                        $stopped = true;
                        return false;
                    }

                    return true;
                },
                LogCategory::forClass(self::class),
            );

            if ($streamResult->isFailure()) {
                $this->logger->error(
                    'streamLiveFilesByFolderPaths failed: ' . $streamResult->getMessage(),
                    LogCategory::forClass(self::class),
                );
                return false;
            }
            if ($stopped) {
                break;
            }
        }

        return true;
    }

    /**
     * The first `$most` ids of a selection, in the selection's order and each once, whose file's
     * extension is in `$extensions`, or whose file has any extension when it is null, or null
     * when the read failed.
     *
     * One statement walks the selection through `json_each()` and stops at the `$most`th
     * match, so a dialog that counts or lists the first videos of a selection of the whole Media
     * table, whose first rows are music, reads them in a fraction of a second, where reading
     * every selected path in chunks of 500 took 2.2 to 2.4 seconds. `json_each()` leads the join,
     * so the files come in the selection's order. With `$liveOnly` false, a file the library no
     * longer holds counts too, for a caller that follows it to the file that replaced it.
     *
     * @param array<array-key, mixed> $ids
     * @param list<string>|null $extensions lower case, without dots
     * @return list<int>|null
     */
    public function firstIdsWithExtension(array $ids, ?array $extensions, int $most, bool $liveOnly = true): ?array
    {
        $parts = [];
        foreach ($ids as $id) {
            $id = Cast::toInt($id, 0);
            if ($id > 0) {
                $parts[] = $id;
            }
        }
        if ($parts === [] || $most < 1 || $extensions === []) {
            return [];
        }
        $names = new SqlPlaceholderAllocator('first');
        $bindings = [':ids' => ['[' . implode(',', $parts) . ']', SQLITE3_TEXT]];
        unset($parts);
        $conditions = $liveOnly ? ['mf.deleted_at IS NULL'] : [];
        if ($extensions !== null) {
            $in = [];
            foreach ($extensions as $extension) {
                $name = $names->next();
                $in[] = $name;
                $bindings[$name] = [strtolower($extension), SQLITE3_TEXT];
            }
            $conditions[] = 'LOWER(mf.file_extension) IN (' . implode(', ', $in) . ')';
        }

        $first = [];
        /* sql-identifier: the conditions are this method's own literals with bound placeholders */
        $read = $this->sqliteStatementRunner->fetchUntil(
            'SELECT mf.id FROM json_each(:ids) j CROSS JOIN media_files mf ON mf.id = j.value'
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions)),
            $bindings,
            'firstIdsWithExtension',
            static function (array $row) use (&$first, $most): bool {
                $id = RowCast::int($row['id'] ?? 0);
                $first[$id] = $id;

                return count($first) < $most;
            },
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? null : array_values($first);
    }

    /**
     * Streams live explicit ids with their paths for selection resolution.
     *
     * The ids are read in chunks of 500, each positive id once in the chunk of its first place,
     * and the list is walked as the chunks are read, so a reader that stops early, as Edit Tracks
     * does past its limit, never pays for a copy of a selection of the whole library.
     *
     * @param list<int> $ids
     * @param callable(int, string): bool $onFile
     */
    public function streamLiveFilesByIds(array $ids, callable $onFile): bool
    {
        $seen = [];
        $chunk = [];
        foreach ($ids as $id) {
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $chunk[] = $id;
            if (count($chunk) < 500) {
                continue;
            }
            $read = $this->streamLiveIdChunk($chunk, $onFile);
            if ($read !== null) {
                return $read;
            }
            $chunk = [];
        }

        return $chunk === [] ? true : $this->streamLiveIdChunk($chunk, $onFile) ?? true;
    }

    /**
     * Reads one chunk of {@see streamLiveFilesByIds()}: null when the reader wants more, true when
     * it stopped, and false when the read failed.
     *
     * @param non-empty-list<int> $chunk
     * @param callable(int, string): bool $onFile
     */
    private function streamLiveIdChunk(array $chunk, callable $onFile): ?bool
    {
        $stopped = false;
        /* sql-identifier: the chunk contains only positive integer ids from a typed list */
        $read = $this->sqliteStatementRunner->fetchUntil(
            'SELECT id, file_path FROM media_files WHERE deleted_at IS NULL AND id IN (' . implode(',', $chunk) . ')',
            [],
            'streamLiveFilesByIds',
            static function (array $row) use ($onFile, &$stopped): bool {
                if ($onFile(RowCast::int($row['id'] ?? 0), RowCast::string($row['file_path'] ?? '')) === false) {
                    $stopped = true;
                    return false;
                }
                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            $this->logger->error('streamLiveFilesByIds failed: ' . $read->getMessage(), LogCategory::forClass(self::class));
            return false;
        }

        return $stopped ? true : null;
    }

    /**
     * Everything the move and copy dialog needs to describe a folder selection: the exact
     * live-file count, the lexicographically first and last path, and a capped sample of paths,
     * answered from the index rather than by reading the rows.
     *
     * {@see streamLiveFilesByFolderPaths()} above makes the dialog bounded in memory, and it is
     * still linear in time, because counting a whole music library means handing every one of its rows to a PHP
     * callback one at a time. On a large music folder that took 1.35 s to produce three
     * numbers and 200 names. SQLite answers the same questions from
     * `idx_media_files_path_range` without materializing a row, in 100 ms for the aggregates and
     * 2.5 ms for the sample.
     *
     * `MIN` and `MAX` are how the caller gets the common parent directory exactly. For a
     * lexicographically ordered set the longest common prefix of the whole set equals the longest
     * common prefix of its smallest and largest member, so these two strings carry the answer for
     * a whole library. `file_path`'s b-trees are BINARY and PHP compares strings byte-wise, so
     * the two orderings agree and no case-folding creeps in on either side. See
     * {@see \App\Web\Services\PathActionPlanBuilder::commonAncestorOfPathRange()}.
     *
     * There is one `UNION ALL` branch per folder rather than one statement per folder. The
     * per-folder loop is what made a 30-folder selection an 11-second modal, pinned by
     * {@see \Tests\Unit\Web\Controllers\PathActionControllerTest::testFolderSelectionsResolveInAFixedNumberOfLookups},
     * so the whole chunk resolves in two statements. Each branch carries its own scope and is
     * planned on its own, which is the point, because the one-statement `GROUP BY file_path`
     * spelling would group on the scoped column and lose the seek past about 6 branches. See
     * {@see PathScopeCondition::valueRowChunks()}. Chunking is
     * {@see SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES}, which is 200 and comfortably under
     * SQLite's 500-term compound-select cap.
     *
     * Counts are per folder and the caller sums them, so the folders must not nest, because a
     * file under two of them would be counted twice. Both callers hand over the output of
     * {@see \App\Web\Services\PathActionPlanBuilder::minimalFolderRoots()}, which collapses a
     * nested selection to its outermost members.
     *
     * @param array<array-key, string> $folderPaths
     * @param int $sampleLimit Paths to keep per folder, clamped to at least one.
     * @return Result<array<string, array{count: int, minPath: string, maxPath: string, sample: list<string>}>>
     *         Keyed by normalized folder path. A folder holding no live files is present with a
     *         zero count, and the answer is empty only when no folder was asked about. A failed
     *         read is a database failure, because a folder it did not reach is not an empty one.
     */
    public function summarizeLiveFilesByFolderPaths(array $folderPaths, int $sampleLimit): Result
    {
        /** @var array<string, true> $unique */
        $unique = [];
        foreach ($folderPaths as $folderPath) {
            $normalized = PathNormalizer::normalize($folderPath);
            if ($normalized !== '') {
                $unique[$normalized] = true;
            }
        }
        $roots = array_keys($unique);

        /** @var array<string, array{count: int, minPath: string, maxPath: string, sample: list<string>}> $summary */
        $summary = [];
        foreach (array_chunk($roots, SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $chunk) {
            $aggregatesRead = $this->readScopeAggregates($chunk);
            $samplesRead = $aggregatesRead->isFailure() ? $aggregatesRead : $this->readScopeSamples($chunk, max(1, $sampleLimit));
            if ($aggregatesRead->isFailure() || $samplesRead->isFailure()) {
                return Result::databaseFailure('The files in the folders could not be counted.')
                    ->withCategory(LogCategory::forClass(self::class))
                    ->withCause($samplesRead);
            }
            $aggregates = $aggregatesRead->getValue();
            $samples = $samplesRead->getValue();
            foreach ($chunk as $root) {
                $aggregate = $aggregates[$root] ?? ['count' => 0, 'minPath' => '', 'maxPath' => ''];
                $summary[$root] = [
                    'count'   => $aggregate['count'],
                    'minPath' => $aggregate['minPath'],
                    'maxPath' => $aggregate['maxPath'],
                    'sample'  => $samples[$root] ?? [],
                ];
            }
        }

        return Result::successWithArray($summary, 'Summarized the live files in the folders.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The exact count and the two lexicographic extremes for one chunk of folders, keyed by
     * folder.
     *
     * `COUNT`, `MIN` and `MAX` ride the same range scan, so asking for all three at once costs
     * one pass rather than three.
     *
     * @param list<string> $roots
     * @return Result<array<string, array{count: int, minPath: string, maxPath: string}>>
     */
    private function readScopeAggregates(array $roots): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        [$scopes, $bindings] = $this->scopePredicates($roots, $allocator);
        $branches = [];
        foreach ($scopes as $index => $scopeSql) {
            $branches[] = sprintf(
                'SELECT %d AS root_ix, COUNT(*) AS n, MIN(file_path) AS lo, MAX(file_path) AS hi'
                . ' FROM media_files%s WHERE deleted_at IS NULL AND %s',
                $index,
                PathScopeCondition::LIVE_SCOPE_INDEX_HINT,
                $scopeSql,
            );
        }
        if ($branches === []) {
            return Result::successWithArray([]);
        }

        /* sql-identifier: each branch is built above from literals and bound scope placeholders */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            implode(' UNION ALL ', $branches),
            $bindings,
            'summarizeLiveFilesByFolderPaths aggregates',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure('summarizeLiveFilesByFolderPaths aggregates failed: ' . $fetchResult->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, array{count: int, minPath: string, maxPath: string}> $aggregates */
        $aggregates = [];
        foreach ($fetchResult->getValue() as $row) {
            $root = $roots[RowCast::int($row['root_ix'] ?? -1)] ?? null;
            if ($root === null) {
                continue;
            }
            $aggregates[$root] = [
                'count' => RowCast::int($row['n'] ?? 0),
                // MIN and MAX are NULL for a folder with no live files, and RowCast answers an
                // empty string.
                'minPath' => RowCast::string($row['lo'] ?? ''),
                'maxPath' => RowCast::string($row['hi'] ?? ''),
            ];
        }

        return Result::successWithArray($aggregates);
    }

    /**
     * The first $limit paths each folder's scan produces, keyed by folder.
     *
     * The `LIMIT` sits inside each branch's subquery and carries no `ORDER BY`, because the range
     * scan already delivers `file_path` order, so the limit short-circuits after $limit rows,
     * taking 2.5 ms on a 63k-file folder, where an explicit sort would first collect every row
     * in the subtree into a temp b-tree.
     *
     * @param list<string> $roots
     * @return Result<array<string, list<string>>>
     */
    private function readScopeSamples(array $roots, int $limit): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        // One placeholder is shared by every branch, because the cap is the same for all of
        // them.
        $limitName = $allocator->next();
        [$scopes, $bindings] = $this->scopePredicates($roots, $allocator);
        $bindings[$limitName] = [$limit, SQLITE3_INTEGER];
        $branches = [];
        foreach ($scopes as $index => $scopeSql) {
            $branches[] = sprintf(
                'SELECT %d AS root_ix, file_path FROM (SELECT file_path FROM media_files%s'
                . ' WHERE deleted_at IS NULL AND %s LIMIT %s)',
                $index,
                PathScopeCondition::LIVE_SCOPE_INDEX_HINT,
                $scopeSql,
                $limitName,
            );
        }
        if ($branches === []) {
            return Result::successWithArray([]);
        }

        /* sql-identifier: each branch is built above from literals and bound scope placeholders */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            implode(' UNION ALL ', $branches),
            $bindings,
            'summarizeLiveFilesByFolderPaths sample',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return Result::databaseFailure('summarizeLiveFilesByFolderPaths sample failed: ' . $fetchResult->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, list<string>> $samples */
        $samples = [];
        foreach ($fetchResult->getValue() as $row) {
            $root = $roots[RowCast::int($row['root_ix'] ?? -1)] ?? null;
            if ($root === null) {
                continue;
            }
            $samples[$root][] = RowCast::string($row['file_path'] ?? '');
        }

        return Result::successWithArray($samples);
    }

    /**
     * One scope predicate per folder, all drawing placeholders from the same allocator, because
     * they end up in one statement and their bind names must not collide.
     *
     * The keys are the folder's index in $roots, which is also the `root_ix` literal each branch
     * selects, so a returned row finds its folder again. That index is the only thing
     * interpolated into the SQL rather than bound, because it is a loop counter this method
     * produced rather than a value from a row or a caller, and it labels a branch rather than
     * being compared against one. It is the carve-out the query builder makes for validated
     * integer id lists. Every path, and the sample cap, is bound.
     *
     * @param list<string> $roots
     * @return array{0: array<int, string>, 1: array<string, array{0: int|float|string|null, 1: int}>}
     */
    private function scopePredicates(array $roots, SqlPlaceholderAllocator $allocator): array
    {
        $scopes = [];
        /** @var array<string, array{0: int|float|string|null, 1: int}> $bindings */
        $bindings = [];
        foreach ($roots as $index => $root) {
            $scope = PathScopeCondition::directoryFragment($root, $allocator);
            if ($scope === null) {
                // Unreachable, because the caller dropped every path that normalizes empty.
                continue;
            }
            $scopes[$index] = $scope->sql;
            $bindings += $scope->bindings;
        }

        return [$scopes, $bindings];
    }
}
