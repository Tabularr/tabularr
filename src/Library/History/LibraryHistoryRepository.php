<?php

declare(strict_types=1);

namespace App\Library\History;

use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;
use App\Library\Identity\SameIdentitySql;

/**
 * Reads what the library held on a date and what has left it since, from the write-once
 * `media_files` versions and the durable identity chain.
 *
 * A version is present at an instant D when `created_at <= D` and it was not yet deleted at D.
 * Removal is judged per episode, per track, per part, and per film or extra: a file that left is
 * removed while one of those it held has no file now, whichever files hold the others. So a copy
 * that left while another stays, an upgrade a scan found beside the file it replaced, and a file of
 * two episodes that two files of one episode replaced are no removal. The file that held it last
 * says when and why it went. A side file holds nothing for itself, so a subtitle that stays does not
 * hide that its video went. A file without a title has no item, so its path stands for it, and it is
 * removed when no version at the
 * path is live. A file that came back has a live version again, so its absence leaves no trace
 * here. See docs/MEDIA_IDENTITY.md.
 */
class LibraryHistoryRepository
{
    /**
     * Every line of versions whose file is gone and that held an episode, a track, a part, a film, or
     * an extra no file holds now, with the removal. `is_last` is 1 for the line that held one of them
     * last, whose removal is its own, so each loss is listed once. Any other line, as a copy that left
     * before the last one did, has the removal of the line that held it last. `missing_entries` holds the
     * IDs of the entries without a file, each between commas, where other files hold the rest, else null.
     *
     * Only a line with a deleted version can qualify, so the read starts from the deleted-row index
     * rather than grouping the whole table. `removed_lines` holds the last version of each line none of
     * whose versions is live. `holdings` then has one row for each entry a line of their titles links, or
     * one for a line that links none, by the key {@see SameIdentitySql} gives it, and each held thing is
     * judged once over its rows, so a removed library costs one pass and not a search for each of its
     * files. A side file's line answers only where no video or audio file ever held the thing, because
     * it goes with its video. Ties on `deleted_at` go to the later version.
     */
    private static function removedItemsCte(): SqlFragment
    {
        return SqlFragment::raw("removed_lines AS MATERIALIZED (
        SELECT v.media_item_id, v.id, v.deleted_at
        FROM (
            SELECT f.media_item_id, f.id, f.deleted_at,
                   ROW_NUMBER() OVER (PARTITION BY f.media_item_id ORDER BY f.deleted_at DESC, f.id DESC) AS version_rank,
                   COUNT(*) OVER (PARTITION BY f.media_item_id) AS versions,
                   COUNT(f.deleted_at) OVER (PARTITION BY f.media_item_id) AS deleted_versions
            FROM media_files f
            WHERE f.media_item_id IN (SELECT d.media_item_id FROM media_files d WHERE d.deleted_at IS NOT NULL)
        ) v
        WHERE v.version_rank = 1 AND v.versions = v.deleted_versions
    ),
    holdings AS (
        SELECT hi.id AS item_id, hi.media_title_id AS title_id, hi.kind = '" . MediaItemKind::COMPANION . "' AS is_side,
               hl.media_entry_id AS entry_id, rl.id AS last_id, rl.deleted_at AS left_at,
               CASE WHEN hl.media_entry_id IS NULL THEN " . SameIdentitySql::key('hi')->sql . " ELSE hi.part_number || ':' || hl.media_entry_id END AS held
        FROM media_items hi
        LEFT JOIN removed_lines rl ON rl.media_item_id = hi.id
        LEFT JOIN media_entry_items hl ON hl.media_item_id = hi.id
        WHERE hi.media_title_id IN (SELECT ri.media_title_id FROM removed_lines rm JOIN media_items ri ON ri.id = rm.media_item_id)
          AND (rl.id IS NOT NULL OR EXISTS (SELECT 1 FROM media_files lf WHERE lf.media_item_id = hi.id AND lf.deleted_at IS NULL))
    ),
    judged AS (
        SELECT h.*,
               CASE WHEN MIN(h.is_side) OVER held_by = 0 THEN MAX(h.last_id IS NULL AND h.is_side = 0) OVER held_by
                    ELSE MAX(h.last_id IS NULL) OVER held_by END AS is_held,
               ROW_NUMBER() OVER last_first AS holder_rank,
               FIRST_VALUE(h.last_id) OVER last_first AS holder_id,
               FIRST_VALUE(h.left_at) OVER last_first AS holder_left_at
        FROM holdings h
        WINDOW held_by AS (PARTITION BY h.title_id, h.held),
               last_first AS (PARTITION BY h.title_id, h.held ORDER BY h.is_side, h.left_at DESC, h.last_id DESC)
    ),
    removed_items AS MATERIALIZED (
        SELECT w.item_id AS media_item_id, w.holder_id AS last_media_file_id, v.deleted_at AS removed_at,
               v.deleted_reason AS removed_reason, w.holder_rank = 1 AS is_last,
               CASE WHEN w.lost < w.holds THEN w.lost_entries END AS missing_entries,
               COALESCE(tr.task_key, (
                   SELECT e.task_key FROM media_file_events e
                   WHERE e.media_file_id = v.id AND e.kind = 'evaluated'
                   ORDER BY e.id DESC LIMIT 1
               )) AS removed_task_key,
               CASE WHEN tr.media_file_id IS NULL THEN NULL WHEN tr.deleted_at IS NULL THEN 1 ELSE 0 END AS removed_in_trash
        FROM (
            SELECT j.*,
                   COUNT(*) OVER line AS holds, SUM(j.is_held = 0) OVER line AS lost,
                   ',' || GROUP_CONCAT(CASE WHEN j.is_held = 0 THEN j.entry_id END, ',') OVER line || ',' AS lost_entries,
                   ROW_NUMBER() OVER (PARTITION BY j.item_id ORDER BY j.is_held, j.holder_rank = 1 DESC, j.holder_left_at DESC, j.holder_id DESC) AS pick
            FROM judged j
            WHERE j.last_id IS NOT NULL
            WINDOW line AS (PARTITION BY j.item_id)
        ) w
        JOIN media_files v ON v.id = w.holder_id
        LEFT JOIN media_file_trash_entries tr ON tr.media_file_id = v.id
        WHERE w.is_held = 0 AND w.pick = 1
    )");
    }

