<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Files\LibraryOfPathSql;
use App\Library\Libraries\RetiredPathRows;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;

/**
 * The database half of a {@see MediaLocationMove}: what it would touch, what stands in its
 * way, and the rewrite itself.
 *
 * Every stored path at or under the old prefix gets the new prefix in place, so no row is
 * created or deleted and every `media_file_id` keeps its side tables.
 * {@see rewrite()} runs inside the caller's transaction. History stays as written: `jobs`
 * that ran or are running, `job_listed_files`, `job_files`, `job_logs`, `events` and
 * `media_file_events` record where something happened.
 */
class MediaLocationMoveRepository
{
    /**
     * The plain path columns the move rewrites, as `[table, column]`, a table of runtime.db named
     * with its `runtime.` prefix. {@see \App\Backup\BackupStaging} refuses a backup that holds a
     * path with a NUL byte in any of those of tabularr.db.
     */
    public const array PATH_COLUMNS = [
        ['media_files', 'file_path'],
        ['media_titles', 'title_path'],
        ['nfo_files', 'file_path'],
        ['plexmatch_files', 'folder_path'],
        ['media_file_trash_entries', 'trashed_path'],
        ['media_file_trash_entries', 'source_path'],
        ['media_file_trash_entries', 'library_root'],
        ['task_trash_copies', 'trash_path'],
        ['task_trash_copies', 'source_path'],
        ['task_trash_copies', 'original_path'],
        ['task_trash_copies', 'library_root'],
        ['library_paths', 'path'],
        ['staged_outputs', 'source_path'],
        ['staged_output_rejections', 'source_path'],
        ['media_file_shortened_names', 'file_path'],
        ['runtime.mediamanager_artist_folders', 'folder_path'],
        ['runtime.cache_mkvmerge_entries', 'path'],
    ];

    /** Runtime caches with a unique path, cleared under the new prefix before the rewrite. */
    private const array RUNTIME_UNIQUE_CACHES = [
        ['runtime.mediamanager_artist_folders', 'folder_path'],
        ['runtime.cache_mkvmerge_entries', 'path'],
    ];

    /**
     * JSON columns whose string values may name a media path, as `[table, key column, json column]`.
     * A schedule's options hold the same task options a preset does, such as a destination
     * folder, and the three tag columns hold filter rules, as a saved filter does.
     * {@see \App\Backup\BackupStaging} reads them too.
     */
    public const array JSON_COLUMNS = [
        ['schedules', 'id', 'target_paths_json'],
        ['schedules', 'id', 'options_json'],
        ['task_presets', 'id', 'options_json'],
        ['ui_presets', 'id', 'config_json'],
        ['staged_outputs', 'id', 'outputs_json'],
        ['staged_output_rejections', 'rowid', 'outputs_json'],
        ['tag_definitions', 'id', 'config_json'],
        ['tag_groups', 'id', 'join_filters_json'],
        ['tag_sync_connections', 'connection_id', 'filters_json'],
        ['scan_owed_work_items', 'id', 'detail'],
    ];

    /** How a rewritten JSON value is encoded, so the parts the move leaves keep their form. */
    public const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /** The characters Windows refuses in a file or folder name. */
    private const array WINDOWS_RESERVED = [':', '*', '?', '"', '<', '>', '|', '\\'];

    private const int WINDOWS_MAX_PATH = 260;

    /**
     * What a merged title's path starts with, before its id, while {@see withMergedTitlesAside()}
     * moves another title to its folder. No folder is called so, because every stored path is absolute.
     */
    private const string ASIDE = 'merged title ';

