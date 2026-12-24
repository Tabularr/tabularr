<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Files\WrittenSidecar;
use App\Tasks\Batch\DetailedMediaInfoCheck;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReport;

/**
 * Read-only queries over a run's file list, `runtime.job_listed_files`, joined to the files'
 * `job_files` rows for detail, to `job_file_reasons` for a no-op's sentence and to
 * media_files for paths and names. It is the task monitor's and the lineage reads' one home.
 */
class TaskFileHistoryRepository
{
    /**
     * A monitor row's columns over the list `l` and {@see MONITOR_JOINS}. A file with no
     * `job_files` row has an id of 0, its state's status word and its reason as a report.
     * `later_media_file_id` names the live file now at the path of a row's file that is no
     * longer live and that the run replaced with no file of its own, as a later scan does when
     * it records a touched file as a new version, so the monitor offers that file rather than
     * saying the file is gone. The read seeks the live files' path index. `skip_stands` is 1 on a
     * row whose staged output a person rejected while the task still skips the file, which the
     * rejection's `task_processed_files` row with the status `rejected` says, so the row offers
     * Allow Again for as long as that skip lasts, whatever lifted it.
     */
    private const string MONITOR_COLUMNS = <<<'SQL'
        l.seq,
        l.state,
        COALESCE(tfh.id, 0) AS id,
        l.media_file_id,
        tfh.new_media_file_id,
        CASE l.state WHEN 0 THEN 'queued' WHEN 1 THEN 'processing'
            ELSE COALESCE(tfh.status, CASE l.state WHEN 4 THEN 'skipped' WHEN 5 THEN 'failed' ELSE 'evaluated' END)
        END AS status,
        tfh.effect,
        tfh.matched,
        tfh.resolved_at,
        COALESCE(tfh.report_json, CASE WHEN r.summary IS NOT NULL
            THEN json_object('v', 1, 'summary', r.summary, 'details', json_array()) END) AS report_json,
        (SELECT json_group_array(json_object('id', c.id, 'role', c.role, 'trash_path', c.trash_path, 'track', c.track, 'track_json', c.track_json))
           FROM task_trash_copies c
          WHERE c.job_id = l.job_id AND c.media_file_id = l.media_file_id AND l.media_file_id > 0) AS trash_copies_json,
        EXISTS (SELECT 1 FROM task_track_reverts tr
                 WHERE tr.media_file_id = l.media_file_id AND tr.job_id = l.job_id AND l.media_file_id > 0) AS has_track_revert,
        tfh.created_at,
        COALESCE(mf.file_path, tfh.file_path) AS file_path,
        mf.filename,
        mf.file_extension,
        mf.deleted_at AS original_deleted_at,
        mft.trashed_path AS original_trashed_path,
        EXISTS (SELECT 1 FROM media_file_snapshots s WHERE s.media_file_id = l.media_file_id AND l.media_file_id > 0) AS original_has_snapshot,
        CASE WHEN l.media_file_id > 0 AND mf.deleted_at IS NULL AND EXISTS (
            SELECT 1 FROM media_file_events e
             WHERE e.kind = 'restored'
               AND (e.new_media_file_id = l.media_file_id OR (e.media_file_id = l.media_file_id AND e.new_media_file_id IS NULL))
               AND julianday(e.created_at) >= julianday(COALESCE(tfh.resolved_at, tfh.created_at))
        ) THEN 1 ELSE 0 END AS restored,
        (SELECT MAX(rj.id) FROM jobs rj CROSS JOIN job_inputs ri ON ri.job_id = rj.id, json_each(ri.target_paths_json) tp
          WHERE rj.retry_of_job_id = l.job_id AND l.media_file_id > 0
            AND json_valid(ri.target_paths_json) AND tp.value = COALESCE(mf.file_path, tfh.file_path)) AS retried_in_job_id,
        CASE WHEN mf.deleted_at IS NOT NULL AND tfh.new_media_file_id IS NULL THEN (
            SELECT lmf.id FROM media_files lmf
             WHERE lmf.file_path = mf.file_path AND lmf.deleted_at IS NULL
             ORDER BY lmf.id DESC LIMIT 1
        ) END AS later_media_file_id,
        nmf.file_path  AS new_file_path,
        nmf.filename   AS new_filename,
        nmf.file_extension AS new_file_extension,
        (SELECT json_group_array(json_object(
            'id', omf.id, 'path', omf.file_path, 'name', omf.filename, 'extension', omf.file_extension
        )) FROM media_files omf
          WHERE omf.id IN (SELECT value FROM json_each(tfh.output_media_file_ids_json))
            AND omf.deleted_at IS NULL) AS output_files_json,
        (SELECT json_group_array(json_object(
            'id', amf.id, 'path', amf.file_path, 'name', amf.filename, 'extension', amf.file_extension
        )) FROM media_file_events ae
          JOIN media_files amf ON amf.id = ae.new_media_file_id AND amf.deleted_at IS NULL
          WHERE ae.job_id = l.job_id AND ae.kind = 'added' AND l.media_file_id > 0
            AND json_valid(ae.details_json) AND json_extract(ae.details_json, '$.made_from') = l.media_file_id) AS added_files_json,
        (SELECT json_group_array(json_object(
            'id', we.id, 'name', json_extract(we.details_json, '$.detail'), 'path', json_extract(we.details_json, '$.path')
        )) FROM media_file_events we
          WHERE we.job_id = l.job_id AND we.media_file_id = l.media_file_id AND we.kind = 'sidecar_written' AND l.media_file_id > 0
            AND json_valid(we.details_json) AND json_type(we.details_json, '$.path') = 'text') AS written_files_json,
        CASE WHEN tfh.effect = 'rejected' AND l.media_file_id > 0 THEN EXISTS (
            SELECT 1 FROM jobs sj
              JOIN task_processed_files tpf ON tpf.task_key = sj.task_key AND tpf.media_file_id = l.media_file_id
             WHERE sj.id = l.job_id AND tpf.status = 'rejected'
        ) ELSE 0 END AS skip_stands,
        (SELECT so.id FROM staged_outputs so WHERE so.job_id = l.job_id AND so.media_file_id = l.media_file_id AND l.media_file_id > 0) AS staged_output_id,
        (SELECT so.outputs_json FROM staged_outputs so WHERE so.job_id = l.job_id AND so.media_file_id = l.media_file_id AND l.media_file_id > 0) AS staged_outputs_json
        SQL;

    /** The joins {@see MONITOR_COLUMNS} reads, from the list aliased `l`. */
    private const string MONITOR_JOINS = <<<'SQL'
        LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
        LEFT JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
        LEFT JOIN media_files mf ON mf.id = l.media_file_id
        LEFT JOIN media_files nmf ON nmf.id = tfh.new_media_file_id
        LEFT JOIN media_file_trash_entries mft ON mft.media_file_id = mf.id AND mft.deleted_at IS NULL
        SQL;

