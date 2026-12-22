<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\HeldOutputTemps;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Manage\AcceptStagedOutput;

/**
 * The `staged_outputs` table, originals whose verified outputs wait for Accept or Reject,
 * and the rejections a user asked a task to remember.
 *
 * The table grows only while files wait for a decision and shrinks with each one, so a
 * whole-table read is bounded by what the user has left undecided, never by the library.
 * A rejection is a `task_processed_files` row with status {@see REJECTED_STATUS}, which the
 * processed memory does not count as processed. See docs/TASK_ENGINE.md "Staged output".
 */
class StagedOutputRepository implements HeldOutputTemps
{
    private const string CATEGORY = self::class;

    /**
     * The review reason of a row a run records before it installs its output at once, which stays
     * only when that install did not finish. While the run that wrote it is still working, its
     * install may be moving the files, so {@see idsBeingAccepted()} keeps Accept and Reject off it.
     */
    public const string INSTALL_UNFINISHED = 'The run stopped or failed while it put this output in place, so part of it may already be in the folder. Accept puts the rest in place, and Reject puts back everything the run moved, so the folder holds the original and its files as it did before.';

    /** The `task_processed_files.status` of a file whose task skips it because it was rejected. */
    public const string REJECTED_STATUS = 'rejected';

    /** The status a live run writes for a file it evaluated, which Accept writes for it. */
    private const string ACCEPTED_STATUS = 'evaluated';

    /** The SQL function that gives a path's file name, which the File order sorts by. */
    private const string FILE_NAME_FUNCTION = 'tabularr_staged_file_name';

    /** The SQL function that gives a path's file name lowercased, which the search matches. */
    private const string NAME_KEY_FUNCTION = 'tabularr_staged_name_key';

    /** The SQL function that says whether two paths name one file on this computer's disks. */
    private const string SAME_PATH_FUNCTION = 'tabularr_staged_same_path';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    private readonly SqliteConnection $db;

    private bool $functionsRegistered = false;