    /**
     * The index a live-file read under one folder names, the live path index, which holds the
     * range in path order without the deleted rows.
     */
    private const string LIVE_FILES_INDEX = 'idx_media_files_sort_file_path';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * Every library path row, active and retired, with its library.
     *
     * @return Result<list<array{id: int, library_id: int, path: string, active: bool}>>
     */
    public function libraryPaths(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, library_id, path, deleted_at FROM library_paths ORDER BY path',
            [],
            'libraryPaths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $paths = [];
        foreach ($rows->getValue() as $row) {
            $paths[] = [
                'id'         => RowCast::int($row['id'] ?? 0),
                'library_id' => RowCast::int($row['library_id'] ?? 0),
                'path'       => RowCast::string($row['path'] ?? ''),
                'active'     => ($row['deleted_at'] ?? null) === null,
            ];
        }

        return Result::successWithArray($paths, 'Library paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many rows of each store lie at or under `$prefix`, keyed `table.column`.
     *
     * @return Result<array<string, int>>
     */
    public function countUnder(string $prefix): Result
    {
        $counts = [];
        foreach (self::PATH_COLUMNS as [$table, $column]) {
            $count = $this->countRows($table, $column, $prefix, false);
            if ($count->isFailure()) {
                return $count;
            }
            $counts[$table . '.' . $column] = $count->getValue();
        }

        return Result::successWithArray($counts, 'Rows under the prefix counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows already standing at or under `$prefix` that would collide with a move of
     * `$movingFrom` into it: live files, titles, which are unique by path, and library paths in use.
     * A path that was removed from its library names nothing, so it holds no place.
     *
     * A title merged into a title that moves with the folder is no collision, because both are the
     * same title and the merged one only still has the folder the title came from. {@see rewrite()}
     * gives it the folder the move leaves. An empty `$movingFrom` counts every title.
     *
     * @return Result<array{live_files: int, titles: int, library_paths: int}>
     */
    public function conflictsUnder(string $prefix, string $movingFrom = ''): Result
    {
        $liveFiles = $this->countRows('media_files', 'file_path', $prefix, true);
        if ($liveFiles->isFailure()) {
            return $liveFiles;
        }
        $titles = $this->countRows('media_titles', 'title_path', $prefix, false);
        if ($titles->isFailure()) {
            return $titles;
        }
        $merged = $titles->getValue() === 0 ? Result::successWithArray([]) : $this->mergedTitlesOfTheMove($prefix, $movingFrom);
        if ($merged->isFailure()) {
            return $merged;
        }
        $libraryPaths = $this->countRows('library_paths', 'path', $prefix, true);
        if ($libraryPaths->isFailure()) {
            return $libraryPaths;
        }

        return Result::successWithArray([
            'live_files'    => $liveFiles->getValue(),
            'titles'        => $titles->getValue() - count($merged->getValue()),
            'library_paths' => $libraryPaths->getValue(),
        ], 'Conflicts under the prefix counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What stands at or under the new prefix of a change of media location, with the titles there
     * that hold no live file left out of the titles it counts, because such a title is in no move's
     * way, as each one is either left where it is or joins the title that moves to its folder.
     *
     * A title that holds no live file joins the title that moves to its folder when that title holds
     * a live file and neither of the two is merged, as a merge of a title whose files moved does, so
     * Split Apart can take it back. It stays where it is when no title moves to its folder, and it
     * refuses the move only when a title moves to its folder that it cannot join, because one folder
     * belongs to one title. A title merged into a title of the move is left out as in
     * {@see conflictsUnder()}. Live files and library paths refuse as there.
     *
     * @return Result<array{live_files: int, titles: int, library_paths: int, joins: array<int, int>, examples: list<string>}>
     *         `joins` holds the id of the title each joining title joins, by its own id, and `examples`
     *         up to `$limit` of what refuses the move, library paths first, then titles, then live files.
     */
    public function standingAtALocation(string $newPrefix, string $oldPrefix, int $limit): Result
    {
        $counted = $this->conflictsUnder($newPrefix, $oldPrefix);
        if ($counted->isFailure()) {
            return $counted;
        }
        $counts = $counted->getValue();
        $standing = $this->titlesWithoutAFileAt($newPrefix, $oldPrefix);
        if ($standing->isFailure()) {
            return $standing;
        }
        $joins = [];
        $leftOut = 0;
        $leftOutPaths = [];
        foreach ($standing->getValue() as $title) {
            if ($title['joins'] !== null) {
                $joins[$title['id']] = $title['joins'];
            }
            if ($title['joins'] !== null || !$title['blocks']) {
                $leftOut++;
                $leftOutPaths[$title['path']] = true;
            }
        }
        $counts['titles'] = max(0, $counts['titles'] - $leftOut);
        $examples = [];
        if ($counts['live_files'] > 0 || $counts['titles'] > 0 || $counts['library_paths'] > 0) {
            $listed = $this->conflictExamples($newPrefix, $limit + count($leftOutPaths), $oldPrefix);
            if ($listed->isFailure()) {
                return $listed;
            }
            $examples = array_slice(array_values(array_filter(
                $listed->getValue(),
                static fn(string $path): bool => !isset($leftOutPaths[$path]),
            )), 0, $limit);
        }

        return Result::successWithArray([...$counts, 'joins' => $joins, 'examples' => $examples], 'What stands at the new location read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each title at or under `$newPrefix` that holds no live file and is not merged into a title of
     * the move, with the title it joins, or null, and whether it stands in the way of a title that
     * moves to its folder and that it cannot join.
     *
     * @return Result<list<array{id: int, path: string, joins: int|null, blocks: bool}>>
     */
    private function titlesWithoutAFileAt(string $newPrefix, string $oldPrefix): Result
    {
        $merged = $this->mergedTitlesOfTheMove($newPrefix, $oldPrefix);
        if ($merged->isFailure()) {
            return $merged;
        }
        [$lo, $hi] = PathNormalizer::prefixRange($newPrefix);
        $mergedIds = $merged->getValue();
        $titles = [];
        // Streamed, because a library moved away by hand leaves every one of its titles here without a file.
        $read = $this->runner->fetchUntil(
            'SELECT t.id, t.title_path, t.merged_into_id, k.id AS kept_id, k.merged_into_id AS kept_merged_into,
                    EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                             WHERE mi.media_title_id = k.id AND mf.deleted_at IS NULL) AS kept_live
               FROM media_titles t
               LEFT JOIN media_titles k ON k.title_path = :old || substr(t.title_path, length(:prefix) + 1)
              WHERE (t.title_path = :prefix OR (t.title_path >= :lo AND t.title_path < :hi))
                AND NOT EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                                 WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL)
              ORDER BY t.title_path',
            [':prefix' => [$newPrefix, SQLITE3_TEXT], ':old' => [$oldPrefix, SQLITE3_TEXT], ':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'titlesWithoutAFileAt',
            static function (array $row) use (&$titles, $mergedIds): bool {
                $id = RowCast::int($row['id'] ?? 0);
                if (isset($mergedIds[$id])) {
                    return true;
                }
                $keptId = RowCast::nullableInt($row['kept_id'] ?? null);
                $joins = $keptId !== null
                    && RowCast::nullableInt($row['merged_into_id'] ?? null) === null
                    && RowCast::nullableInt($row['kept_merged_into'] ?? null) === null
                    && RowCast::int($row['kept_live'] ?? 0) === 1;
                $titles[] = [
                    'id'     => $id,
                    'path'   => RowCast::string($row['title_path'] ?? ''),
                    'joins'  => $joins ? $keptId : null,
                    'blocks' => $keptId !== null && !$joins,
                ];

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray($titles, '', LogLevel::Debug);
    }

    /**
     * Up to `$limit` of the rows {@see conflictsUnder()} counts for the same move, library paths
     * first, then titles, then live files, so a refusal can name what stands in the way.
     *
     * @return Result<list<string>>
     */
    public function conflictExamples(string $prefix, int $limit, string $movingFrom = ''): Result
    {
        $merged = $this->mergedTitlesOfTheMove($prefix, $movingFrom);
        if ($merged->isFailure()) {
            return $merged;
        }
        $leftOut = array_fill_keys($merged->getValue(), true);
        [$lo, $hi] = PathNormalizer::prefixRange($prefix);
        $examples = [];
        foreach ([['library_paths', 'path', true], ['media_titles', 'title_path', false], ['media_files', 'file_path', true]] as [$table, $column, $liveOnly]) {
            $name = SqlIdentifier::quote($column);
            $rows = $this->runner->fetchAll(
                'SELECT ' . $name . ' AS path FROM ' . SqlIdentifier::quote($table)
                . ' WHERE (' . $name . ' = :prefix OR (' . $name . ' >= :lo AND ' . $name . ' < :hi))'
                . ($liveOnly ? ' AND deleted_at IS NULL' : '')
                . ' ORDER BY ' . $name . ' LIMIT :limit',
                [':prefix' => [$prefix, SQLITE3_TEXT], ':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT], ':limit' => [$limit + count($leftOut), SQLITE3_INTEGER]],
                'conflictExamples ' . $table,
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $path = RowCast::string($row['path'] ?? '');
                if ($table !== 'media_titles' || !isset($leftOut[$path])) {
                    $examples[] = $path;
                }
            }
            if (count($examples) >= $limit) {
                break;
            }
        }

        return Result::successWithArray(array_slice($examples, 0, $limit), 'Conflicting paths listed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folder of each title at or under `$prefix` that is merged into a title which moves with
     * the folder `$movingFrom`, by the merged title's id. The title it is merged into is followed
     * through every later merge to the one kept in the end, whose folder is `$movingFrom`, lies in
     * it, as an album in its artist's folder does, or holds it, as a title folder holds its season
     * folder.
     *
     * @return Result<array<int, string>>
     */
    private function mergedTitlesOfTheMove(string $prefix, string $movingFrom): Result
    {
        if ($movingFrom === '') {
            return Result::successWithArray([], 'No folder moves.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        [$lo, $hi] = PathNormalizer::prefixRange($prefix);
        $rows = $this->runner->fetchAll(
            'WITH RECURSIVE standing(id, path, into_id) AS (
                 SELECT id, title_path, merged_into_id FROM media_titles
                  WHERE title_path = :prefix AND merged_into_id IS NOT NULL
                 UNION
                 SELECT id, title_path, merged_into_id FROM media_titles
                  WHERE title_path >= :lo AND title_path < :hi AND merged_into_id IS NOT NULL
                 UNION
                 SELECT s.id, s.path, t.merged_into_id FROM standing s CROSS JOIN media_titles t ON t.id = s.into_id
                  WHERE t.merged_into_id IS NOT NULL
             )
             SELECT s.id, s.path, kept.title_path AS kept_path
               FROM standing s CROSS JOIN media_titles kept ON kept.id = s.into_id
              WHERE kept.merged_into_id IS NULL
              ORDER BY s.id',
            [':prefix' => [$prefix, SQLITE3_TEXT], ':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'mergedTitlesOfTheMove',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $merged = [];
        foreach ($rows->getValue() as $row) {
            $keptPath = RowCast::string($row['kept_path'] ?? '');
            if (PathNormalizer::isDescendantOrSelf($keptPath, $movingFrom) || PathNormalizer::isDescendantOrSelf($movingFrom, $keptPath)) {
                $merged[RowCast::int($row['id'] ?? 0)] = RowCast::string($row['path'] ?? '');
            }
        }

        return Result::successWithArray($merged, 'Merged titles at the new folder read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs `$write`, which moves titles from `$oldFolder` to `$newFolder`, with the merged titles
     * that stand at the new folder out of its way, and gives each of them the folder the title it
     * is merged into leaves.
     *
     * A folder can belong to one title, so the two trade folders. The folder left is free, because
     * everything in it moves, and it held the same files, so a file that comes back there splits
     * the merge as it does for any merged title, while a library scan of the new folder does not.
     * The Title History gets one row for each merged title, which names the folder it had, and
     * `$cause` when one is given. The caller holds the write transaction.
     *
     * @template T
     * @param callable(): Result<T> $write
     * @return Result<T>
     */
    public function withMergedTitlesAside(string $oldFolder, string $newFolder, callable $write, ?TitleChangeCause $cause = null): Result
    {
        if ($cause !== null) {
            return TitleHistory::recordOn($this->runner, $cause, fn(): Result => $this->withMergedTitlesAside($oldFolder, $newFolder, $write));
        }
        $merged = $this->mergedTitlesOfTheMove($newFolder, $oldFolder);
        if ($merged->isFailure()) {
            return $merged;
        }
        foreach (array_keys($merged->getValue()) as $titleId) {
            $aside = $this->setTitlePath($titleId, self::ASIDE . $titleId);
            if ($aside->isFailure()) {
                return $aside;
            }
        }
        $written = $write();
        if ($written->isFailure()) {
            return $written;
        }
        foreach ($merged->getValue() as $titleId => $path) {
            $placed = $this->setTitlePath($titleId, $oldFolder . substr($path, strlen($newFolder)));
            if ($placed->isFailure()) {
                return $placed;
            }
            // The trigger wrote a row for each of the two writes, and the second names no folder.
            $named = $this->runner->execute(
                'DELETE FROM media_title_events WHERE media_title_id = :id AND action = 1 AND value = :aside',
                [':id' => [$titleId, SQLITE3_INTEGER], ':aside' => [self::ASIDE . $titleId, SQLITE3_TEXT]],
                'withMergedTitlesAside event',
                LogCategory::forClass(self::class),
            );
            if ($named->isFailure()) {
                return $named;
            }
        }

        return $written;
    }

    /** @return Result<int> */
    private function setTitlePath(int $titleId, string $path): Result
    {
        return $this->runner->execute(
            'UPDATE media_titles SET title_path = :path WHERE id = :id',
            [':path' => [$path, SQLITE3_TEXT], ':id' => [$titleId, SQLITE3_INTEGER]],
            'setTitlePath',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The id of the title kept in the end for each of these folders that a merged title has, by
     * the folder.
     *
     * @param list<string> $folders
     * @return Result<array<string, int>>
     */
    public function keptTitlesOfMergedAt(array $folders): Result
    {
        $json = Json::encodeStored($folders);
        if ($folders === [] || $json === null) {
            return Result::successWithArray([], 'No folder was asked about.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        // The CROSS JOINs start from the few folders asked about. A plain JOIN let SQLite read every
        // title and look each up among those folders, on every library scan.
        $rows = $this->runner->fetchAll(
            'WITH RECURSIVE standing(path, into_id) AS (
                 SELECT title_path, merged_into_id FROM media_titles
                  WHERE title_path IN (SELECT value FROM json_each(:folders)) AND merged_into_id IS NOT NULL
                 UNION
                 SELECT s.path, t.merged_into_id FROM standing s CROSS JOIN media_titles t ON t.id = s.into_id
                  WHERE t.merged_into_id IS NOT NULL
             )
             SELECT s.path, kept.id FROM standing s CROSS JOIN media_titles kept ON kept.id = s.into_id
              WHERE kept.merged_into_id IS NULL',
            [':folders' => [$json, SQLITE3_TEXT]],
            'keptTitlesOfMergedAt',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $kept = [];
        foreach ($rows->getValue() as $row) {
            $kept[RowCast::string($row['path'] ?? '')] = RowCast::int($row['id'] ?? 0);
        }

        return Result::successWithArray($kept, 'Titles kept in the end read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The saved strings that name the old location without being a path, such as the path
     * pattern `#^/media/library/Music#`, which the move leaves as written. A regular
     * expression is the user's own code, so the preview names it rather than the move
     * guessing how to rewrite it.
     *
     * @return Result<list<string>>
     */
    public function patternsNaming(MediaLocationMove $move): Result
    {
        $patterns = [];
        foreach ([...self::JSON_COLUMNS, ['app_settings', 'setting_key', 'setting_value']] as [$table, , $jsonColumn]) {
            $rows = $this->runner->fetchAll(
                'SELECT ' . SqlIdentifier::quote($jsonColumn) . ' AS document FROM ' . SqlIdentifier::quote($table),
                [],
                'patternsNaming ' . $table,
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $document = RowCast::string($row['document'] ?? '');
                $error = null;
                $decoded = trim($document) === '' ? null : Json::decodeStored($document, $error);
                self::collectPatterns($error === null && $decoded !== null ? $decoded : $document, $move, $patterns);
            }
        }

        return Result::successWithArray(array_values(array_unique($patterns)), 'Path patterns naming the old location listed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds every string inside `$value` that names the old location and does not move with
     * it. Backslashes are dropped before the test, so an escaped `\/media\/library` counts,
     * and so does a pattern delimited by slashes, which reads as an absolute path.
     *
     * @param list<string> $patterns
     */
    private static function collectPatterns(mixed $value, MediaLocationMove $move, array &$patterns): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::collectPatterns($item, $move, $patterns);
            }

            return;
        }
        if (!is_string($value) || (PathNormalizer::isAbsolute($value) && $move->rewriteStored($value) !== null)) {
            return;
        }
        if (preg_match('#' . preg_quote($move->oldPrefix, '#') . '(?=$|[/$)|])#', str_replace('\\', '', $value)) === 1) {
            $patterns[] = $value;
        }
    }

    /**
     * How many live files lie at or under `$prefix`, a path in {@see PathNormalizer::normalize()} form.
     *
     * @return Result<int>
     */
    public function liveFilesUnder(string $prefix): Result
    {
        return $this->countRows('media_files', 'file_path', $prefix, true);
    }

    /**
     * Up to `$limit` live files under `$directory`, spread evenly through it in path order.
     *
     * @return Result<list<array{path: string, size: int, mtime: int}>>
     */
    public function sampleLiveFiles(string $directory, int $limit): Result
    {
        $total = $this->countRows('media_files', 'file_path', $directory, true);
        if ($total->isFailure()) {
            return $total;
        }
        if ($total->getValue() === 0 || $limit <= 0) {
            return Result::successWithArray([], 'No live files to sample.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        [$lo, $hi] = PathNormalizer::prefixRange($directory);
        $rows = $this->runner->fetchAll(
            'SELECT file_path, file_size, file_mtime FROM (
                 SELECT file_path, file_size, file_mtime, row_number() OVER (ORDER BY file_path) AS position
                   FROM media_files INDEXED BY ' . SqlIdentifier::quote(self::LIVE_FILES_INDEX) . '
                  WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi
             ) WHERE (position - 1) % :step = 0
             LIMIT :limit',
            [
                ':lo'    => [$lo, SQLITE3_TEXT],
                ':hi'    => [$hi, SQLITE3_TEXT],
                ':step'  => [max(1, intdiv($total->getValue(), $limit)), SQLITE3_INTEGER],
                ':limit' => [$limit, SQLITE3_INTEGER],
            ],
            'sampleLiveFiles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $sample = [];
        foreach ($rows->getValue() as $row) {
            $sample[] = [
                'path'  => RowCast::string($row['file_path'] ?? ''),
                'size'  => RowCast::int($row['file_size'] ?? 0),
                'mtime' => RowCast::int($row['file_mtime'] ?? 0),
            ];
        }

        return Result::successWithArray($sample, 'Live files sampled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live files that a Windows filesystem under the new prefix cannot hold as they are:
     * paths of 260 characters or more after the move, and names with a character Windows
     * reserves. With `$countCasePairs`, also the paths that differ from another only in case.
     *
     * @return Result<array{long_paths: int, longest: int, reserved_names: int, case_pairs: int}>
     */
    public function windowsHazards(MediaLocationMove $move, bool $countCasePairs): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange($move->oldPrefix);
        $range = [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]];
        $growth = mb_strlen($move->newPrefix, 'UTF-8') - mb_strlen($move->oldPrefix, 'UTF-8');

        $lengths = $this->runner->fetchOne(
            'SELECT COUNT(CASE WHEN length(file_path) + :growth >= :max_path THEN 1 END) AS long_paths,
                    COALESCE(MAX(length(file_path)) + :growth, 0) AS longest
               FROM media_files INDEXED BY ' . SqlIdentifier::quote(self::LIVE_FILES_INDEX) . '
              WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi',
            $range + [':growth' => [$growth, SQLITE3_INTEGER], ':max_path' => [self::WINDOWS_MAX_PATH, SQLITE3_INTEGER]],
            'windowsHazards lengths',
            LogCategory::forClass(self::class),
        );
        if ($lengths->isFailure()) {
            return $lengths;
        }

        $reservedTests = [];
        $reservedBindings = [];
        foreach (self::WINDOWS_RESERVED as $index => $character) {
            $reservedTests[] = 'instr(substr(file_path, :tail), :reserved' . $index . ') > 0';
            $reservedBindings[':reserved' . $index] = [$character, SQLITE3_TEXT];
        }
        $reserved = $this->runner->fetchScalarInt(
            /* sql-identifier: the tests name only bound placeholders built from WINDOWS_RESERVED indexes */
            'SELECT COUNT(*) FROM media_files INDEXED BY ' . SqlIdentifier::quote(self::LIVE_FILES_INDEX) . '
              WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi
                AND (' . implode(' OR ', $reservedTests) . ')',
            $range + $reservedBindings + [':tail' => [$move->tailStart(), SQLITE3_INTEGER]],
            'windowsHazards reserved names',
            LogCategory::forClass(self::class),
        );
        if ($reserved->isFailure()) {
            return $reserved;
        }

        $casePairs = 0;
        if ($countCasePairs) {
            $pairs = $this->runner->fetchScalarInt(
                'SELECT COUNT(*) FROM (
                     SELECT lower(file_path) FROM media_files INDEXED BY ' . SqlIdentifier::quote(self::LIVE_FILES_INDEX) . '
                      WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi
                      GROUP BY lower(file_path) HAVING COUNT(*) > 1
                 )',
                $range,
                'windowsHazards case pairs',
                LogCategory::forClass(self::class),
            );
            if ($pairs->isFailure()) {
                return $pairs;
            }
            $casePairs = $pairs->getValue();
        }

        $row = $lengths->getValue() ?? [];

        return Result::successWithArray([
            'long_paths'     => RowCast::int($row['long_paths'] ?? 0),
            'longest'        => RowCast::int($row['longest'] ?? 0),
            'reserved_names' => $reserved->getValue(),
            'case_pairs'     => $casePairs,
        ], 'Windows hazards counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Rewrites every stored path the move covers and returns the rows changed per store,
     * keyed `table.column`. It runs inside the caller's transaction and assumes the caller
     * refused a move whose new prefix already holds files, titles or library paths, as
     * {@see conflictsUnder()} counts them.
     *
     * A job still queued has not run, so its targets, options and plan move too. Queued jobs
     * of `$runningJobId`'s own task keep theirs, because a second move queued behind this one
     * names the location it was asked to move.
     *
     * Every caller is a run of Tabularr: a task that renamed a title folder, a task that follows a
     * folder Sonarr or Radarr moved, or a move of a media location. So each title folder it moves
     * names that run on its Title History row, `$runningJobId` when it is given and the run of this
     * process otherwise, and the row says Tabularr with no run outside one.
     *
     * @return Result<array<string, int>>
     */
    public function rewrite(MediaLocationMove $move, ?int $runningJobId = null): Result
    {
        $cause = $runningJobId !== null && $runningJobId > 0 ? TitleChangeCause::task($runningJobId) : TitleChangeCause::tabularr();

        return TitleHistory::recordOn(
            $this->runner,
            $cause,
            fn(): Result => $this->withMergedTitlesAside($move->oldPrefix, $move->newPrefix, fn(): Result => $this->rewriteAll($move, $runningJobId)),
        );
    }

    /**
     * The rewrite {@see rewrite()} names its run on.
     *
     * @return Result<array<string, int>>
     */
    private function rewriteAll(MediaLocationMove $move, ?int $runningJobId): Result
    {
        foreach (self::RUNTIME_UNIQUE_CACHES as [$table, $column]) {
            $cleared = $this->deleteUnder($table, $column, $move->newPrefix);
            if ($cleared->isFailure()) {
                return $cleared;
            }
        }

        $nfo = $this->deleteNfoUnder($move->newPrefix);
        if ($nfo->isFailure()) {
            return $nfo;
        }
        $plexmatch = $this->deleteUnder('plexmatch_files', 'folder_path', $move->newPrefix);
        if ($plexmatch->isFailure()) {
            return $plexmatch;
        }

        $counts = [];
        foreach (self::PATH_COLUMNS as [$table, $column]) {
            $changed = $this->rewriteColumn($table, $column, $move);
            if ($changed->isFailure()) {
                return $changed;
            }
            $counts[$table . '.' . $column] = $changed->getValue();
        }

        $folded = $this->foldRemovedPathsUnder($move->newPrefix);
        if ($folded->isFailure()) {
            return $folded;
        }

        foreach (self::JSON_COLUMNS as [$table, $keyColumn, $jsonColumn]) {
            $changed = $this->rewriteJsonColumn($table, $keyColumn, $jsonColumn, $move);
            if ($changed->isFailure()) {
                return $changed;
            }
            $counts[$table . '.' . $jsonColumn] = $changed->getValue();
        }

        $tokens = $this->rewriteTokenMappings($move);
        if ($tokens->isFailure()) {
            return $tokens;
        }
        $counts['api_tokens.path_mappings_json'] = $tokens->getValue();

        $queued = $this->rewriteQueuedJobs($move, $runningJobId);
        if ($queued->isFailure()) {
            return $queued;
        }
        $counts['jobs.queued'] = $queued->getValue();

        // The folders waiting scans owe and the title folders the owed work names move as the
        // queued jobs' targets do. A row that would name a folder the same waiting scan or reason
        // owes already replaces it, because both ask for the same folder.
        foreach ([['scan_owed_folders', 'folder'], ['scan_owed_work_items', 'subject_path']] as [$table, $column]) {
            $owed = $this->rewriteColumn($table, $column, $move, 'OR REPLACE');
            if ($owed->isFailure()) {
                return $owed;
            }
            $counts[$table . '.' . $column] = $owed->getValue();
        }

        $probes = $this->deleteUnder('runtime.directory_write_probes', 'path', $move->oldPrefix);
        if ($probes->isFailure()) {
            return $probes;
        }
        $counts['runtime.directory_write_probes.path'] = $probes->getValue();

        return Result::successWithArray($counts, 'Stored paths moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Leaves each library one row of every path at or under `$prefix`, where a moved row came to a
     * path that was removed from the same library before. The row in use stays, or the newest where
     * none is, and the removed ones are folded into it as a save of the library folds them, see
     * {@see RetiredPathRows::fold()}.
     *
     * @return Result<null>
     */
    private function foldRemovedPathsUnder(string $prefix): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange($prefix);
        $rows = $this->runner->fetchAll(
            'SELECT id, library_id, path FROM library_paths
              WHERE path = :prefix OR (path >= :lo AND path < :hi)
              ORDER BY deleted_at IS NOT NULL, id DESC',
            [':prefix' => [$prefix, SQLITE3_TEXT], ':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'foldRemovedPathsUnder',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $idsByPath = [];
        $paths = [];
        foreach ($rows->getValue() as $row) {
            $path = RowCast::string($row['path'] ?? '');
            $key = RowCast::int($row['library_id'] ?? 0) . ' ' . RetiredPathRows::key($path);
            $paths[$key] ??= $path;
            $idsByPath[$key][] = RowCast::int($row['id'] ?? 0);
        }
        foreach ($idsByPath as $key => $ids) {
            $folded = RetiredPathRows::fold($this->runner, $this->logger, $ids[0], array_slice($ids, 1), $paths[$key]);
            if ($folded->isFailure()) {
                return $folded;
            }
        }

        return Result::success('Each library holds one row of a path.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives each live file at or under `$prefix` the library whose folder holds its path now, and
     * returns how many changed. A title that follows its folder into the folder of another library
     * needs it, because {@see rewrite()} keeps each file's library and a scan finds the files at
     * their paths already. A move of whole library folders leaves it to the library save, which
     * recomputes every file under the paths it changed.
     *
     * @return Result<int>
     */
    public function settleLibrariesUnder(string $prefix): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange($prefix);
        $library = LibraryOfPathSql::libraryIdOf('media_files.file_path');

        return $this->runner->execute(
            /* sql-identifier: $library is LibraryOfPathSql's own subquery over the bare column */
            'UPDATE media_files SET library_id = ' . $library
            . ' WHERE deleted_at IS NULL AND file_path >= :lo AND file_path < :hi AND library_id IS NOT ' . $library,
            [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'settleLibrariesUnder',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Moves the targets, options, watched files, and plan of every queued job, except those of the running
     * move's own task, and returns how many jobs changed. The status is the engine's `queued`
     * value, spelled out here because this layer cannot name the task engine.
     *
     * @return Result<int>
     */
    private function rewriteQueuedJobs(MediaLocationMove $move, ?int $runningJobId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT id, options_json, target_paths_json, watched_files_json, plan_json FROM jobs LEFT JOIN job_inputs ON job_id = id WHERE status = 'queued'"
            . " AND task_key <> COALESCE((SELECT task_key FROM jobs WHERE id = :running), '')",
            [':running' => [$runningJobId ?? 0, SQLITE3_INTEGER]],
            'rewriteQueuedJobs read',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $changed = 0;
        foreach ($rows->getValue() as $row) {
            $changedHere = false;
            foreach (['jobs' => ['options_json'], 'job_inputs' => ['target_paths_json', 'watched_files_json', 'plan_json']] as $table => $columns) {
                $bindings = [':id' => [RowCast::int($row['id'] ?? 0), SQLITE3_INTEGER]];
                $assignments = [];
                foreach ($columns as $column) {
                    $encoded = self::movedDocument(RowCast::string($row[$column] ?? ''), $move);
                    if ($encoded->isFailure()) {
                        return $encoded;
                    }
                    if ($encoded->getValue() !== '') {
                        $assignments[] = SqlIdentifier::quote($column) . ' = :' . $column;
                        $bindings[':' . $column] = [$encoded->getValue(), SQLITE3_TEXT];
                    }
                }
                if ($assignments === []) {
                    continue;
                }
                $write = $this->runner->execute(
                    /* sql-identifier: the table and each assignment's column are the fixed names above */
                    'UPDATE ' . SqlIdentifier::quote($table) . ' SET ' . implode(', ', $assignments) . ' WHERE ' . ($table === 'jobs' ? 'id' : 'job_id') . ' = :id',
                    $bindings,
                    'rewriteQueuedJobs write',
                    LogCategory::forClass(self::class),
                );
                if ($write->isFailure()) {
                    return $write;
                }
                $changedHere = true;
            }
            if (!$changedHere) {
                continue;
            }
            $changed++;
        }
        $entries = $this->rewriteQueuedPlanEntries($move, $runningJobId);

        return $entries->isFailure() ? $entries : Result::successWithInt($changed, 'Queued jobs moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Moves the entries of the plans of the same queued jobs, which are rows of `job_plan_entries`, a
     * page at a time, with the keys each row is looked up by.
     *
     * @return Result<int> how many entries changed
     */
    private function rewriteQueuedPlanEntries(MediaLocationMove $move, ?int $runningJobId): Result
    {
        $changed = 0;
        $after = [0, -1];
        do {
            $rows = $this->runner->fetchAll(
                "SELECT e.job_id, e.seq, e.to_folder_key, e.entry_json FROM job_plan_entries e JOIN jobs j ON j.id = e.job_id
                  WHERE j.status = 'queued' AND j.task_key <> COALESCE((SELECT task_key FROM jobs WHERE id = :running), '')
                    AND (e.job_id, e.seq) > (:job, :seq)
                  ORDER BY e.job_id, e.seq LIMIT 1000",
                [':running' => [$runningJobId ?? 0, SQLITE3_INTEGER], ':job' => [$after[0], SQLITE3_INTEGER], ':seq' => [$after[1], SQLITE3_INTEGER]],
                'rewriteQueuedPlanEntries read',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $after = [RowCast::int($row['job_id'] ?? 0), RowCast::int($row['seq'] ?? 0)];
                $encoded = self::movedDocument(RowCast::string($row['entry_json'] ?? ''), $move);
                if ($encoded->isFailure()) {
                    return $encoded;
                }
                if ($encoded->getValue() === '') {
                    continue;
                }
                $entry = Json::decodeArrayOrEmpty($encoded->getValue());
                $folderKey = RowCast::nullableString($row['to_folder_key'] ?? null);
                $folderKey = $folderKey === null ? null : ($move->rewriteKey($folderKey) ?? $folderKey);
                $write = $this->runner->execute(
                    'UPDATE job_plan_entries SET entry_json = :entry, path_key = :path, to_folder_key = :to WHERE job_id = :job AND seq = :seq',
                    [
                        ':entry' => [$encoded->getValue(), SQLITE3_TEXT],
                        ':path' => [PathNormalizer::onDiskKey(Cast::toString($entry['path'] ?? '')), SQLITE3_TEXT],
                        ':to' => [$folderKey, $folderKey === null ? SQLITE3_NULL : SQLITE3_TEXT],
                        ':job' => [$after[0], SQLITE3_INTEGER],
                        ':seq' => [$after[1], SQLITE3_INTEGER],
                    ],
                    'rewriteQueuedPlanEntries write',
                    LogCategory::forClass(self::class),
                );
                if ($write->isFailure()) {
                    return $write;
                }
                $changed++;
            }
        } while (count($rows->getValue()) === 1000);

        return Result::successWithInt($changed, 'Queued plan entries moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Counts the rows of one column at or under `$prefix`, without the deleted ones when
     * `$liveOnly`, which a `media_files` read takes from {@see LIVE_FILES_INDEX}.
     *
     * @return Result<int>
     */
    private function countRows(string $table, string $column, string $prefix, bool $liveOnly): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange($prefix);
        $name = SqlIdentifier::quote($column);

        $source = SqlIdentifier::quote($table) . ($liveOnly && $table === 'media_files' ? ' INDEXED BY ' . SqlIdentifier::quote(self::LIVE_FILES_INDEX) : '');

        return $this->runner->fetchScalarInt(
            /* sql-identifier: $source joins SqlIdentifier::quote() of the table and of LIVE_FILES_INDEX */
            'SELECT (SELECT COUNT(*) FROM ' . $source . ' WHERE ' . $name . ' = :prefix'
            . ($liveOnly ? ' AND deleted_at IS NULL' : '') . ')'
            . ' + (SELECT COUNT(*) FROM ' . $source . ' WHERE ' . $name . ' >= :lo AND ' . $name . ' < :hi'
            . ($liveOnly ? ' AND deleted_at IS NULL' : '') . ')',
            [':prefix' => [$prefix, SQLITE3_TEXT], ':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'countRows ' . $table,
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Rewrites one path column, the prefix itself and then the range under it, as two
     * statements so each one seeks the column's index. `$onConflict` is `OR REPLACE` for a column
     * a unique key holds, where a moved row takes the place of the row it would duplicate.
     *
     * @param ''|'OR REPLACE' $onConflict
     * @return Result<int>
     */
    private function rewriteColumn(string $table, string $column, MediaLocationMove $move, string $onConflict = ''): Result
    {
        $name = SqlIdentifier::quote($column);
        $update = $onConflict === 'OR REPLACE' ? 'UPDATE OR REPLACE ' : 'UPDATE ';
        $exact = $this->runner->execute(
            /* sql-identifier: the table and column are quoted names, the conflict clause one literal */
            $update . SqlIdentifier::quote($table) . ' SET ' . $name . ' = :new WHERE ' . $name . ' = :old',
            [':new' => [$move->newPrefix, SQLITE3_TEXT], ':old' => [$move->oldPrefix, SQLITE3_TEXT]],
            'rewriteColumn exact ' . $table,
            LogCategory::forClass(self::class),
        );
        if ($exact->isFailure()) {
            return $exact;
        }

        [$lo, $hi] = PathNormalizer::prefixRange($move->oldPrefix);
        $range = $this->runner->execute(
            /* sql-identifier: the table and column are quoted names, the conflict clause one literal */
            $update . SqlIdentifier::quote($table) . ' SET ' . $name . ' = :new || substr(' . $name . ', :tail)'
            . ' WHERE ' . $name . ' >= :lo AND ' . $name . ' < :hi',
            [
                ':new'  => [$move->newPrefix, SQLITE3_TEXT],
                ':tail' => [$move->tailStart(), SQLITE3_INTEGER],
                ':lo'   => [$lo, SQLITE3_TEXT],
                ':hi'   => [$hi, SQLITE3_TEXT],
            ],
            'rewriteColumn range ' . $table,
            LogCategory::forClass(self::class),
        );
        if ($range->isFailure()) {
            return $range;
        }

        return Result::successWithInt($exact->getValue() + $range->getValue(), 'Column rewritten.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Rewrites every string inside one JSON column that names a path the move covers. These
     * tables hold presets and schedules, a few dozen rows, so they are read whole.
     *
     * @return Result<int>
     */
    private function rewriteJsonColumn(string $table, string $keyColumn, string $jsonColumn, MediaLocationMove $move): Result
    {
        $key = SqlIdentifier::quote($keyColumn);
        $json = SqlIdentifier::quote($jsonColumn);
        $rows = $this->runner->fetchAll(
            'SELECT ' . $key . ' AS row_key, ' . $json . ' AS document FROM ' . SqlIdentifier::quote($table),
            [],
            'rewriteJsonColumn read ' . $table,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $changed = 0;
        foreach ($rows->getValue() as $row) {
            $encodedResult = self::movedDocument(RowCast::string($row['document'] ?? ''), $move);
            if ($encodedResult->isFailure()) {
                return $encodedResult;
            }
            $encoded = $encodedResult->getValue();
            if ($encoded === '') {
                continue;
            }
            $write = $this->runner->execute(
                'UPDATE ' . SqlIdentifier::quote($table) . ' SET ' . $json . ' = :document WHERE ' . $key . ' = :row_key',
                [':document' => [$encoded, SQLITE3_TEXT], ':row_key' => [RowCast::int($row['row_key'] ?? 0), SQLITE3_INTEGER]],
                'rewriteJsonColumn write ' . $table,
                LogCategory::forClass(self::class),
            );
            if ($write->isFailure()) {
                return $write;
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'JSON column rewritten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A JSON document with every string the move covers rewritten, or '' when it names no such
     * path or is no JSON array or object. Objects decode as objects, so an empty `{}` elsewhere
     * in the document is written back as `{}` and not as `[]`.
     *
     * @return Result<string>
     */
    public static function movedDocument(string $document, MediaLocationMove $move): Result
    {
        $error = null;
        $decoded = trim($document) === '' ? null : Json::decodeStored($document, $error, false);
        if ($error !== null || !(is_array($decoded) || $decoded instanceof \stdClass)) {
            return Result::successWithString('', 'The value is no JSON document.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $before = Json::encodeStored($decoded, self::JSON_FLAGS);
        $after = Json::encodeStored(self::rewriteStrings($decoded, $move), self::JSON_FLAGS);
        if ($before === null || $after === null) {
            return Result::invalidJsonFailure('Could not encode the moved JSON value.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($after === $before ? '' : $after, 'JSON value moved.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** A decoded JSON value with every absolute string the move covers rewritten. */
    private static function rewriteStrings(mixed $value, MediaLocationMove $move): mixed
    {
        if (is_string($value)) {
            return PathNormalizer::isAbsolute($value) ? ($move->rewriteStored($value) ?? $value) : $value;
        }
        if (is_array($value)) {
            return array_map(static fn(mixed $item): mixed => self::rewriteStrings($item, $move), $value);
        }
        if ($value instanceof \stdClass) {
            return (object) array_map(static fn(mixed $item): mixed => self::rewriteStrings($item, $move), get_object_vars($value));
        }

        return $value;
    }

    /**
     * Every API token whose path mappings the move changes, as the mappings to store keyed by
     * token id, with each change. A token's mapping translates the caller's
     * paths into indexed ones, so its local side moves as a connection's does.
     *
     * @return Result<array{rows: array<int, string>, changes: list<MediaLocationSettingChange>}>
     */
    public function movedTokenMappings(MediaLocationMove $move): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT id, label, path_mappings_json FROM api_tokens WHERE path_mappings_json <> '' ORDER BY id",
            [],
            'movedTokenMappings',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $moved = [];
        $changes = [];
        foreach ($rows->getValue() as $row) {
            $error = null;
            $decoded = Json::decodeStored(RowCast::string($row['path_mappings_json'] ?? ''), $error);
            if ($error !== null || !is_array($decoded)) {
                continue;
            }
            $mappings = [];
            foreach ($decoded as $entry) {
                if (is_array($entry) && is_string($entry['remote'] ?? null) && is_string($entry['local'] ?? null)) {
                    $mappings[] = ['remote' => $entry['remote'], 'local' => $entry['local']];
                }
            }
            $name = sprintf('The API token %s', RowCast::string($row['label'] ?? ''));
            [$after, $lines] = MediaLocationConfigRewrite::moveTokenMappings($mappings, $move, $name);
            if ($lines === []) {
                continue;
            }
            $encoded = $after === [] ? '' : Json::encodeStored($after, self::JSON_FLAGS);
            if ($encoded === null) {
                return Result::invalidJsonFailure(sprintf('Could not encode the moved path mappings of %s.', LogText::name($name)))
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $moved[RowCast::int($row['id'] ?? 0)] = $encoded;
            array_push($changes, ...$lines);
        }

        return Result::successWithArray(['rows' => $moved, 'changes' => $changes], 'API token path mappings moved.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    private function rewriteTokenMappings(MediaLocationMove $move): Result
    {
        $moved = $this->movedTokenMappings($move);
        if ($moved->isFailure()) {
            return $moved;
        }

        $rows = $moved->getValue()['rows'];
        foreach ($rows as $id => $encoded) {
            $write = $this->runner->execute(
                'UPDATE api_tokens SET path_mappings_json = :mappings, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':mappings' => [$encoded, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
                'rewriteTokenMappings',
                LogCategory::forClass(self::class),
            );
            if ($write->isFailure()) {
                return $write;
            }
        }

        return Result::successWithInt(count($rows), 'API token path mappings rewritten.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes what is stored of NFO files under the new prefix, which are files long gone, because
     * a moved row takes their path.
     *
     * @return Result<int>
     */
    private function deleteNfoUnder(string $prefix): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange($prefix);
        foreach (['nfo_titles', 'nfo_volumes', 'nfo_entries', 'nfo_people'] as $table) {
            $deleted = $this->runner->execute(
                'DELETE FROM ' . SqlIdentifier::quote($table) . ' WHERE nfo_file_id IN (SELECT id FROM nfo_files WHERE file_path >= :lo AND file_path < :hi)',
                [':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
                'deleteNfoUnder ' . $table,
                LogCategory::forClass(self::class),
            );
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        return $this->deleteUnder('nfo_files', 'file_path', $prefix);
    }

    /** @return Result<int> */
    private function deleteUnder(string $table, string $column, string $prefix): Result
    {
        [$lo, $hi] = PathNormalizer::prefixRange($prefix);
        $name = SqlIdentifier::quote($column);

        return $this->runner->execute(
            'DELETE FROM ' . SqlIdentifier::quote($table) . ' WHERE ' . $name . ' = :prefix OR (' . $name . ' >= :lo AND ' . $name . ' < :hi)',
            [':prefix' => [$prefix, SQLITE3_TEXT], ':lo' => [$lo, SQLITE3_TEXT], ':hi' => [$hi, SQLITE3_TEXT]],
            'deleteUnder ' . $table,
            LogCategory::forClass(self::class),
        );
    }
}