    /** The sentence of each stored report. */
    private const string REPORT_SUMMARIES = 'SELECT bf.job_id, CASE WHEN json_valid(bf.report_json) THEN json_extract(bf.report_json, \'$.summary\') END AS summary
        FROM "runtime"."job_files" bf';

    /** A file log's error line, `[ERROR] 2026-09-18 07:05:07.794 -07:00: message`, capturing the message. */
    private const string LOGGED_ERROR_LINE
        = '/^\[(?:ERROR|CRITICAL)\] \d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?: ?(?:[+-]\d{2}:?\d{2}|Z))?:? *(.+?)\s*$/mi';

    /** The calling method a log line ends with, ` [MediaInfoService::generateMediaInfoJson]`. */
    private const string LOGGED_CALLER_SUFFIX = '/\s*\[[A-Za-z0-9_\\\\]+::[A-Za-z0-9_]+\]$/';

    /** The component tags a log message starts with, `[RemoveNonEnglishSubtitles] `. */
    private const string LEADING_COMPONENT_TAGS = '/^(\[[^\]]*\]\s*)+/';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface     $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Of the given job ids, the ones whose run lists at least one file, meaning the jobs
     * whose task monitor shows something.
     *
     * It is batched, because the dashboard asks this once for a whole page of jobs so the
     * Monitor button can be dimmed where it is a dead end, as it is for a system scan that
     * lists no files, without a query per row.
     *
     * @param list<int> $jobIds
     * @return Result<list<int>>
     */
    public function jobIdsWithFileHistory(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No job IDs provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders(array_values($jobIds), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        return $this->sqliteStatementRunner->fetchColumnList(
            'SELECT DISTINCT job_id FROM "runtime"."job_listed_files" WHERE job_id IN (' . $in->sql . ')',
            $in->bindings,
            'jobIdsWithFileHistory',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The media files one run's outputs became for one input file, in the order the run
     * recorded them. A split names each of its parts here.
     *
     * @return Result<list<int>>
     */
    public function outputMediaFileIds(int $jobId, int $mediaFileId): Result
    {
        return $this->sqliteStatementRunner->fetchColumnList(
            'SELECT CAST(o.value AS INTEGER)
               FROM "runtime"."job_files" jf, json_each(jf.output_media_file_ids_json) o
              WHERE jf.job_id = :job AND jf.media_file_id = :file AND jf.media_file_id > 0
              ORDER BY jf.id, o.key',
            [':job' => [$jobId, SQLITE3_INTEGER], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'outputMediaFileIds',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Returns one page of task monitor rows for a job in the order the run listed its files,
     * which is path order, filtered to one outcome tab and an optional name search.
     *
     * @param string $taskClass The run's task, whose declarations say which reasons are blocked.
     * @param int $unitId The unit row whose files alone are read, or 0 for every file of the run.
     * @param bool $relatedApart Whether the run is a Finder's, whose files it recorded as context are Related's alone.
     * @return Result<array<mixed>> Array payload: rows, total, page, page_size, total_pages.
     */
    public function getFileHistoryPageForJob(
        int           $jobId,
        int           $page,
        int           $pageSize,
        string        $query = '',
        TaskMonitorTab $tab = TaskMonitorTab::All,
        int           $followMediaFileId = 0,
        string        $taskClass = '',
        int           $unitId = 0,
        bool          $relatedApart = false,
    ): Result {
        $page = max(1, $page);
        $pageSize = max(1, min(1000, $pageSize));
        $offset = ($page - 1) * $pageSize;

        $params = [];

        $params[':job_id'] = [$jobId, SQLITE3_INTEGER];
        $where = ['l.job_id = :job_id'];
        // The files of one season or title, which its row lists once it is opened.
        if ($unitId > 0) {
            $where[] = 'l.unit_id = :unit_id';
            $params[':unit_id'] = [$unitId, SQLITE3_INTEGER];
        }

        $tabPredicate = $tab->predicate($relatedApart);
        if ($tabPredicate !== null) {
            $where[] = $tabPredicate;
        }
        $splits = $tab->splitsBlocked();
        if ($splits !== null) {
            $condition = BlockedReasons::condition($taskClass, 'summary', new SqlPlaceholderAllocator());
            $where[] = '(' . self::blocked($condition, ':job_id') . ') = ' . ($splits ? '1' : '0');
            $params += $condition->bindings;
        }

        $query = trim($query);
        if ($query !== '') {
            $params[':search'] = ['%' . $query . '%', SQLITE3_TEXT];
            $where[] = "(
                UNICODE_LOWER(coalesce(mf.file_path, tfh.file_path, '')) LIKE UNICODE_LOWER(:search)
                OR UNICODE_LOWER(coalesce(mf.filename, '')) LIKE UNICODE_LOWER(:search)
                OR UNICODE_LOWER(coalesce(nmf.file_path, '')) LIKE UNICODE_LOWER(:search)
                OR UNICODE_LOWER(coalesce(nmf.filename, '')) LIKE UNICODE_LOWER(:search)
            )";
        }

        $whereSql = implode(' AND ', $where);
        // The files of one unit are read off the index of each unit's files, rather than walking
        // every file of the run in its order.
        $list = '"runtime"."job_listed_files" l' . ($unitId > 0 ? ' INDEXED BY idx_job_listed_files_unit' : '');

        // The count, the followed file and the page's positions need the detail and
        // media_files joins only when the search filter references their columns. A LEFT
        // JOIN on a unique id cannot change the row count, so leaving them out without a
        // search keeps those reads on the list's own indexes.
        $searchJoins = $query !== ''
            ? ' LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN media_files mf ON mf.id = l.media_file_id
             LEFT JOIN media_files nmf ON nmf.id = tfh.new_media_file_id'
            : '';

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $countResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(1) AS total
             FROM ' . $list . $searchJoins . '
             WHERE ' . $whereSql,
            $params,
            'getFileHistoryPageForJob count',
            LogCategory::forClass(self::class),
        );

        if ($countResult->isFailure()) {
            return $countResult;
        }

        $total = $countResult->getValue();
        $totalPages = max(1, (int) ceil($total / $pageSize));
        if ($page > $totalPages) {
            $page = $totalPages;
            $offset = ($page - 1) * $pageSize;
        }

        if ($followMediaFileId > 0) {
            /* sql-identifier: the WHERE and joins contain fixed identifiers and bound predicates */
            $followResult = $this->sqliteStatementRunner->fetchOne(
                'SELECT l.seq FROM ' . $list . $searchJoins . '
                 WHERE ' . $whereSql . ' AND l.media_file_id = :follow_media_file_id AND l.media_file_id > 0',
                $params + [':follow_media_file_id' => [$followMediaFileId, SQLITE3_INTEGER]],
                'getFileHistoryPageForJob followed file',
                LogCategory::forClass(self::class),
            );
            if ($followResult->isFailure()) {
                return $followResult;
            }
            $followed = $followResult->getValue();
            if ($followed !== null) {
                /* sql-identifier: the WHERE and joins contain fixed identifiers and bound predicates */
                $positionResult = $this->sqliteStatementRunner->fetchScalarInt(
                    'SELECT COUNT(1) FROM ' . $list . $searchJoins . '
                     WHERE ' . $whereSql . ' AND l.seq < :seq',
                    $params + [':seq' => [RowCast::int($followed['seq']), SQLITE3_INTEGER]],
                    'getFileHistoryPageForJob current file position',
                    LogCategory::forClass(self::class),
                );
                if ($positionResult->isFailure()) {
                    return $positionResult;
                }
                $page = intdiv($positionResult->getValue(), $pageSize) + 1;
                $offset = ($page - 1) * $pageSize;
            }
        }

        $rowsParams = $params;
        $rowsParams[':limit'] = [$pageSize, SQLITE3_INTEGER];
        $rowsParams[':offset'] = [$offset, SQLITE3_INTEGER];

        // The inner query pages positions off the list's index before any join, so a deep
        // page skips rows without joining them. CROSS JOIN keeps that page as the outer loop.
        // The page's rows are put in order below rather than by an outer ORDER BY, which
        // SQLite before 3.53, which a checkout started with an older PHP runs, sorts in a temporary tree.
        // The inner query's LIMIT bounds the page, and each correlated subquery reads one
        // file's rows, which is what the bulk-read marker vouches for.
        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow */ ' . self::MONITOR_COLUMNS . '
             FROM (
                 SELECT l.seq FROM ' . $list . $searchJoins . '
                 WHERE ' . $whereSql . '
                 ORDER BY l.seq
                 LIMIT :limit OFFSET :offset
             ) page
             CROSS JOIN "runtime"."job_listed_files" l ON l.job_id = :job_id AND l.seq = page.seq
             ' . self::MONITOR_JOINS,
            $rowsParams,
            'getFileHistoryPageForJob rows',
            LogCategory::forClass(self::class),
        );

        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }
        $rows = $rowsResult->getValue();
        usort($rows, static fn(array $a, array $b): int => RowCast::int($a['seq']) <=> RowCast::int($b['seq']));

        return Result::successWithArray([
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
        ], 'Paged file history loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The file count behind each outcome tab, from the states of the same list the page
     * reads, so a count never promises rows its tab hides. All counts every listed file,
     * queued and in-flight files included. The progress band reads these counts too.
     *
     * @param string $taskClass The run's task, whose declarations say which reasons are blocked.
     * @param bool $relatedApart Whether the run is a Finder's, whose files it recorded as context
     *     count under Related rather than under its not-match tab.
     * @return Result<array<string, int>> Keyed by {@see TaskMonitorTab} value.
     */
    public function getTabCountsForJob(int $jobId, string $taskClass = '', bool $relatedApart = false): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT state, COUNT(1) AS total FROM "runtime"."job_listed_files" WHERE job_id = :job_id GROUP BY state',
            [':job_id' => [$jobId, SQLITE3_INTEGER]],
            'getTabCountsForJob',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $counts = array_fill_keys(array_column(TaskMonitorTab::cases(), 'value'), 0);
        foreach ($fetchResult->getValue() as $row) {
            $total = RowCast::int($row['total']);
            $counts[TaskMonitorTab::All->value] += $total;
            $tab = JobFileState::tryFrom(RowCast::int($row['state']))?->tab();
            if ($tab !== null) {
                $counts[$tab->value] += $total;
            }
        }

        // A file the run put off is listed as skipped and counts under Deferred instead.
        if ($counts[TaskMonitorTab::Skipped->value] > 0) {
            /* sql-identifier: a literal predicate from TaskMonitorTab */
            $deferredResult = $this->sqliteStatementRunner->fetchScalarInt(
                'SELECT COUNT(1) FROM "runtime"."job_listed_files" l WHERE l.job_id = :job_id AND ' . TaskMonitorTab::Deferred->predicate(),
                [':job_id' => [$jobId, SQLITE3_INTEGER]],
                'getTabCountsForJob deferred',
                LogCategory::forClass(self::class),
            );
            if ($deferredResult->isFailure()) {
                return $deferredResult;
            }
            $counts[TaskMonitorTab::Deferred->value] = $deferredResult->getValue();
            $counts[TaskMonitorTab::Skipped->value] -= $deferredResult->getValue();
        }

        if ($counts[TaskMonitorTab::Skipped->value] + $counts[TaskMonitorTab::Unchanged->value] > 0) {
            $blockedResult = $this->blockedCountsForJobs([$jobId], $taskClass);
            if ($blockedResult->isFailure()) {
                return $blockedResult;
            }
            $blocked = $blockedResult->getValue()[$jobId] ?? new BlockedFileCounts();
            $counts[TaskMonitorTab::Blocked->value] = $blocked->total();
            $counts[TaskMonitorTab::Skipped->value] -= $blocked->skipped;
            $counts[TaskMonitorTab::Unchanged->value] -= $blocked->unchanged;
        }

        // A Finder's file it recorded as context counts under Related, unless it is blocked, so
        // the count is the list the Related tab opens and the tabs stay disjoint.
        if ($relatedApart && $counts[TaskMonitorTab::Unchanged->value] > 0) {
            $condition = BlockedReasons::condition($taskClass, 'summary', new SqlPlaceholderAllocator());
            /* sql-identifier: literal predicates from TaskMonitorTab and BlockedReasons, with every value bound */
            $relatedResult = $this->sqliteStatementRunner->fetchScalarInt(
                'SELECT COUNT(1) FROM "runtime"."job_listed_files" l WHERE l.job_id = :job_id AND ' . TaskMonitorTab::Related->predicate()
                    . ' AND (' . self::blocked($condition, ':job_id') . ') = 0',
                [':job_id' => [$jobId, SQLITE3_INTEGER]] + $condition->bindings,
                'getTabCountsForJob related',
                LogCategory::forClass(self::class),
            );
            if ($relatedResult->isFailure()) {
                return $relatedResult;
            }
            $counts[TaskMonitorTab::Related->value] = $relatedResult->getValue();
            $counts[TaskMonitorTab::Unchanged->value] -= $relatedResult->getValue();
        }

        return Result::successWithArray($counts, 'Tab counts loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files a canceled run never reached, which its Skipped tab lists with the reason
     * {@see JobListedFileRepository::CANCELED_REASON}, so the Task Monitor's header counts only
     * the files the run reached as done. A run that was not canceled gave no file that reason.
     *
     * @return Result<int>
     */
    public function notReachedCountForJob(int $jobId): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(1) FROM "runtime"."job_listed_files" l
             JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
             WHERE l.job_id = :job_id AND l.state = :skipped AND r.summary = :reason',
            [
                ':job_id'  => [$jobId, SQLITE3_INTEGER],
                ':skipped' => [JobFileState::Skipped->value, SQLITE3_INTEGER],
                ':reason'  => [JobListedFileRepository::CANCELED_REASON, SQLITE3_TEXT],
            ],
            'notReachedCountForJob',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many files a canceled run was working on when it was canceled, which its Skipped tab
     * lists with the reason {@see JobListedFileRepository::CANCELED_WHILE_WORKING_REASON}, so the
     * Task Monitor's header counts them apart from the files the run finished and from those it
     * never reached. A run canceled before that reason existed gave none.
     *
     * @return Result<int>
     */
    public function canceledWhileWorkingCountForJob(int $jobId): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(1) FROM "runtime"."job_listed_files" l
             JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
             WHERE l.job_id = :job_id AND l.state = :skipped AND r.summary = :reason',
            [
                ':job_id'  => [$jobId, SQLITE3_INTEGER],
                ':skipped' => [JobFileState::Skipped->value, SQLITE3_INTEGER],
                ':reason'  => [JobListedFileRepository::CANCELED_WHILE_WORKING_REASON, SQLITE3_TEXT],
            ],
            'canceledWhileWorkingCountForJob',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many files each of these runs of one task could not do its work on. A run with none is
     * left out. The no-op prune clears these files, so an older run counts none.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, BlockedFileCounts>>
     */
    public function blockedCountsForJobs(array $jobIds, string $taskClass): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No job IDs provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::placeholders($jobIds, $allocator, SQLITE3_INTEGER);
        $condition = BlockedReasons::condition($taskClass, 'summary', $allocator);
        // A run with no blocked reason at all is found from its few reasons and reports, so only
        // a run that has one pays for a read of its whole list.
        /* sql-identifier: fixed identifiers and bound predicates */
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT l.job_id, l.state, COUNT(1) AS total
             FROM "runtime"."job_listed_files" l
             WHERE l.job_id IN (
                 SELECT br.job_id FROM "runtime"."job_file_reasons" br WHERE br.job_id IN (' . $in->sql . ') AND ' . $condition->sql . '
                 UNION
                 SELECT job_id FROM (' . self::REPORT_SUMMARIES . ' WHERE bf.job_id IN (' . $in->sql . ')) WHERE ' . $condition->sql . '
             ) AND ' . TaskMonitorTab::Blocked->predicate() . ' AND (' . self::blocked($condition, $in->sql) . ') = 1
             GROUP BY l.job_id, l.state',
            $in->bindings + $condition->bindings,
            'blockedCountsForJobs',
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $byState = [];
        foreach ($rowsResult->getValue() as $row) {
            $byState[RowCast::int($row['job_id'])][RowCast::int($row['state'])] = RowCast::int($row['total']);
        }
        $counts = array_map(static fn(array $states): BlockedFileCounts => new BlockedFileCounts(
            $states[JobFileState::Skipped->value] ?? 0,
            $states[JobFileState::Unchanged->value] ?? 0,
        ), $byState);

        return Result::successWithArray($counts, 'Blocked files counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files each of these runs skipped because an output waited for them in Staged Files,
     * by the task that made it, or '' for the run's own task. A run that skipped none is left out.
     * A file whose reason names another task keeps its report, and the run's list of reasons holds
     * the sentence for its own task's outputs, so neither read goes through the run's whole list.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, array<string, int>>>
     */
    public function waitingInStagedFilesForJobs(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No job IDs provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::placeholders($jobIds, $allocator, SQLITE3_INTEGER);
        /* sql-identifier: fixed identifiers and bound predicates */
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT job_id, summary, COUNT(1) AS total FROM (
                 SELECT f.job_id, json_extract(f.report_json, \'$.summary\') AS summary
                 FROM "runtime"."job_files" f
                 WHERE f.job_id IN (' . $in->sql . ') AND f.status = \'skipped\' AND json_valid(f.report_json)
                     AND (json_extract(f.report_json, \'$.code\') = :other_task OR json_extract(f.report_json, \'$.summary\') = :own_task)
                 UNION ALL
                 SELECT r.job_id, r.summary
                 FROM "runtime"."job_file_reasons" r
                 JOIN "runtime"."job_listed_files" l ON l.job_id = r.job_id AND l.state = :skipped AND l.reason_id = r.reason_id
                 WHERE r.job_id IN (' . $in->sql . ') AND r.summary = :own_task
                     AND NOT EXISTS (SELECT 1 FROM "runtime"."job_files" d WHERE d.id = l.job_file_id AND d.report_json IS NOT NULL)
             )
             GROUP BY job_id, summary
             ORDER BY job_id, total DESC, summary',
            $in->bindings + [
                ':other_task' => [FileReport::CODE_STAGED_BY_OTHER_TASK, SQLITE3_TEXT],
                ':own_task'   => [FileReport::REASON_STAGED, SQLITE3_TEXT],
                ':skipped'    => [JobFileState::Skipped->value, SQLITE3_INTEGER],
            ],
            'waitingInStagedFilesForJobs',
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $waiting = [];
        foreach ($rowsResult->getValue() as $row) {
            $waiting[RowCast::int($row['job_id'])][FileReport::stagedTaskOf(RowCast::string($row['summary']))] = RowCast::int($row['total']);
        }

        return Result::successWithArray($waiting, 'Files with a waiting output counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the file listed in `l` has a blocked reason, as 1 or 0. A file whose detail row
     * holds a report keeps its reason there, and any other file in the run's list of reasons.
     *
     * @param string $jobIds The placeholders of the runs read.
     */
    private static function blocked(SqlFragment $condition, string $jobIds): string
    {
        return 'CASE WHEN l.job_file_id IS NOT NULL AND EXISTS (
                SELECT 1 FROM "runtime"."job_files" bd WHERE bd.id = l.job_file_id AND bd.report_json IS NOT NULL
             ) THEN EXISTS (SELECT 1 FROM (' . self::REPORT_SUMMARIES . ' WHERE bf.id = l.job_file_id) WHERE ' . $condition->sql . ')
             ELSE l.reason_id IS NOT NULL AND (l.job_id, l.reason_id) IN (
                SELECT br.job_id, br.reason_id FROM "runtime"."job_file_reasons" br WHERE br.job_id IN (' . $jobIds . ') AND ' . $condition->sql . '
             ) END';
    }

    /**
     * A job's failures grouped by cause, the most common first.
     *
     * The cause is the failed file's report summary, which is the failure's message, so
     * five failures with two causes read as two problems. A message that names its own
     * file has that path and name masked, or every file would be a cause of its own. A
     * group whose files all sit in one folder carries it, which is usually the fix: a
     * folder the app cannot write. A row written before reports existed takes its cause
     * from the first error line of its file log, and groups under "Failed" without one.
     *
     * @return Result<list<array{reason: string, count: int, folder: string}>>
     */
    public function getFailureGroupsForJob(int $jobId): Result
    {
        $groupsResult = $this->getFailureGroupsForJobs([$jobId]);
        if ($groupsResult->isFailure()) {
            return $groupsResult;
        }

        return Result::successWithArray($groupsResult->getValue()[$jobId] ?? [], 'Failure groups loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure groups of several jobs in one statement, as {@see getFailureGroupsForJob()}
     * builds them for one. Each job reads at most `TASK_MONITOR_FAILURE_ROWS_READ` failed
     * files, its first in list order, and the rows stream into the groups rather than into
     * memory.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, list<array{reason: string, count: int, folder: string}>>> Keyed by job id, without the jobs that have no failures.
     */
    public function getFailureGroupsForJobs(array $jobIds): Result
    {
        $jobIds = array_values(array_unique(array_filter($jobIds, static fn(int $id): bool => $id > 0)));
        if ($jobIds === []) {
            return Result::successWithArray([], 'getFailureGroupsForJobs: no job IDs.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<int, array<string, array{count: int, folders: array<string, true>}>> $groups */
        $groups = [];
        $jobIdsJson = Json::encodeValue($jobIds);
        if ($jobIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        // A failed file always keeps its job_files row, which holds its report and log.
        /* sql-identifier: a literal predicate from TaskMonitorTab, with every value bound */
        $fetchResult = $this->sqliteStatementRunner->fetchUntil(
            'WITH capped AS MATERIALIZED (
                 SELECT job_id, seq FROM (
                     SELECT l.job_id, l.seq, ROW_NUMBER() OVER (PARTITION BY l.job_id ORDER BY l.seq) AS position
                     FROM "runtime"."job_listed_files" l
                     WHERE l.job_id IN (SELECT value FROM json_each(:ids))
                       AND ' . TaskMonitorTab::Failed->predicate() . '
                 ) WHERE position <= :limit
             )
             SELECT tfh.id, l.job_id, COALESCE(mf.file_path, tfh.file_path) AS file_path, tfh.file_path AS recorded_path, tfh.report_json,
                    CASE WHEN COALESCE(trim(tfh.report_json), \'\') = \'\' THEN tfh.raw_output END AS raw_output
             FROM capped
             JOIN "runtime"."job_listed_files" l ON l.job_id = capped.job_id AND l.seq = capped.seq
             LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN media_files mf ON mf.id = l.media_file_id',
            [':ids' => [$jobIdsJson, SQLITE3_TEXT], ':limit' => [SettingsRegistry::TASK_MONITOR_FAILURE_ROWS_READ, SQLITE3_INTEGER]],
            'getFailureGroupsForJobs',
            function (array $row) use (&$groups): bool {
                $filePath = RowCast::string($row['file_path'] ?? '');
                $reason = self::failureReason(
                    isset($row['report_json']) ? RowCast::string($row['report_json']) : null,
                    isset($row['raw_output']) ? RowCast::string($row['raw_output']) : '',
                    [$filePath, RowCast::string($row['recorded_path'] ?? '')],
                    $problem,
                );
                if ($problem !== null) {
                    $this->logger->warning(StoredJsonProblem::row('runtime.job_files', 'report_json', RowCast::int($row['id'] ?? null), $problem, 'no report'), LogCategory::forClass(self::class));
                }
                $jobId = RowCast::int($row['job_id'] ?? 0);
                $folder = dirname(PathNormalizer::toUnix($filePath));
                $groups[$jobId][$reason] ??= ['count' => 0, 'folders' => []];
                $groups[$jobId][$reason]['count']++;
                $groups[$jobId][$reason]['folders'][$folder] = true;

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $out = [];
        foreach ($groups as $jobId => $jobGroups) {
            $list = [];
            foreach ($jobGroups as $reason => $group) {
                $folders = array_keys($group['folders']);
                $list[] = [
                    'reason' => (string) $reason,
                    'count'  => $group['count'],
                    'folder' => count($folders) === 1 && $folders[0] !== '.' ? (string) $folders[0] : '',
                ];
            }
            usort($list, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
            $out[$jobId] = $list;
        }

        return Result::successWithArray($out, 'Failure groups loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One failed row's cause: its report's summary, else the first error line of its file
     * log, else "Failed". Mentions of the row's own file are masked.
     *
     * @param list<string> $paths The file's current and recorded paths.
     */
    private static function failureReason(?string $reportJson, string $rawOutput, array $paths, ?string &$problem): string
    {
        $report = FileReport::fromJson($reportJson, $problem);
        $reason = $report !== null && $report->summary !== '' ? $report->summary : self::firstLoggedError($rawOutput);

        return $reason === '' ? 'Failed' : self::maskOwnFile($reason, $paths);
    }

    /**
     * The message of the first error line in a file log, without its level, time, component
     * tags and calling method. Empty when the log holds no error line.
     */
    private static function firstLoggedError(string $rawOutput): string
    {
        if (preg_match(self::LOGGED_ERROR_LINE, $rawOutput, $match) !== 1) {
            return '';
        }
        $message = Cast::toString(preg_replace(self::LOGGED_CALLER_SUFFIX, '', $match[1]));

        return trim(Cast::toString(preg_replace(self::LEADING_COMPONENT_TAGS, '', $message)));
    }

    /**
     * Replaces a failure message's mentions of its own file with an ellipsis, the whole
     * path first and then the bare name, which also covers a destination built from it.
     *
     * @param list<string> $paths The file's current and recorded paths.
     */
    private static function maskOwnFile(string $message, array $paths): string
    {
        $needles = [];
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }
            $needles[$path] = true;
            $needles[PathNormalizer::toUnix($path)] = true;
            $needles[PathNormalizer::baseName($path)] = true;
        }
        $needles = array_filter(array_map('strval', array_keys($needles)), static fn(string $needle): bool => $needle !== '');
        usort($needles, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace($needles, '…', $message);
    }

    /**
     * The current paths of a job's failed files, all of them or the given ones, for a
     * retry that runs the task again over exactly those files.
     *
     * @param list<int> $mediaFileIds Empty for every failed file.
     * @return Result<list<string>>
     */
    public function getFailedFilePathsForJob(int $jobId, array $mediaFileIds = []): Result
    {
        return $this->filePathsForResult($jobId, $mediaFileIds, false);
    }

    /**
     * The current paths of a job's blocked files, all of them or the given ones, for Retry
     * Blocked, which runs the task again over exactly those files. A file is blocked when its
     * reason is one the task declares blocked, as the Blocked tab lists it.
     *
     * @param string $taskClass The run's task, whose declarations say which reasons are blocked.
     * @param list<int> $mediaFileIds Empty for every blocked file.
     * @return Result<list<string>>
     */
    public function getBlockedFilePathsForJob(int $jobId, string $taskClass, array $mediaFileIds = []): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $condition = BlockedReasons::condition($taskClass, 'summary', $allocator);
        $state = '(' . TaskMonitorTab::Blocked->predicate() . ') AND (' . self::blocked($condition, ':job_id') . ') = 1';
        $params = [':job_id' => [$jobId, SQLITE3_INTEGER]] + $condition->bindings;
        $idFilter = '';
        $ids = '';
        if ($mediaFileIds !== []) {
            $in = SqlBoundValues::of(array_values($mediaFileIds), $allocator, SQLITE3_INTEGER);
            $params += $in->bindings;
            $ids = $in->sql;
            $idFilter = ' AND l.media_file_id IN (' . $ids . ')';
        }

        /* sql-identifier: literal predicates from TaskMonitorTab and BlockedReasons and runs of bound placeholders */
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the paths of the blocked files of one run */ DISTINCT COALESCE(mf.file_path, tfh.file_path) AS file_path
             FROM "runtime"."job_listed_files" l
             LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN media_files mf ON mf.id = l.media_file_id
             WHERE l.job_id = :job_id AND ((' . $state . $idFilter . ') OR ' . self::inPickedUnit($state, $ids) . ')',
            $params,
            'getBlockedFilePathsForJob',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithArray(
            array_values(array_filter(array_map(static fn(array $row): string => RowCast::string($row['file_path'] ?? ''), $fetched->getValue()), static fn(string $path): bool => $path !== '')),
            'Blocked files read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The current paths of a job's files that wait for their Detailed MediaInfo, all of them or
     * the given ones, for Read Detailed MediaInfo and Run Again.
     *
     * @param list<int> $mediaFileIds Empty for every file that waits.
     * @return Result<list<string>>
     */
    public function getDetailedMediaInfoWaitPathsForJob(int $jobId, array $mediaFileIds = []): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $wait = self::waitsForDetailedMediaInfo($allocator);
        $params = [':job_id' => [$jobId, SQLITE3_INTEGER]] + $wait->bindings;
        $idFilter = '';
        $ids = '';
        if ($mediaFileIds !== []) {
            $in = SqlBoundValues::of(array_values($mediaFileIds), $allocator, SQLITE3_INTEGER);
            $params += $in->bindings;
            $ids = $in->sql;
            $idFilter = ' AND l.media_file_id IN (' . $ids . ')';
        }

        /* sql-identifier: a literal predicate and runs of bound placeholders */
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the paths of the files of one run that wait for their Detailed MediaInfo */ DISTINCT COALESCE(mf.file_path, tfh.file_path) AS file_path
             FROM "runtime"."job_listed_files" l
             LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
             LEFT JOIN media_files mf ON mf.id = l.media_file_id
             WHERE l.job_id = :job_id AND ((' . $wait->sql . $idFilter . ') OR ' . self::inPickedUnit($wait->sql, $ids) . ')',
            $params,
            'getDetailedMediaInfoWaitPathsForJob',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }

        return Result::successWithArray(
            array_values(array_filter(array_map(static fn(array $row): string => RowCast::string($row['file_path'] ?? ''), $fetched->getValue()), static fn(string $path): bool => $path !== '')),
            NameMark::fromStars('Files that wait for their *Detailed MediaInfo* read.'),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files of each run wait for their Detailed MediaInfo, by job id, for the runs of
     * `$jobIds` that have any, so the Tasks page offers Read Detailed MediaInfo and Run Again.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, int>>
     */
    public function detailedMediaInfoWaitCounts(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No job IDs provided.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::placeholders(array_values($jobIds), $allocator, SQLITE3_INTEGER);
        $wait = self::waitsForDetailedMediaInfo($allocator);

        /* sql-identifier: a literal predicate and runs of bound placeholders */
        $fetched = $this->sqliteStatementRunner->fetchAll(
            'SELECT l.job_id, COUNT(*) AS files
             FROM "runtime"."job_listed_files" l
             JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
             WHERE l.job_id IN (' . $in->sql . ') AND ' . $wait->sql . '
             GROUP BY l.job_id',
            $in->bindings + $wait->bindings,
            'detailedMediaInfoWaitCounts',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $counts = [];
        foreach ($fetched->getValue() as $row) {
            $counts[RowCast::int($row['job_id'] ?? 0)] = RowCast::int($row['files'] ?? 0);
        }

        return Result::successWithArray($counts, NameMark::fromStars('Files that wait for their *Detailed MediaInfo* counted.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the deferred file of `tfh` waits for its Detailed MediaInfo: its sentence, from its
     * report or else from the run's reasons through `r`, is one {@see DetailedMediaInfoCheck}
     * leaves a file out with.
     */
    private static function waitsForDetailedMediaInfo(SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $summary = 'COALESCE(CASE WHEN json_valid(tfh.report_json) THEN json_extract(tfh.report_json, \'$.summary\') END, r.summary)';
        $sentences = SqlFragment::placeholders(DetailedMediaInfoCheck::WAIT_SENTENCES, $allocator, SQLITE3_TEXT);
        $failed = $allocator->next();
        $length = $allocator->next();

        return new SqlFragment(
            "tfh.effect = 'deferred' AND (" . $summary . ' IN (' . $sentences->sql . ') OR substr(' . $summary . ', 1, ' . $length . ') = ' . $failed . ')',
            $sentences->bindings + [
                $failed => [DetailedMediaInfoCheck::READ_FAILED_NOW, SQLITE3_TEXT],
                $length => [mb_strlen(DetailedMediaInfoCheck::READ_FAILED_NOW), SQLITE3_INTEGER],
            ],
        );
    }

    /**
     * The current paths of a job's deferred files, all of them or the given ones, for a
     * retry that runs the task again over exactly those files.
     *
     * @param list<int> $mediaFileIds Empty for every deferred file.
     * @return Result<list<string>>
     */
    public function getDeferredFilePathsForJob(int $jobId, array $mediaFileIds = []): Result
    {
        return $this->filePathsForResult($jobId, $mediaFileIds, true);
    }

    /**
     * Reads the current file paths for one recorded retry subset. A failed file is found by
     * its state, and a deferred one by the effect its `job_files` row records.
     *
     * @param list<int> $mediaFileIds
     * @return Result<list<string>>
     */
    private function filePathsForResult(int $jobId, array $mediaFileIds, bool $deferred): Result
    {
        $params = [':job_id' => [$jobId, SQLITE3_INTEGER]];
        $idFilter = '';
        $ids = '';
        if ($mediaFileIds !== []) {
            $in = SqlBoundValues::of(array_values($mediaFileIds), new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $params += $in->bindings;
            $ids = $in->sql;
            $idFilter = ' AND l.media_file_id IN (' . $ids . ')';
        }

        // Failed always has a predicate, and a missing one picks no file.
        $state = $deferred ? "tfh.effect = 'deferred'" : (TaskMonitorTab::Failed->predicate() ?? '0');
        $picked = '(' . $state . $idFilter . ')';
        /* sql-identifier: a literal predicate from TaskMonitorTab and a run of bound placeholders */
        $fetchResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT /* bulk-read-allow: the paths of the failed or deferred files of one run */ DISTINCT COALESCE(mf.file_path, tfh.file_path) AS file_path
             FROM "runtime"."job_listed_files" l
             LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN media_files mf ON mf.id = l.media_file_id
             WHERE l.job_id = :job_id
               AND (' . $picked . ' OR ' . self::inPickedUnit($state, $ids) . ')',
            $params,
            'filePathsForResult',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $paths = array_values(array_filter(
            array_map(static fn(array $row): string => RowCast::string($row['file_path'] ?? ''), $fetchResult->getValue()),
            static fn(string $path): bool => $path !== '',
        ));

        return Result::successWithArray($paths, 'Retry file paths loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files Run for Real on the files a dry run found takes: the files the dry run would
     * change, failed, or put off, and every file of a season or title that holds one, less the
     * rows a person left out ({@see DryRunLeftOutRows}). A file the dry run found unchanged, or
     * skipped for good, is never taken. Each comes with its path now, `path`, which follows a
     * move a scan recorded, with the path the dry run listed, `listed_path`, which a saved plan
     * names, and with its unit id, or 0 in a run that reports by file.
     *
     * @return Result<list<array{path: string, listed_path: string, unit_id: int}>>
     */
    public function foundFilesOfDryRun(int $jobId): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: literal predicates from this class and DryRunLeftOutRows */
            'SELECT /* bulk-read-allow: the files one dry run found, which its real run takes */ DISTINCT
                    COALESCE(mf.file_path, tfh.file_path) AS file_path,
                    COALESCE(tfh.file_path, mf.file_path) AS listed_path,
                    COALESCE(l.unit_id, 0) AS unit_id
             FROM "runtime"."job_listed_files" l
             LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN media_files mf ON mf.id = l.media_file_id
             WHERE ' . self::foundByDryRun(),
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':left_out_key' => [DryRunLeftOutRows::GROUP_KEY, SQLITE3_TEXT]],
            'foundFilesOfDryRun',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $files = [];
        foreach ($fetched->getValue() as $row) {
            $path = RowCast::string($row['file_path'] ?? '');
            if ($path !== '') {
                $files[] = ['path' => $path, 'listed_path' => RowCast::string($row['listed_path'] ?? '') ?: $path, 'unit_id' => RowCast::int($row['unit_id'] ?? 0)];
            }
        }

        return Result::successWithArray($files, 'The files the dry run found are loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files {@see foundFilesOfDryRun()} takes, a page at a time in the dry run's order: the
     * page after the row at `$afterSeq`, each file with its row's place, at the path it has now.
     *
     * @return Result<list<array{seq: int, path: string}>>
     */
    public function foundFilePageOfDryRun(int $jobId, int $afterSeq, int $limit): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: literal predicates from this class and DryRunLeftOutRows */
            'SELECT l.seq AS seq, COALESCE(mf.file_path, tfh.file_path) AS file_path
             FROM "runtime"."job_listed_files" l
             LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN media_files mf ON mf.id = l.media_file_id
             WHERE ' . self::foundByDryRun() . ' AND l.seq > :after
             ORDER BY l.seq
             LIMIT :limit',
            [
                ':job_id' => [$jobId, SQLITE3_INTEGER],
                ':left_out_key' => [DryRunLeftOutRows::GROUP_KEY, SQLITE3_TEXT],
                ':after' => [$afterSeq, SQLITE3_INTEGER],
                ':limit' => [$limit, SQLITE3_INTEGER],
            ],
            'foundFilePageOfDryRun',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $files = [];
        foreach ($fetched->getValue() as $row) {
            $files[] = ['seq' => RowCast::int($row['seq'] ?? 0), 'path' => RowCast::string($row['file_path'] ?? '')];
        }

        return Result::successWithArray($files, 'A page of the files the dry run found is loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files, and how many seasons or titles, {@see foundFilesOfDryRun()} takes, for the
     * label of its button, without reading their paths.
     *
     * @return Result<array{files: int, units: int}>
     */
    public function foundCountsOfDryRun(int $jobId): Result
    {
        $fetched = $this->sqliteStatementRunner->fetchOne(
            /* sql-identifier: literal predicates from this class and DryRunLeftOutRows */
            'SELECT COUNT(DISTINCT COALESCE(mf.file_path, tfh.file_path)) AS files, COUNT(DISTINCT l.unit_id) AS units
             FROM "runtime"."job_listed_files" l
             LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
             LEFT JOIN media_files mf ON mf.id = l.media_file_id
             WHERE ' . self::foundByDryRun(),
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':left_out_key' => [DryRunLeftOutRows::GROUP_KEY, SQLITE3_TEXT]],
            'foundCountsOfDryRun',
            LogCategory::forClass(self::class),
        );
        if ($fetched->isFailure()) {
            return $fetched;
        }
        $row = $fetched->getValue();

        return Result::successWithArray(
            ['files' => RowCast::int($row['files'] ?? 0), 'units' => RowCast::int($row['units'] ?? 0)],
            'The files the dry run found are counted.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The WHERE of the files a dry run found, over the list `l`, its `job_files` row `tfh`, and
     * its media file `mf`, with `:job_id` and `:left_out_key` bound by the caller.
     */
    private static function foundByDryRun(): string
    {
        $found = '(l.state IN (' . JobFileState::Changed->value . ', ' . JobFileState::Failed->value . ')'
            . ' OR (l.state = ' . JobFileState::Skipped->value . " AND tfh.effect = 'deferred'))";

        return 'l.job_id = :job_id AND (' . $found . ' OR ' . self::inPickedUnit($found, '') . ')'
            . ' AND NOT ' . DryRunLeftOutRows::leftOutTerm(':left_out_key');
    }

    /**
     * Whether the file listed in `l` belongs to a season or title that holds a file in `$state`
     * and, when `$ids` names files, one of those files, so an action that picks files of a run
     * that reports by unit takes whole units. A unit's Retry names the unit by its first file,
     * which need not be the file that failed, as in a title of one renamed file and one failed
     * file, so the two tests read any file of the unit. `$state` reads `l`, `tfh`, `r` and `mf`,
     * `$ids` is a run of bound placeholders or empty for every unit in `$state`, and a run that
     * reports by file lists no unit, so the term adds nothing to it.
     */
    private static function inPickedUnit(string $state, string $ids): string
    {
        $named = $ids === '' ? '' : ' AND l.unit_id IN (
            SELECT n.unit_id FROM "runtime"."job_listed_files" n
            WHERE n.job_id = :job_id AND n.unit_id IS NOT NULL AND n.media_file_id IN (' . $ids . ')
        )';

        return '(l.unit_id IS NOT NULL AND l.unit_id IN (
            SELECT l.unit_id FROM "runtime"."job_listed_files" l
            LEFT JOIN "runtime"."job_files" tfh ON tfh.id = l.job_file_id
            LEFT JOIN "runtime"."job_file_reasons" r ON r.job_id = l.job_id AND r.reason_id = l.reason_id
            LEFT JOIN media_files mf ON mf.id = l.media_file_id
            WHERE l.job_id = :job_id AND l.unit_id IS NOT NULL AND (' . $state . ')
        )' . $named . ')';
    }

    /**
     * The monitor row of one file in a run, found by its own id or by the id of a file it
     * produced, or an empty array when the run does not list it. Its columns are those of
     * {@see getFileHistoryPageForJob()}, so the full pull and the Mercure per-row partial
     * render the same row.
     *
     * @return Result<array<mixed>>
     */
    public function getLatestFileHistoryForJobAndMediaFile(int $jobId, int $mediaFileId): Result
    {
        // A produced file is named only on its source's job_files row, which leads back to
        // the source's list row through the list's media index.
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT ' . self::MONITOR_COLUMNS . '
             FROM "runtime"."job_listed_files" l
             ' . self::MONITOR_JOINS . '
             WHERE l.job_id = :job_id
               AND l.seq = (
                   SELECT MAX(seq) FROM (
                       SELECT seq FROM "runtime"."job_listed_files"
                       WHERE media_file_id = :media_file_id AND job_id = :job_id AND media_file_id > 0
                       UNION ALL
                       SELECT p.seq FROM "runtime"."job_files" w
                       JOIN "runtime"."job_listed_files" p ON p.media_file_id = w.media_file_id AND p.job_id = w.job_id AND p.media_file_id > 0
                       WHERE w.job_id = :job_id AND w.new_media_file_id = :media_file_id
                   )
               )',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'getLatestFileHistoryForJobAndMediaFile',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithArray([], 'No per-file history found for job/media_file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($row, 'Per-file history loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The file a row of this run stands for when the row is no library file and the run changed
     * it, as Write NFO Files' row of a `tvshow.nfo` or an `album.nfo` is, or null for any other
     * row. A dry run's row would change its file and changed nothing, so it names none. The task
     * monitor opens the file through it, so a request names no path of its own.
     *
     * @return Result<WrittenSidecar|null>
     */
    public function findWrittenRowFile(int $jobId, int $jobFileId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT file_path, COALESCE(resolved_at, created_at) AS written_at, report_json
             FROM "runtime"."job_files"
             WHERE id = :id
               AND job_id = :job_id
               AND COALESCE(media_file_id, 0) = 0
               AND effect = \'changed\'',
            [':id' => [$jobFileId, SQLITE3_INTEGER], ':job_id' => [$jobId, SQLITE3_INTEGER]],
            'findWrittenRowFile',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();
        $path = is_array($row) ? Cast::toString($row['file_path'] ?? '') : '';
        // The row's report keeps the file's time and size right after the write, because a row
        // that stands for no library file has no event to keep them.
        $report = $path === '' ? null : FileReport::fromJson(is_array($row) && is_string($row['report_json'] ?? null) ? $row['report_json'] : null, $reportProblem);
        $written = $path === ''
            ? null
            : new WrittenSidecar(PathNormalizer::baseName($path), $path, Cast::toString($row['written_at'] ?? ''), $report?->written);

        return Result::successWithNullableObject($written, WrittenSidecar::class, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The run whose row for this library file last carried a timeline, which a skip leaves for
     * Choose Where to Cut, or 0 when no run's row does. The file's menu opens the dialog on it.
     *
     * @return Result<int>
     */
    public function findLatestTimelineJob(int $mediaFileId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT job_id FROM "runtime"."job_files"
             WHERE media_file_id = :media_file_id
               AND CASE WHEN json_valid(report_json) THEN json_extract(report_json, \'$.adjustment.kind\') END = \'timeline\'
             ORDER BY id DESC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findLatestTimelineJob',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();

        return Result::successWithInt(is_array($row) ? Cast::toInt($row['job_id'] ?? 0) : 0, 'Read the run that left a timeline for the file.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the last run that left a timeline for library file `$mediaFileId` skipped it, as a
     * split skips a file in which it finds no break, which the file menu's Episode Cuts asks.
     *
     * @return Result<bool>
     */
    public function latestTimelineSkipped(int $mediaFileId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT status FROM "runtime"."job_files"
             WHERE media_file_id = :media_file_id
               AND CASE WHEN json_valid(report_json) THEN json_extract(report_json, \'$.adjustment.kind\') END = \'timeline\'
             ORDER BY id DESC',
            [':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'latestTimelineSkipped',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();

        return Result::successWithBool(is_array($row) && ($row['status'] ?? null) === 'skipped', 'Read whether the last timeline of the file was a skip.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The report of a job's row for one library file, with the row's path, or an empty array when
     * the job has no row for the file. Choose Where to Cut reads the timeline a skip left in it.
     *
     * @return Result<array{path: string, report: FileReport|null}|array{}>
     */
    public function findFileReport(int $jobId, int $mediaFileId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT file_path, report_json FROM "runtime"."job_files"
             WHERE job_id = :job_id AND media_file_id = :media_file_id
             ORDER BY id DESC',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':media_file_id' => [$mediaFileId, SQLITE3_INTEGER]],
            'findFileReport',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }
        $row = $fetchResult->getValue();
        if (!is_array($row)) {
            return Result::successWithArray([], 'No row of the job for the file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $report = FileReport::fromJson(is_string($row['report_json'] ?? null) ? $row['report_json'] : null, $problem);

        return Result::successWithArray(['path' => Cast::toString($row['file_path'] ?? ''), 'report' => $report], 'Read the report of the file.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Returns one `job_files` row of a job, which the task log modal names by its id.
     *
     * @return Result<array<mixed>>
     */
    public function getFileHistoryByIdForJob(int $jobId, int $fileHistoryId): Result
    {
        $fetchResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT
                tfh.id,
                tfh.job_id,
                tfh.media_file_id,
                tfh.new_media_file_id,
                tfh.status,
                tfh.created_at,
                mf.file_path,
                mf.filename,
                nmf.file_path AS new_file_path,
                nmf.filename  AS new_filename
             FROM "runtime"."job_files" tfh
             LEFT JOIN media_files mf  ON mf.id = tfh.media_file_id
             LEFT JOIN media_files nmf ON nmf.id = tfh.new_media_file_id
             WHERE tfh.job_id = :job_id
               AND tfh.id = :history_id',
            [':job_id' => [$jobId, SQLITE3_INTEGER], ':history_id' => [$fileHistoryId, SQLITE3_INTEGER]],
            'getFileHistoryByIdForJob',
            LogCategory::forClass(self::class),
        );

        if ($fetchResult->isFailure()) {
            return $fetchResult;
        }

        $row = $fetchResult->getValue();
        if ($row === null) {
            return Result::successWithArray([], 'No per-file history found for job/history ID.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($row, 'Per-file history by ID loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