    /**
     * Every path whose last version has no title and no version at the path is live, with that
     * version's removal. A file without a title has no item to judge it by, so its path stands
     * for it.
     */
    private const string REMOVED_UNTITLED_CTE = "removed_untitled AS MATERIALIZED (
        SELECT u.file_path AS removed_path, u.id AS last_media_file_id, u.deleted_at AS removed_at,
               u.deleted_reason AS removed_reason,
               COALESCE(tr.task_key, (
                   SELECT e.task_key FROM media_file_events e
                   WHERE e.media_file_id = u.id AND e.kind = 'evaluated'
                   ORDER BY e.id DESC LIMIT 1
               )) AS removed_task_key,
               CASE WHEN tr.media_file_id IS NULL THEN NULL WHEN tr.deleted_at IS NULL THEN 1 ELSE 0 END AS removed_in_trash
        FROM media_files u
        LEFT JOIN media_file_trash_entries tr ON tr.media_file_id = u.id
        WHERE u.media_item_id IS NULL AND u.deleted_at IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM media_files l WHERE l.file_path = u.file_path AND l.deleted_at IS NULL)
          AND NOT EXISTS (
              SELECT 1 FROM media_files n
              WHERE n.file_path = u.file_path AND n.deleted_at IS NOT NULL
                AND (n.deleted_at > u.deleted_at OR (n.deleted_at = u.deleted_at AND n.id > u.id))
          )
    )";

    /** The removal of a version, from an item's removal or from its path's when it has no title. */
    private const string REMOVED_COLUMNS = 'COALESCE(ri.removed_at, ru.removed_at) AS removed_at,
        COALESCE(ri.removed_reason, ru.removed_reason) AS removed_reason,
        COALESCE(ri.removed_task_key, ru.removed_task_key) AS removed_task_key,
        COALESCE(ri.removed_in_trash, ru.removed_in_trash) AS removed_in_trash';

    /** The removal of a version without a title, which its path's removal answers. */
    private const string UNTITLED_JOIN = 'LEFT JOIN removed_untitled ru ON mf.media_item_id IS NULL AND ru.removed_path = mf.file_path';

    private const string TITLE_COLUMNS = 'mt.id AS title_id, mt.kind AS title_kind, mt.title AS title_name,
        mt.release_year AS title_year, mt.title_path, mt.tvdb_id AS title_tvdb_id, mt.tmdb_id AS title_tmdb_id,
        mt.imdb_id AS title_imdb_id, mt.musicbrainz_artist_id AS title_musicbrainz_artist_id,
        mt.musicbrainz_release_group_id AS title_musicbrainz_release_group_id';

    /**
     * The entries of the file, and the ones without a file where others of it are back, are read as
     * season and number pairs, the first only for a file holding more than one entry. The live file
     * id is the version itself while it is live, else a live version of the same item at the
     * same path, which a file replaced in place has.
     */
    private const string FILE_COLUMNS = 'mf.id AS media_file_id, mf.media_item_id, mf.library_id, mf.file_path,
        CASE WHEN mf.deleted_at IS NULL THEN mf.id ELSE (
            SELECT MAX(lf.id) FROM media_files lf
            WHERE lf.file_path = mf.file_path AND lf.media_item_id = mf.media_item_id AND lf.deleted_at IS NULL
        ) END AS live_media_file_id,
        mf.filename, mf.file_size, mf.file_mtime, mf.created_at AS indexed_at, mi.kind AS item_kind,
        mi.part_number, mv.number AS volume_number, me.number AS entry_number,
        CASE WHEN EXISTS (SELECT 1 FROM media_entry_items mein WHERE mein.media_item_id = mf.media_item_id AND mein.position > 1)
             THEN (SELECT GROUP_CONCAT(mvh.number || \':\' || meh.number, \',\' ORDER BY mvh.number, meh.number)
                     FROM media_entry_items meih JOIN media_entries meh ON meh.id = meih.media_entry_id JOIN media_volumes mvh ON mvh.id = meh.media_volume_id
                    WHERE meih.media_item_id = mf.media_item_id) END AS held_episodes,
        CASE WHEN ri.missing_entries IS NOT NULL
             THEN (SELECT GROUP_CONCAT(mvg.number || \':\' || meg.number, \',\' ORDER BY mvg.number, meg.number)
                     FROM media_entry_items meig JOIN media_entries meg ON meg.id = meig.media_entry_id JOIN media_volumes mvg ON mvg.id = meg.media_volume_id
                    WHERE meig.media_item_id = mf.media_item_id AND INSTR(ri.missing_entries, \',\' || meg.id || \',\') > 0) END AS missing_episodes,
        ' . self::REMOVED_COLUMNS . ', ' . self::TITLE_COLUMNS;

    /** A file without a title is listed with empty title columns. */
    private const string FILE_JOINS = "LEFT JOIN media_items mi ON mi.id = mf.media_item_id
        LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
        JOIN libraries l ON l.id = mf.library_id AND l.kind = 'library'
        LEFT JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id AND mei.position = 1
        LEFT JOIN media_entries me ON me.id = mei.media_entry_id
        LEFT JOIN media_volumes mv ON mv.id = me.media_volume_id";

    /** A file of a removed library, or of a library folder removed from its library. */
    private const string LIBRARY_REMOVED = "(l.deleted_at IS NOT NULL OR COALESCE(ri.removed_reason, ru.removed_reason) IN ('library_deleted', 'library_path_deleted'))";

    private const string PRESENT_AT = 'mf.created_at <= :at AND (mf.deleted_at IS NULL OR mf.deleted_at > :at)';

    /**
     * Another title of the same kind, sharing an external id and holding a live library file.
     *
     * Each id is its own indexed lookup, because one OR across the four columns scans the
     * titles table once per removed title.
     */
    private const string HELD_BY_TITLE = "(
        SELECT MIN(o.id) FROM media_titles o
        WHERE o.id IN (
            SELECT t1.id FROM media_titles t1 WHERE t1.tvdb_id = x.title_tvdb_id
            UNION ALL SELECT t2.id FROM media_titles t2 WHERE t2.tmdb_id = x.title_tmdb_id
            UNION ALL SELECT t3.id FROM media_titles t3 WHERE t3.imdb_id = x.title_imdb_id
            UNION ALL SELECT t4.id FROM media_titles t4
                WHERE t4.musicbrainz_release_group_id = x.title_musicbrainz_release_group_id COLLATE NOCASE
        )
        AND o.id != x.title_id AND o.kind = x.title_kind
        AND EXISTS (
            SELECT 1 FROM media_items oi
            JOIN media_files ofile ON ofile.media_item_id = oi.id AND ofile.deleted_at IS NULL
            JOIN libraries ol ON ol.id = ofile.library_id AND ol.kind = 'library'
            WHERE oi.media_title_id = o.id
        )
    )";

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
     * When the database first indexed a file, as a Unix timestamp, or null for an empty one.
     *
     * History begins there, and a purge that hard-deletes rows moves it later.
     *
     * @return Result<int|null>
     */
    public function firstIndexedAt(): Result
    {
        $result = $this->runner->fetchOne(
            'SELECT MIN(first_at) AS first_at FROM (
                SELECT MIN(created_at) AS first_at FROM media_files WHERE deleted_at IS NULL
                UNION ALL
                SELECT MIN(created_at) FROM media_files WHERE deleted_at IS NOT NULL
             )',
            [],
            __METHOD__,
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $result;
        }

        $firstAt = RowCast::nullableString($result->getValue()['first_at'] ?? null);
        $timestamp = $firstAt === null ? null : DbClock::parse($firstAt);

        return Result::successWithNullableInt($timestamp, 'First indexed file read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Streams every file version present at `$at`, in path order, each marked Here or
     * removed since.
     *
     * With `$removedOnly` it streams only the versions whose logical file has no live version
     * now. `$onFile` returns false to stop.
     *
     * @param callable(HistoryFile): bool $onFile
     * @return Result<int> The number of files streamed.
     */
    public function streamFilesAt(int $at, HistoryScope $scope, bool $removedOnly, callable $onFile): Result
    {
        $scopeSql = $this->scopeCondition($scope);
        $removedSql = $removedOnly ? '(ri.media_item_id IS NOT NULL OR ru.removed_path IS NOT NULL)' : '1 = 1';

        return $this->streamFiles(
            static fn(SqlFragment $paths): string => 'WITH ' . self::removedItemsCte()->sql . ', ' . self::REMOVED_UNTITLED_CTE . ' SELECT ' . self::FILE_COLUMNS . '
             FROM media_files mf ' . self::FILE_JOINS . '
             LEFT JOIN removed_items ri ON ri.media_item_id = mf.media_item_id
             ' . self::UNTITLED_JOIN . '
             WHERE ' . self::PRESENT_AT . ' AND ' . $removedSql . ' AND ' . $scopeSql->sql . ' AND (' . $paths->sql . ')
             ORDER BY mf.file_path, mf.id',
            [':at' => [DbClock::fromTimestamp($at), SQLITE3_TEXT], ...$scopeSql->bindings],
            $scope,
            $onFile,
            __METHOD__,
        );
    }

    /**
     * Streams the last version of every logical file removed after `$after`, in path order.
     *
     * A null `$after` streams every removal the history holds. A file added and removed after
     * `$after` is listed too, because it was in the library after that date.
     *
     * @param callable(HistoryFile): bool $onFile
     * @return Result<int> The number of files streamed.
     */
    public function streamRemovedAfter(?int $after, HistoryScope $scope, callable $onFile): Result
    {
        $scopeSql = $this->scopeCondition($scope);
        $bindings = $scopeSql->bindings;
        $afterSql = '1 = 1';
        if ($after !== null) {
            $afterSql = 'removed.removed_at > :after';
            $bindings[':after'] = [DbClock::fromTimestamp($after), SQLITE3_TEXT];
        }

        return $this->streamFiles(
            static fn(SqlFragment $paths): string => 'WITH ' . self::removedItemsCte()->sql . ', ' . self::REMOVED_UNTITLED_CTE . ' SELECT ' . self::FILE_COLUMNS . '
             FROM (
                SELECT last_media_file_id, removed_at FROM removed_items WHERE is_last = 1
                UNION ALL
                SELECT last_media_file_id, removed_at FROM removed_untitled
             ) removed
             JOIN media_files mf ON mf.id = removed.last_media_file_id ' . self::FILE_JOINS . '
             LEFT JOIN removed_items ri ON ri.media_item_id = mf.media_item_id
             ' . self::UNTITLED_JOIN . '
             WHERE ' . $afterSql . ' AND ' . $scopeSql->sql . ' AND (' . $paths->sql . ')
             ORDER BY mf.file_path, mf.id',
            $bindings,
            $scope,
            $onFile,
            __METHOD__,
        );
    }

    /**
     * Streams every title with a file present at `$at`, in title folder order, with its counts
     * then and now and its status.
     *
     * A title follows the rule its files follow, so it is removed only when none of its files
     * has a live version anywhere, a work folder included.
     *
     * With `$removedOnly` it streams only the titles that lost a file listed at `$at`.
     * `$onTitle` returns false to stop.
     *
     * @param callable(HistoryTitle): bool $onTitle
     * @return Result<int> The number of titles streamed.
     */
    public function streamTitlesAt(int $at, HistoryScope $scope, bool $removedOnly, callable $onTitle): Result
    {
        if ($scope->hasPaths()) {
            return Result::invalidArgumentFailure('A title read covers whole libraries, so it takes no folder or file scope.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
        }
        $scopeSql = $this->scopeCondition($scope);
        $removedSql = $removedOnly ? 'x.files_removed > 0' : '1 = 1';

        return $this->runner->fetchUntil(
            'WITH ' . self::removedItemsCte()->sql . ', ' . self::REMOVED_UNTITLED_CTE . ',
             present AS (
                SELECT mi.media_title_id AS title_id, MIN(mf.library_id) AS library_id,
                       COUNT(*) AS files_then, SUM(mf.file_size) AS size_then,
                       COUNT(ri.media_item_id) AS files_removed, MAX(ri.removed_at) AS removed_at,
                       COUNT(CASE WHEN ri.removed_reason IN (\'library_deleted\', \'library_path_deleted\') THEN 1 END)
                           AS files_library_removed
                FROM media_files mf
                JOIN media_items mi ON mi.id = mf.media_item_id
                JOIN libraries l ON l.id = mf.library_id AND l.kind = \'library\'
                LEFT JOIN removed_items ri ON ri.media_item_id = mf.media_item_id
                ' . self::UNTITLED_JOIN . '
                WHERE ' . self::PRESENT_AT . ' AND ' . $scopeSql->sql . '
                GROUP BY mi.media_title_id
             )
             SELECT x.*,
                    CASE WHEN x.files_now = 0 AND x.files_in_work_folders = 0 THEN ' . self::HELD_BY_TITLE . ' END
                        AS held_by_title_id
             FROM (
                SELECT p.*, ' . self::TITLE_COLUMNS . ',
                       (SELECT COUNT(*) FROM media_items ni
                        JOIN media_files nf ON nf.media_item_id = ni.id AND nf.deleted_at IS NULL
                        JOIN libraries nl ON nl.id = nf.library_id AND nl.kind = \'library\'
                        WHERE ni.media_title_id = mt.id) AS files_now,
                       (SELECT COUNT(*) FROM media_items wi
                        JOIN media_files wf ON wf.media_item_id = wi.id AND wf.deleted_at IS NULL
                        JOIN libraries wl ON wl.id = wf.library_id AND wl.kind = \'work_folder\'
                        WHERE wi.media_title_id = mt.id) AS files_in_work_folders
                FROM present p
                JOIN media_titles mt ON mt.id = p.title_id
             ) x
             WHERE ' . $removedSql . '
             ORDER BY x.title_path, x.title_id',
            [':at' => [DbClock::fromTimestamp($at), SQLITE3_TEXT], ...$scopeSql->bindings],
            __METHOD__,
            static fn(array $row): bool => $onTitle(HistoryTitle::fromRow($row)),
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Runs a file stream once per chunk of the scope's folders and files, or once for a scope
     * of whole libraries. Each chunk streams in path order, and a version under two nested
     * scopes streams once per chunk that holds it.
     *
     * @param callable(SqlFragment): string $sqlFor The statement for one chunk's path condition.
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @param callable(HistoryFile): bool $onFile
     * @return Result<int>
     */
    private function streamFiles(callable $sqlFor, array $bindings, HistoryScope $scope, callable $onFile, string $context): Result
    {
        $chunks = $scope->hasPaths()
            ? PathScopeCondition::chunks($scope->directories, $scope->files)
            : [SqlFragment::raw('1 = 1')];
        if ($scope->hasPaths() && $scope->removedLibraries) {
            $chunks[] = SqlFragment::raw(self::LIBRARY_REMOVED);
        }
        $stopped = false;
        $streamed = 0;
        foreach ($chunks as $paths) {
            $chunk = $this->runner->fetchUntil(
                /* sql-identifier: this class's constants, a JOIN keyword and SqlFragments, assembled by the two stream methods */
                $sqlFor($paths),
                [...$bindings, ...$paths->bindings],
                $context,
                static function (array $row) use ($onFile, &$stopped): bool {
                    $stopped = !$onFile(HistoryFile::fromRow($row));

                    return !$stopped;
                },
                LogCategory::forClass(self::class),
            );
            if ($chunk->isFailure()) {
                return $chunk->log($this->resultHandler, $context);
            }
            $streamed += $chunk->getValue();
            if ($stopped) {
                break;
            }
        }

        return Result::successWithInt($streamed, 'History files streamed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class))
            ->log($this->resultHandler, $context);
    }

    /**
     * The library condition on `mf.library_id`, or a true condition for every library. A
     * scope with removed libraries also passes their files, which needs `l` and `ri` joined.
     */
    private function scopeCondition(HistoryScope $scope): SqlFragment
    {
        if ($scope->libraryIds === []) {
            return SqlFragment::raw('1 = 1');
        }

        $libraries = SqlFragment::inList('mf.library_id', $scope->libraryIds, new SqlPlaceholderAllocator('lib'));
        if (!$scope->removedLibraries) {
            return $libraries;
        }

        return new SqlFragment('(' . $libraries->sql . ' OR ' . self::LIBRARY_REMOVED . ')', $libraries->bindings);
    }
}