    public function __construct(
        MainDatabase     $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
        private readonly TaskRegistry $taskRegistry,
        private readonly ResultHandler $resultHandler,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Records that a run holds these outputs for the original, and returns the new row id.
     *
     * The unique key on task and file refuses a second row, which is the database's half of
     * the rule that two outputs never pile up for one file. A refused row is a failure, so
     * the caller deletes the output it could not record. `$reviewReason` says why a task
     * staged an output it was unsure of, and is null when Finished Output at Always Wait is the reason.
     *
     * @param list<StagedFile> $files
     * @return Result<int>
     */
    public function stage(
        int         $jobId,
        string      $taskKey,
        int         $mediaFileId,
        string      $sourcePath,
        int         $sourceSize,
        int         $sourceMtime,
        array       $files,
        ?FileReport $report,
        int         $bytes,
        ?string     $reviewReason = null,
    ): Result {
        $outputsJson = StagedOutput::filesToJson($files);
        if ($outputsJson === null) {
            return Result::invalidJsonFailure('Could not encode staged_outputs.outputs_json as JSON: ' . json_last_error_msg());
        }

        $insertResult = $this->sqliteStatementRunner->execute(
            'INSERT INTO staged_outputs
                (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, report_json, bytes, staged_at, review_reason)
             VALUES (:job, :task, :file, :source, :size, :mtime, :outputs, :report, :bytes, :at, :reason)
             ON CONFLICT (task_key, media_file_id) DO NOTHING',
            [
                ':job'     => [$jobId, SQLITE3_INTEGER],
                ':task'    => [$taskKey, SQLITE3_TEXT],
                ':file'    => [$mediaFileId, SQLITE3_INTEGER],
                ':source'  => [$sourcePath, SQLITE3_TEXT],
                ':size'    => [$sourceSize, SQLITE3_INTEGER],
                ':mtime'   => [$sourceMtime, SQLITE3_INTEGER],
                ':outputs' => [$outputsJson, SQLITE3_TEXT],
                ':report'  => [$report?->toJson(), $report === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':bytes'   => [$bytes, SQLITE3_INTEGER],
                ':at'      => [DbClock::now(), SQLITE3_TEXT],
                ':reason'  => [$reviewReason, $reviewReason === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'stage',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($insertResult->isFailure()) {
            return $insertResult;
        }
        if ($insertResult->getValue() === 0) {
            return Result::logicFailure(
                'This task already holds a staged output for ' . LogText::path($sourcePath) . '.',
            )->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $idResult = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT id FROM staged_outputs WHERE task_key = :task AND media_file_id = :file',
            [':task' => [$taskKey, SQLITE3_TEXT], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'stage id',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($idResult->isFailure()) {
            return $idResult;
        }

        return Result::successWithInt($idResult->getValue(), 'Output staged.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The ids of the originals this task holds staged output for, as a set, so one read
     * serves a whole run's skip check.
     *
     * @return Result<array<int, true>>
     */
    public function stagedFileIdsForTask(string $taskKey): Result
    {
        $listResult = $this->sqliteStatementRunner->fetchColumnList(
            'SELECT media_file_id FROM staged_outputs WHERE task_key = :task',
            [':task' => [$taskKey, SQLITE3_TEXT]],
            'stagedFileIdsForTask',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $ids = [];
        foreach ($listResult->getValue() as $id) {
            $ids[$id] = true;
        }

        return Result::successWithArray($ids, 'Staged file IDs loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The tasks whose output waits for each original, keyed by the original's file ID, so one read
     * serves a whole run of a task that changes files, which passes over a file whose output from
     * another task waits. Each list is in key order.
     *
     * @return Result<array<int, list<string>>>
     */
    public function stagedTaskKeysByFile(): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT media_file_id, task_key FROM staged_outputs ORDER BY media_file_id, task_key',
            [],
            'stagedTaskKeysByFile',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $keys = [];
        foreach ($rowsResult->getValue() as $row) {
            $keys[RowCast::int($row['media_file_id'] ?? null)][] = RowCast::string($row['task_key'] ?? null);
        }

        return Result::successWithArray($keys, 'Staged task keys loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The tasks whose output waits for the original at this path, in key order, matched as this
     * computer's disks match a path. The table holds only what the user has left undecided, so
     * comparing every row is bounded by that.
     *
     * @return Result<list<string>>
     */
    public function taskKeysWaitingAt(string $path): Result
    {
        $registered = $this->registerFunctions();
        if ($registered->isFailure()) {
            return $registered;
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT task_key FROM staged_outputs WHERE ' . self::SAME_PATH_FUNCTION . '(source_path, :path) = 1 ORDER BY task_key',
            [':path' => [$path, SQLITE3_TEXT]],
            'taskKeysWaitingAt',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }
        $keys = array_map(static fn(array $row): string => RowCast::string($row['task_key'] ?? null), $rowsResult->getValue());

        return Result::successWithArray(array_values($keys), 'Staged task keys at a path loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Whether an output of the task waits in place of the file at `$path`, or of any task when
     * `$taskKey` is ''. A read that fails answers true, so a caller that deletes what a waiting
     * output needs deletes nothing.
     */
    public function mayWaitAt(string $path, string $taskKey): bool
    {
        $keys = $this->taskKeysWaitingAt($path);

        return $keys->isFailure() || ($taskKey === '' ? $keys->getValue() !== [] : in_array($taskKey, $keys->getValue(), true));
    }

    /**
     * Whether an output of this task waits for any file, which the unique key on the task and
     * the file answers without reading the table.
     *
     * @return Result<int> 1 when one waits.
     */
    public function hasWaiting(string $taskKey): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM staged_outputs WHERE task_key = :task)',
            [':task' => [$taskKey, SQLITE3_TEXT]],
            'hasWaiting',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * The rows of `$taskKey` whose original was at this path, in id order, matched as this
     * computer's disks match a path. A file another program changed while its output waited has a
     * new row at the same path, so a run finds the output it replaces by the path. The task's key
     * narrows the read to that task's undecided rows.
     *
     * @return Result<list<StagedOutput>>
     */
    public function findWaitingAt(string $taskKey, string $path): Result
    {
        $registered = $this->registerFunctions();
        if ($registered->isFailure()) {
            return $registered;
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT * FROM staged_outputs WHERE task_key = :task AND ' . self::SAME_PATH_FUNCTION . '(source_path, :path) = 1 ORDER BY id',
            [':task' => [$taskKey, SQLITE3_TEXT], ':path' => [$path, SQLITE3_TEXT]],
            'findWaitingAt',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $outputs = [];
        foreach ($rowsResult->getValue() as $row) {
            $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $outputs[] = $decoded->getValue();
        }

        return Result::successWithArray($outputs, 'Staged outputs at a path read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Every row waiting for a decision, newest first. The table holds only what the user has
     * left undecided, so reading all of it is bounded by that and never by the library.
     *
     * @return Result<list<StagedOutput>>
     */
    public function listWaiting(): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT * FROM staged_outputs ORDER BY staged_at DESC, id DESC',
            [],
            'listWaiting',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $outputs = [];
        foreach ($rowsResult->getValue() as $row) {
            $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $outputs[] = $decoded->getValue();
        }

        return Result::successWithArray($outputs, 'Staged outputs listed.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * What every waiting row adds up to, for the Staged Files page's totals, task pills, and run
     * menu, read in SQL so the page never decodes a row it does not show. A row its own run is
     * installing, one of `$installingIds`, waits for nobody, so no sum holds it, as
     * {@see countWaiting()} leaves it out of the top bar's count.
     *
     * @param array<int, true> $installingIds
     * @return Result<WaitingRowsSummary>
     */
    public function waitingSummary(array $installingIds = []): Result
    {
        $registered = $this->registerFunctions();
        if ($registered->isFailure()) {
            return $registered;
        }
        $installing = [':installing' => [self::idsJson($installingIds), SQLITE3_TEXT]];
        $waits = 's.id NOT IN (SELECT value FROM json_each(:installing))';
        // Each row's files are read once, in `d`, because the sums below use what a row replaces
        // several times, and reading a row's files again for each sum read every waiting row's
        // JSON about eleven times, which took 455 ms of a 720 ms read of 20,000 rows.
        $takes = self::takesOriginalSql();
        $trashed = self::trashedBytesSql();
        // A row replaces a file when it takes the original away or sends a file at one of its
        // names to the trash, as StagedFilesPresenter decides, and every other row only adds files,
        // whose size the page counts apart from the originals and the outputs.
        $replaces = '(d.replaced > 0 OR d.takes)';
        // The order a task or a run first appears in when the rows are read newest first.
        $newest = "MAX(s.staged_at || '|' || printf('%020d', s.id))";
        /* sql-identifier: takesOriginalSql(), trashedBytesSql() and $waits are fixed SQL text of this class */
        $totals = $this->sqliteStatementRunner->fetchOne(
            "WITH f AS MATERIALIZED (SELECT s.bytes, s.source_size, s.review_reason, {$takes} AS takes, {$trashed} AS trashed
                                       FROM staged_outputs s WHERE {$waits}),
                  d AS MATERIALIZED (SELECT bytes, review_reason, takes, (CASE WHEN takes THEN source_size ELSE 0 END) + trashed AS replaced FROM f)
             SELECT COUNT(*) AS waiting, COALESCE(SUM(d.replaced), 0) AS originals,
                    COALESCE(SUM(CASE WHEN {$replaces} THEN d.bytes ELSE 0 END), 0) AS outputs,
                    COALESCE(SUM(CASE WHEN {$replaces} THEN 0 ELSE d.bytes END), 0) AS added,
                    COALESCE(SUM(CASE WHEN {$replaces} THEN 1 ELSE 0 END), 0) AS replacing,
                    COALESCE(SUM(d.review_reason IS NOT NULL), 0) AS needs_look
               FROM d",
            $installing,
            'waitingSummary',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($totals->isFailure()) {
            return $totals;
        }
        /* sql-identifier: $waits and $newest are fixed SQL text of this method */
        $tasks = $this->sqliteStatementRunner->fetchAll(
            "SELECT s.task_key, COUNT(*) AS waiting FROM staged_outputs s WHERE {$waits} GROUP BY s.task_key ORDER BY {$newest} DESC",
            $installing,
            'waitingSummary tasks',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($tasks->isFailure()) {
            return $tasks;
        }
        /* sql-identifier: $waits and $newest are fixed SQL text of this method */
        $runs = $this->sqliteStatementRunner->fetchAll(
            "SELECT s.job_id, MAX(s.task_key) AS task_key, COUNT(*) AS waiting, MAX(s.staged_at) AS staged_at FROM staged_outputs s WHERE {$waits} GROUP BY s.job_id ORDER BY {$newest} DESC",
            $installing,
            'waitingSummary runs',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($runs->isFailure()) {
            return $runs;
        }
        $row = $totals->getValue() ?? [];

        return Result::successWithObject(new WaitingRowsSummary(
            RowCast::int($row['waiting'] ?? null),
            RowCast::int($row['originals'] ?? null),
            RowCast::int($row['outputs'] ?? null),
            RowCast::int($row['needs_look'] ?? null),
            array_map(static fn(array $task): array => ['taskKey' => RowCast::string($task['task_key'] ?? null), 'count' => RowCast::int($task['waiting'] ?? null)], $tasks->getValue()),
            array_map(static fn(array $run): array => [
                'jobId'    => RowCast::int($run['job_id'] ?? null),
                'taskKey'  => RowCast::string($run['task_key'] ?? null),
                'count'    => RowCast::int($run['waiting'] ?? null),
                'stagedAt' => RowCast::string($run['staged_at'] ?? null),
            ], $runs->getValue()),
            RowCast::int($row['added'] ?? null),
            RowCast::int($row['replacing'] ?? null),
        ), 'Waiting rows summed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * One page of the waiting rows `$filter` names, in `$order`, and how many rows the filter
     * names. Only the page's rows are decoded. A page past the last is the last page, and the
     * page read is returned with the rows. Rows that tie in the order stay newest first.
     *
     * A row its own run is installing waits for nobody, so it is on no page and in no total, as
     * {@see waitingSummary()} counts it in no sum. The first page carries the ones the filter names
     * apart, as `installing`, so the page can still list them.
     *
     * @param array<int, true> $installingIds
     * @return Result<array{total: int, page: int, rows: list<StagedOutput>, installing: list<StagedOutput>}>
     */
    public function waitingPage(WaitingRowsFilter $filter, WaitingRowsOrder $order, bool $descending, int $page, int $pageSize, array $installingIds = []): Result
    {
        $ids = $this->waitingPageIds($filter, $order, $descending, $page, $pageSize, $installingIds);
        if ($ids->isFailure()) {
            return $ids;
        }
        $found = $ids->getValue();
        $rows = $this->rowsById([...$found['rows'], ...$found['installing']]);
        if ($rows->isFailure()) {
            return $rows;
        }
        $byId = $rows->getValue();
        $inOrder = ['rows' => [], 'installing' => []];
        foreach (['rows', 'installing'] as $list) {
            foreach ($found[$list] as $id) {
                if (isset($byId[$id])) {
                    $inOrder[$list][] = $byId[$id];
                }
            }
        }

        return Result::successWithArray(['total' => $found['total'], 'page' => $found['page'], 'rows' => $inOrder['rows'], 'installing' => $inOrder['installing']], 'A page of staged outputs read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The IDs of the rows {@see waitingPage()} reads, in the same order, with no row decoded, so a
     * page that already shows most of them reads in full only the rows it does not hold or that
     * changed.
     *
     * @param array<int, true> $installingIds
     * @return Result<array{total: int, page: int, rows: list<int>, installing: list<int>}>
     */
    public function waitingPageIds(WaitingRowsFilter $filter, WaitingRowsOrder $order, bool $descending, int $page, int $pageSize, array $installingIds = []): Result
    {
        $registered = $this->registerFunctions();
        if ($registered->isFailure()) {
            return $registered;
        }
        $where = '(:task = \'\' OR s.task_key = :task)
              AND (:needs_look = 0 OR s.review_reason IS NOT NULL)
              AND (:job = 0 OR s.job_id = :job)
              AND (:search = \'\' OR instr(' . self::searchTextSql() . ', :search) > 0)
              AND (s.id IN (SELECT value FROM json_each(:installing))) = ';
        $bindings = [
            ':task'       => [$filter->taskKey, SQLITE3_TEXT],
            ':needs_look' => [$filter->needsLook ? 1 : 0, SQLITE3_INTEGER],
            ':installing' => [self::idsJson($installingIds), SQLITE3_TEXT],
            ':job'        => [$filter->jobId, SQLITE3_INTEGER],
            ':search'     => [$filter->search, SQLITE3_TEXT],
        ];
        /* sql-identifier: the WHERE clause is fixed SQL text of this method */
        $counted = $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(*) FROM staged_outputs s WHERE {$where} 0",
            $bindings,
            'waitingPage count',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($counted->isFailure()) {
            return $counted;
        }
        $total = $counted->getValue();
        $pageSize = max(1, $pageSize);
        $page = min(max(1, $page), max(1, (int) ceil($total / $pageSize)));
        $ordered = self::orderSql($order, $descending);
        /* sql-identifier: the WHERE clause and orderSql() are fixed SQL text of this class */
        $rows = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT s.id FROM staged_outputs s WHERE {$where} 0 ORDER BY {$ordered} LIMIT :limit OFFSET :offset",
            $bindings + [':limit' => [$pageSize, SQLITE3_INTEGER], ':offset' => [($page - 1) * $pageSize, SQLITE3_INTEGER]],
            'waitingPage',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $installing = [];
        if ($installingIds !== [] && $page === 1 && !$filter->needsLook) {
            /* sql-identifier: the WHERE clause and orderSql() are fixed SQL text of this class */
            $installingRows = $this->sqliteStatementRunner->fetchColumnList(
                "SELECT s.id FROM staged_outputs s WHERE {$where} 1 ORDER BY {$ordered}",
                $bindings,
                'waitingPage installing',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($installingRows->isFailure()) {
                return $installingRows;
            }
            $installing = array_map(RowCast::int(...), $installingRows->getValue());
        }

        return Result::successWithArray(['total' => $total, 'page' => $page, 'rows' => array_map(RowCast::int(...), $rows->getValue()), 'installing' => $installing], 'The IDs of a page of staged outputs read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The rows with these IDs, decoded, by ID. An ID with no row is left out, because a decision
     * removed it since the IDs were read.
     *
     * @param list<int> $ids
     * @return Result<array<int, StagedOutput>>
     */
    public function rowsById(array $ids): Result
    {
        if ($ids === []) {
            return Result::successWithArray([], 'No staged outputs to read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $found = $this->findMany($ids);
        if ($found->isFailure()) {
            return $found;
        }
        $byId = [];
        foreach ($found->getValue() as $row) {
            $byId[$row->id] = $row;
        }

        return Result::successWithArray($byId, 'Staged outputs read by ID.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The bytes Accept replaces for row `s`, as {@see StagedOutput::replacedBytes()} counts them:
     * the original's size when the row takes the original away, as
     * {@see StagedOutput::removesOriginal()} decides, and the size each file of the row sends to the
     * trash, except part 1's own entry and an archive entry of the original itself. An entry that
     * names no temp path or no known role is not a file of the row, as {@see StagedFile::fromArray()}
     * reads it.
     */
    private static function replacedBytesSql(): string
    {
        return "(CASE WHEN " . self::takesOriginalSql() . " THEN s.source_size ELSE 0 END + " . self::trashedBytesSql() . ")";
    }

    /**
     * The size each file of row `s` sends to the trash, except part 1's own entry and an archive
     * entry of the original itself, the part of {@see replacedBytesSql()} besides the original.
     */
    private static function trashedBytesSql(): string
    {
        $files = self::rowFilesSql();
        $archivesOriginal = self::archivesOriginalSql();

        return "COALESCE((SELECT SUM(COALESCE(CAST(json_extract(f.value, '$.source_size') AS INTEGER), 0))
               FROM {$files}
                AND json_extract(f.value, '$.role') <> '" . StagedFileRole::ReplacedPart->value . "'
                AND NOT {$archivesOriginal}), 0)";
    }

    /**
     * Whether row `s` takes its original away, as {@see StagedOutput::removesOriginal()} decides:
     * a file of a role that replaces it, a part of a split, or an archive entry of the original.
     */
    private static function takesOriginalSql(): string
    {
        $takesOriginal = implode(', ', array_map(
            static fn(StagedFileRole $role): string => "'" . $role->value . "'",
            array_filter(StagedFileRole::cases(), static fn(StagedFileRole $role): bool => $role->replaces() || $role === StagedFileRole::Part || $role === StagedFileRole::ReplacedPart),
        ));

        return "EXISTS (SELECT 1 FROM " . self::rowFilesSql() . "
                AND (json_extract(f.value, '$.role') IN ({$takesOriginal}) OR " . self::archivesOriginalSql() . "))";
    }

    /** The files of row `s` as `f`, each an entry with a temp path and a known role. */
    private static function rowFilesSql(): string
    {
        $roles = implode(', ', array_map(static fn(StagedFileRole $role): string => "'" . $role->value . "'", StagedFileRole::cases()));

        return "json_each(CASE WHEN json_valid(s.outputs_json) AND json_type(s.outputs_json) = 'array' THEN s.outputs_json ELSE '[]' END) f
              WHERE json_type(f.value) = 'object'
                AND COALESCE(json_extract(f.value, '$.temp_path'), '') <> ''
                AND json_extract(f.value, '$.role') IN ({$roles})";
    }

    /** Whether file `f` of row `s` is the archive entry of the row's own original. */
    private static function archivesOriginalSql(): string
    {
        return "(json_extract(f.value, '$.role') = '" . StagedFileRole::Archive->value . "'
                         AND " . self::SAME_PATH_FUNCTION . "(json_extract(f.value, '$.temp_path'), s.source_path))";
    }

    /**
     * The text the search matches for row `s`: the original's file name and the file name of
     * each file the row puts in place, lowercased and joined by spaces.
     */
    private static function searchTextSql(): string
    {
        $roles = implode(', ', array_map(
            static fn(StagedFileRole $role): string => "'" . $role->value . "'",
            array_filter(StagedFileRole::cases(), static fn(StagedFileRole $role): bool => $role->holdsTemp()),
        ));

        return '(' . self::NAME_KEY_FUNCTION . "(s.source_path) || COALESCE((SELECT ' ' || group_concat(" . self::NAME_KEY_FUNCTION . "(COALESCE(json_extract(f.value, '$.final_path'), '')), ' ')
               FROM json_each(CASE WHEN json_valid(s.outputs_json) AND json_type(s.outputs_json) = 'array' THEN s.outputs_json ELSE '[]' END) f
              WHERE json_type(f.value) = 'object'
                AND COALESCE(json_extract(f.value, '$.temp_path'), '') <> ''
                AND json_extract(f.value, '$.role') IN ({$roles})), ''))";
    }

    /**
     * The ORDER BY of `$order`. Rows that tie stay newest first, and a row that replaces no bytes
     * has no percentage, so it sorts after every other row ascending and before them descending.
     */
    private static function orderSql(WaitingRowsOrder $order, bool $descending): string
    {
        $direction = $descending ? 'DESC' : 'ASC';
        $replaced = self::replacedBytesSql();
        $column = match ($order) {
            WaitingRowsOrder::Date    => "s.staged_at {$direction}",
            WaitingRowsOrder::File    => self::FILE_NAME_FUNCTION . '(s.source_path) COLLATE ' . NaturalCollation::NAME . " {$direction}",
            // A row that replaces nothing leads its size column with the size it adds.
            WaitingRowsOrder::Size    => "COALESCE(NULLIF({$replaced}, 0), s.bytes) {$direction}",
            WaitingRowsOrder::Percent => "({$replaced} = 0) {$direction}, s.bytes * 1.0 / NULLIF({$replaced}, 0) {$direction}",
        };

        return $column . ', s.staged_at DESC, s.id DESC';
    }

    /**
     * Registers the functions and the collation the page's SQL calls on this connection, once.
     *
     * @return Result<null>
     */
    private function registerFunctions(): Result
    {
        if ($this->functionsRegistered) {
            return Result::success();
        }
        $name = static fn(mixed $path): string => basename(PathNormalizer::toUnix(is_string($path) ? $path : ''));
        $registered = $this->db->createFunction(self::FILE_NAME_FUNCTION, $name, 1, SQLITE3_DETERMINISTIC)
            && $this->db->createFunction(self::NAME_KEY_FUNCTION, static fn(mixed $path): string => mb_strtolower($name($path)), 1, SQLITE3_DETERMINISTIC)
            && $this->db->createFunction(
                self::SAME_PATH_FUNCTION,
                static fn(mixed $a, mixed $b): int => is_string($a) && is_string($b) && PathNormalizer::equalsOnDisk($a, $b) ? 1 : 0,
                2,
                SQLITE3_DETERMINISTIC,
            )
            && $this->db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...));
        if (!$registered) {
            return Result::databaseFailure(NameMark::fromStars('The functions that read the *Staged Files* page could not be registered.'))
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $this->functionsRegistered = true;

        return Result::success();
    }

    /** @param array<int, true> $ids */
    private static function idsJson(array $ids): string
    {
        return Json::encodeValue(array_keys($ids)) ?? '[]';
    }

    /**
     * The SQL condition that holds for a row `s` that waits for a decision, which is every row
     * except one whose own run is putting its output in place right now, as
     * {@see idsBeingInstalled()} tells it. `IS NOT` compares a row without a review reason as a
     * value, where `=` inside a NOT would make the whole condition NULL and leave the row out.
     */
    private static function waitsSql(): string
    {
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        return '(s.review_reason IS NOT :installing OR NOT EXISTS (
                    SELECT 1 FROM jobs j WHERE j.id = s.job_id AND j.status NOT IN (' . JobLifecycle::terminalSqlList() . ')))';
    }

    /**
     * How many originals wait for a decision, for the top bar.
     *
     * @return Result<int>
     */
    public function countWaiting(): Result
    {
        /* sql-identifier: waitsSql() is fixed SQL text of this class */
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(*) FROM staged_outputs s WHERE ' . self::waitsSql(),
            [':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT]],
            'countWaiting',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Writes a row's files again, as {@see StagedInstallPreparer} brought them up to date before
     * the install, so a run that stops partway leaves a row that names every file it moves, and as
     * {@see StagedCopyReplacer} puts an edited copy in the place of the one that waited. `$bytes`
     * is the size of the row's outputs once a file of another size took the place of one, or null
     * when the files kept their sizes.
     *
     * @param list<StagedFile> $files
     * @return Result<int> The rows changed.
     */
    public function replaceFiles(int $id, array $files, ?int $bytes = null): Result
    {
        $outputsJson = StagedOutput::filesToJson($files);
        if ($outputsJson === null) {
            return Result::invalidJsonFailure('Could not encode staged_outputs.outputs_json as JSON: ' . json_last_error_msg());
        }

        return $bytes === null
            ? $this->sqliteStatementRunner->execute(
                'UPDATE staged_outputs SET outputs_json = :outputs WHERE id = :id',
                [':outputs' => [$outputsJson, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
                'replaceFiles',
                LogCategory::forClass(self::CATEGORY),
            )
            : $this->sqliteStatementRunner->execute(
                'UPDATE staged_outputs SET outputs_json = :outputs, bytes = :bytes WHERE id = :id',
                [':outputs' => [$outputsJson, SQLITE3_TEXT], ':bytes' => [$bytes, SQLITE3_INTEGER], ':id' => [$id, SQLITE3_INTEGER]],
                'replaceFiles',
                LogCategory::forClass(self::CATEGORY),
            );
    }

    /**
     * How many files each of these runs still has waiting for a decision, keyed by job id. A run
     * with none is left out.
     *
     * @param list<int> $jobIds
     * @return Result<array<int, int>>
     */
    public function countsByJob(array $jobIds): Result
    {
        if ($jobIds === []) {
            return Result::successWithArray([], 'No runs to count.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $jobIdsJson = Json::encodeValue(array_values($jobIds));
        if ($jobIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        /* sql-identifier: waitsSql() is fixed SQL text of this class */
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT s.job_id, COUNT(*) AS waiting FROM staged_outputs s
             WHERE s.job_id IN (SELECT value FROM json_each(:ids)) AND ' . self::waitsSql() . ' GROUP BY s.job_id',
            [':ids' => [$jobIdsJson, SQLITE3_TEXT], ':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT]],
            'countsByJob',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $counts = [];
        foreach ($rowsResult->getValue() as $row) {
            $counts[RowCast::int($row['job_id'] ?? null)] = RowCast::int($row['waiting'] ?? null);
        }

        return Result::successWithArray($counts, 'Staged counts loaded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The size of every output waiting for a decision, for the size warning. It reads the
     * recorded sizes and never walks the disk.
     *
     * @return Result<int>
     */
    public function totalBytes(): Result
    {
        /* sql-identifier: waitsSql() is fixed SQL text of this class */
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COALESCE(SUM(s.bytes), 0) FROM staged_outputs s WHERE ' . self::waitsSql(),
            [':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT]],
            'totalBytes',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return Result<StagedOutput|null> */
    public function find(int $id): Result
    {
        $rowResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM staged_outputs WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'find',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowResult->isFailure()) {
            return $rowResult;
        }
        $row = $rowResult->getValue();

        if ($row === null) {
            return Result::successWithNullableObject(null, StagedOutput::class, 'Staged output read.', LogLevel::Debug);
        }
        $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }
        return Result::successWithNullableObject($decoded->getValue(), StagedOutput::class, 'Staged output read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The row of `$taskKey` that waits for library file `$mediaFileId`, or null when none does. The
     * unique key on the two answers it, so a question about one file never reads the whole table.
     *
     * @return Result<StagedOutput|null>
     */
    public function findWaitingFor(string $taskKey, int $mediaFileId): Result
    {
        $rowResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM staged_outputs WHERE task_key = :task AND media_file_id = :file',
            [':task' => [$taskKey, SQLITE3_TEXT], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'findWaitingFor',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowResult->isFailure()) {
            return $rowResult;
        }
        $row = $rowResult->getValue();
        if ($row === null) {
            return Result::successWithNullableObject(null, StagedOutput::class, 'No staged output waits for the file.', LogLevel::Debug);
        }
        $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }

        return Result::successWithNullableObject($decoded->getValue(), StagedOutput::class, 'Staged output read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The waiting rows of these library files whose report names subtitle tracks the run wrote,
     * oldest first, which Edit Subtitles lists with each video. The table holds only what the user
     * has left undecided, as {@see listWaiting()} says, so it is read whole, and only the rows that
     * name such tracks are decoded.
     *
     * @param list<int> $mediaFileIds
     * @return Result<list<StagedOutput>>
     */
    public function findWaitingWithSubtitleOutputs(array $mediaFileIds): Result
    {
        if ($mediaFileIds === []) {
            return Result::successWithArray([], 'No files asked about.', LogLevel::Debug);
        }
        $idsJson = Json::encodeValue(array_values($mediaFileIds));
        if ($idsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            "SELECT * FROM staged_outputs
              WHERE media_file_id IN (SELECT value FROM json_each(:ids))
                AND json_extract(report_json, '$.subtitle_outputs') IS NOT NULL
              ORDER BY staged_at, id",
            [':ids' => [$idsJson, SQLITE3_TEXT]],
            'findWaitingWithSubtitleOutputs',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $outputs = [];
        foreach ($rowsResult->getValue() as $row) {
            $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $outputs[] = $decoded->getValue();
        }

        return Result::successWithArray($outputs, 'Staged outputs with subtitle tracks read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The rows with these ids, in id order. An id with no row is left out, because another
     * decision already removed it.
     *
     * @param list<int> $ids
     * @return Result<list<StagedOutput>>
     */
    public function findMany(array $ids): Result
    {
        $idsJson = Json::encodeValue(array_values($ids));
        if ($idsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT * FROM staged_outputs WHERE id IN (SELECT value FROM json_each(:ids)) ORDER BY id',
            [':ids' => [$idsJson, SQLITE3_TEXT]],
            'findMany',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $outputs = [];
        foreach ($rowsResult->getValue() as $row) {
            $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
            if ($decoded->isFailure()) {
                return $decoded;
            }
            $outputs[] = $decoded->getValue();
        }

        return Result::successWithArray($outputs, 'Staged outputs read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The staged rows an Accept run that has not finished covers, and the rows a run recorded
     * before installing its own output at once while that run has not finished, as a set. Reject
     * and a second Accept leave these alone, because the run may already be moving their files.
     * Accept is the only task whose plan names staged rows, a run's own install is told by its
     * {@see INSTALL_UNFINISHED} reason, and active runs are few.
     *
     * @return Result<array<int, true>>
     */
    public function idsBeingAccepted(): Result
    {
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $listResult = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT DISTINCT CAST(json_extract(p.entry_json, '$.staged_id') AS INTEGER)
               FROM jobs j CROSS JOIN job_plan_entries p ON p.job_id = j.id
              WHERE j.status NOT IN (" . JobLifecycle::terminalSqlList() . ")
                AND j.task_key = :task
             UNION
             SELECT s.id
               FROM staged_outputs s
               JOIN jobs j ON j.id = s.job_id
              WHERE s.review_reason = :installing
                AND j.status NOT IN (" . JobLifecycle::terminalSqlList() . ")",
            [
                ':task'       => [$this->taskRegistry->keyFor(AcceptStagedOutput::class), SQLITE3_TEXT],
                ':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT],
            ],
            'idsBeingAccepted',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $ids = [];
        foreach ($listResult->getValue() as $id) {
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return Result::successWithArray($ids, 'Rows being accepted loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The rows a run recorded before it installs its own output at once, as a set, while that run
     * has not ended. Such a row is the record of an install going on now, so the Staged Files page
     * labels it Installing and counts it neither as waiting nor as needing a look. Once its run has
     * ended, a row that is still there is a stopped install waiting for Accept or Reject.
     *
     * @return Result<array<int, true>>
     */
    public function idsBeingInstalled(): Result
    {
        /* sql-identifier: JobLifecycle::terminalSqlList() spells its own enum cases as literals */
        $listResult = $this->sqliteStatementRunner->fetchColumnList(
            "SELECT s.id
               FROM staged_outputs s
               JOIN jobs j ON j.id = s.job_id
              WHERE s.review_reason = :installing
                AND j.status NOT IN (" . JobLifecycle::terminalSqlList() . ')',
            [':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT]],
            'idsBeingInstalled',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($listResult->isFailure()) {
            return $listResult;
        }

        $ids = [];
        foreach ($listResult->getValue() as $id) {
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return Result::successWithArray($ids, 'Rows being installed loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Whether one of these runs left a row of an install it did not finish, so the page that read
     * the row while the run worked shows it as being installed.
     *
     * @param list<int> $jobIds
     * @return Result<bool>
     */
    public function anyInstallLeftBy(array $jobIds): Result
    {
        $found = $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM staged_outputs WHERE job_id IN (SELECT value FROM json_each(:jobs)) AND review_reason = :installing)',
            [
                ':jobs'       => ['[' . implode(',', $jobIds) . ']', SQLITE3_TEXT],
                ':installing' => [self::INSTALL_UNFINISHED, SQLITE3_TEXT],
            ],
            'anyInstallLeftBy',
            LogCategory::forClass(self::CATEGORY),
        );

        return $found->isFailure() ? $found : Result::successWithBool($found->getValue() === 1, 'Unfinished installs looked for.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The keys of the trash paths the rows name for the files they send to the trash, as a set.
     * Record Trash Moves leaves an owed record of one of these paths alone, because the row's
     * Accept or Reject settles that move, as docs/FILE_RESTORE.md "A join stopped while it
     * installs" says.
     *
     * @return Result<array<string, true>>
     */
    public function heldTrashPathKeys(): Result
    {
        $rows = $this->listWaiting();
        if ($rows->isFailure()) {
            return $rows;
        }
        $keys = [];
        foreach ($rows->getValue() as $row) {
            foreach ($row->files as $file) {
                if (in_array($file->role, [StagedFileRole::Archive, StagedFileRole::ReplacedPart], true) && $file->finalPath !== '') {
                    $keys[PathNormalizer::onDiskKey($file->finalPath)] = true;
                }
            }
        }

        return Result::successWithArray($keys, 'Trash paths of staged rows loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Remove a row once its outputs were installed or deleted.
     *
     * @return Result<int> The rows removed, 0 when another decision got there first.
     */
    public function delete(int $id): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM staged_outputs WHERE id = :id',
            [':id' => [$id, SQLITE3_INTEGER]],
            'delete',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Keeps what a row needs to wait for Accept again, before Reject deletes it. A second Reject
     * of a row whose first one failed part way replaces the snapshot.
     *
     * @return Result<int>
     */
    public function keepRejectedOutput(StagedOutput $output): Result
    {
        $outputsJson = StagedOutput::filesToJson($output->files);
        if ($outputsJson === null) {
            return Result::invalidJsonFailure('Could not encode staged_output_rejections.outputs_json as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->execute(
            'INSERT OR REPLACE INTO staged_output_rejections
                (job_id, task_key, media_file_id, source_path, source_size, source_mtime, outputs_json, report_json, bytes, staged_at, review_reason, rejected_at)
             VALUES (:job, :task, :file, :source, :size, :mtime, :outputs, :report, :bytes, :staged, :reason, :at)',
            [
                ':job'     => [$output->jobId, SQLITE3_INTEGER],
                ':task'    => [$output->taskKey, SQLITE3_TEXT],
                ':file'    => [$output->mediaFileId, SQLITE3_INTEGER],
                ':source'  => [$output->sourcePath, SQLITE3_TEXT],
                ':size'    => [$output->sourceSize, SQLITE3_INTEGER],
                ':mtime'   => [$output->sourceMtime, SQLITE3_INTEGER],
                ':outputs' => [$outputsJson, SQLITE3_TEXT],
                ':report'  => [$output->report?->toJson(), $output->report === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':bytes'   => [$output->bytes, SQLITE3_INTEGER],
                ':staged'  => [$output->stagedAt, SQLITE3_TEXT],
                ':reason'  => [$output->reviewReason, $output->reviewReason === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':at'      => [DbClock::now(), SQLITE3_TEXT],
            ],
            'keepRejectedOutput',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * The snapshot of a rejected output as the row it was, or null. Its `id` is 0, because the
     * row it came from is gone.
     *
     * @return Result<StagedOutput|null>
     */
    public function findRejectedOutput(int $jobId, int $mediaFileId): Result
    {
        $rowResult = $this->sqliteStatementRunner->fetchOne(
            'SELECT * FROM staged_output_rejections WHERE job_id = :job AND media_file_id = :file',
            [':job' => [$jobId, SQLITE3_INTEGER], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'findRejectedOutput',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowResult->isFailure()) {
            return $rowResult;
        }
        $row = $rowResult->getValue();
        if ($row === null) {
            return Result::successWithNullableObject(null, StagedOutput::class, 'No rejected output.', LogLevel::Debug);
        }

        $decoded = StagedOutput::fromRow($row)->log($this->resultHandler, __METHOD__);
        if ($decoded->isFailure()) {
            return $decoded;
        }

        return Result::successWithNullableObject($decoded->getValue(), StagedOutput::class, 'Rejected output read.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<int> The rows removed. */
    public function deleteRejectedOutput(int $jobId, int $mediaFileId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM staged_output_rejections WHERE job_id = :job AND media_file_id = :file',
            [':job' => [$jobId, SQLITE3_INTEGER], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'deleteRejectedOutput',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Drops a snapshot no copy backs, because the outputs went off disk with no trash set.
     *
     * @return Result<int> The rows removed.
     */
    public function dropRejectedOutputWithoutCopies(int $jobId, int $mediaFileId): Result
    {
        return $this->sqliteStatementRunner->execute(
            "DELETE FROM staged_output_rejections
              WHERE job_id = :job AND media_file_id = :file
                AND NOT EXISTS (SELECT 1 FROM task_trash_copies c
                                 WHERE c.job_id = :job AND c.media_file_id = :file AND c.role = 'rejected')",
            [':job' => [$jobId, SQLITE3_INTEGER], ':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'dropRejectedOutputWithoutCopies',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Whether an output of this task waits for a decision on this file. A file a scan read
     * again has a new row at the same path, so the path counts as the same file.
     *
     * @return Result<int> 1 when one waits.
     */
    public function isWaiting(string $taskKey, int $mediaFileId, string $sourcePath): Result
    {
        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM staged_outputs WHERE task_key = :task AND (media_file_id = :file OR source_path = :path))',
            [':task' => [$taskKey, SQLITE3_TEXT], ':file' => [$mediaFileId, SQLITE3_INTEGER], ':path' => [$sourcePath, SQLITE3_TEXT]],
            'isWaiting',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * Remember that the user rejected this file's output for this task, so the task skips it
     * on later runs until Allow Again. It replaces the file's processed memory for the task.
     *
     * @return Result<int>
     */
    public function recordRejection(string $taskKey, int $mediaFileId, int $jobId): Result
    {
        return $this->recordProcessed($taskKey, $mediaFileId, $jobId, self::REJECTED_STATUS, 'recordRejection');
    }

    /**
     * Write the `task_processed_files` row the staging task's live run would have written at
     * its install, once Accept has installed a replacement.
     *
     * @return Result<int>
     */
    public function recordAccepted(string $taskKey, int $mediaFileId, int $jobId): Result
    {
        return $this->recordProcessed($taskKey, $mediaFileId, $jobId, self::ACCEPTED_STATUS, 'recordAccepted');
    }

    /**
     * Writes nothing when the file row is gone. A staged row finds its original by path and
     * waits through a library purge, and a marker belongs to its file row.
     *
     * @return Result<int>
     */
    private function recordProcessed(string $taskKey, int $mediaFileId, int $jobId, string $status, string $operation): Result
    {
        return $this->sqliteStatementRunner->execute(
            'INSERT INTO task_processed_files (task_key, media_file_id, status, job_id, updated_at)
             SELECT :task, :file, :status, :job, :at FROM media_files WHERE id = :file
             ON CONFLICT (task_key, media_file_id) DO UPDATE
                SET status = excluded.status, job_id = excluded.job_id, updated_at = excluded.updated_at',
            [
                ':task'   => [$taskKey, SQLITE3_TEXT],
                ':file'   => [$mediaFileId, SQLITE3_INTEGER],
                ':status' => [$status, SQLITE3_TEXT],
                ':job'    => [$jobId, SQLITE3_INTEGER],
                ':at'     => [DbClock::now(), SQLITE3_TEXT],
            ],
            $operation,
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * When each file this task skips because it was rejected was rejected, keyed by file id.
     *
     * @return Result<array<int, string>>
     */
    public function rejectionsForTask(string $taskKey): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT media_file_id, updated_at FROM task_processed_files WHERE task_key = :task AND status = :status',
            [':task' => [$taskKey, SQLITE3_TEXT], ':status' => [self::REJECTED_STATUS, SQLITE3_TEXT]],
            'rejectionsForTask',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $rejections = [];
        foreach ($rowsResult->getValue() as $row) {
            $rejections[RowCast::int($row['media_file_id'] ?? null)] = RowCast::string($row['updated_at'] ?? null);
        }

        return Result::successWithArray($rejections, 'Rejections loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Lift a rejection, so the task processes the file again on its next run.
     *
     * @return Result<int> The rejections removed, 0 when there was none.
     */
    public function allowAgain(string $taskKey, int $mediaFileId): Result
    {
        return $this->sqliteStatementRunner->execute(
            'DELETE FROM task_processed_files WHERE task_key = :task AND media_file_id = :file AND status = :status',
            [
                ':task'   => [$taskKey, SQLITE3_TEXT],
                ':file'   => [$mediaFileId, SQLITE3_INTEGER],
                ':status' => [self::REJECTED_STATUS, SQLITE3_TEXT],
            ],
            'allowAgain',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /**
     * The runs of this task whose row of the file says its staged output was rejected, oldest
     * first, which are the rows whose Allow Again a lifted skip takes away.
     *
     * @return Result<list<int>>
     */
    public function runsThatRejected(string $taskKey, int $mediaFileId): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT DISTINCT jf.job_id FROM "runtime"."job_files" jf
               JOIN jobs j ON j.id = jf.job_id
              WHERE jf.media_file_id = :file AND jf.effect = :effect AND j.task_key = :task
              ORDER BY jf.job_id',
            [
                ':file'   => [$mediaFileId, SQLITE3_INTEGER],
                ':effect' => [JobFileEffect::Rejected->value, SQLITE3_TEXT],
                ':task'   => [$taskKey, SQLITE3_TEXT],
            ],
            'runsThatRejected',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $jobIds = array_map(static fn(array $row): int => RowCast::int($row['job_id'] ?? null), $rowsResult->getValue());

        return Result::successWithArray($jobIds, CountFormatter::withNoun(count($jobIds), 'run', 'runs') . ' rejected the file.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * How many of the chosen files this task skips because they were rejected: the files
     * named by id, and the live files under the chosen folders.
     *
     * @param list<int> $mediaFileIds
     * @param list<string> $folders
     * @return Result<int>
     */
    public function countRejections(string $taskKey, array $mediaFileIds, array $folders): Result
    {
        $prefixes = [];
        foreach ($folders as $folder) {
            if (trim($folder) !== '') {
                $prefixes[] = rtrim(PathNormalizer::normalize($folder), '/') . '/';
            }
        }

        $prefixesJson = Json::encodeStored($prefixes);
        if ($prefixesJson === null) {
            return Result::invalidJsonFailure('Could not encode prefixes as JSON: ' . json_last_error_msg());
        }

        $mediaFileIdsJson = Json::encodeValue(array_values($mediaFileIds));
        if ($mediaFileIdsJson === null) {
            return Result::invalidJsonFailure('Could not encode IDs as JSON: ' . json_last_error_msg());
        }

        return $this->sqliteStatementRunner->fetchScalarInt(
            'SELECT COUNT(*) FROM task_processed_files tfp
             WHERE tfp.task_key = :task AND tfp.status = :status
               AND (tfp.media_file_id IN (SELECT value FROM json_each(:ids))
                    OR EXISTS (SELECT 1 FROM media_files mf, json_each(:prefixes) p
                               WHERE mf.id = tfp.media_file_id AND mf.deleted_at IS NULL
                                 AND substr(mf.file_path, 1, length(p.value)) = p.value))',
            [
                ':task'     => [$taskKey, SQLITE3_TEXT],
                ':status'   => [self::REJECTED_STATUS, SQLITE3_TEXT],
                ':ids'      => [$mediaFileIdsJson, SQLITE3_TEXT],
                ':prefixes' => [$prefixesJson, SQLITE3_TEXT],
            ],
            'countRejections',
            LogCategory::forClass(self::CATEGORY),
        );
    }

    /** @return Result<array<string, true>> */
    public function heldPathKeys(): Result
    {
        $rowsResult = $this->sqliteStatementRunner->fetchAll(
            'SELECT id, outputs_json FROM staged_outputs',
            [],
            'heldPathKeys',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $keys = [];
        foreach ($rowsResult->getValue() as $row) {
            $files = StagedOutput::filesFromJson(RowCast::string($row['outputs_json'] ?? null), $problem);
            if ($problem !== null) {
                Result::success(StoredJsonProblem::row('staged_outputs', 'outputs_json', RowCast::int($row['id'] ?? null), $problem, 'no held output temps'), LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            }
            foreach ($files as $file) {
                if ($file->role->holdsTemp()) {
                    $keys[PathNormalizer::onDiskKey($file->tempPath)] = true;
                }
            }
        }

        return Result::successWithArray($keys, 'Held output temps loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
