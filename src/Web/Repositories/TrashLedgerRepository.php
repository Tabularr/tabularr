<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Files\TrashLedgerQuery;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashLedgerState;
use App\Web\Config\TrashLedgerSort;
use App\Web\Models\TrashLedgerEntry;
use App\Web\Presenters\DeleteReasonVocabulary;
use App\Web\Presenters\TrashCopyRoleVocabulary;

/**
 * The SQL owner for the Settings, Trash read model, covering everything this app placed in
 * the trash directory.
 *
 * It reads both ledgers as one list. A `media_file_trash_entries` row is a deleted file or a
 * superseded version, and a `task_trash_copies` row is a backup copy a run kept.
 * {@see TrashLedgerQuery::LEDGER} gives them one set of column names, so the filters, the sort
 * and the pager run once over both.
 *
 * It is the one reader that sees removed rows. A `media_file_trash_entries` row outlives the copy
 * it points at, and every other consumer joins `AND mft.deleted_at IS NULL` so a removed
 * row reads as absent, because a restore that cannot succeed must not be offered. This
 * repository is the exception, because the page exists to tell someone who can no longer
 * find a file when it was trashed and that the copy was later removed. A backup copy has no
 * removed state, because its row is deleted when its copy goes.
 *
 * Both ledgers outlive a purge, so both join `media_files` with a `LEFT JOIN`, and a row whose
 * file is gone reads what it carries.
 *
 * It never walks the trash directory. The rule in
 * {@see \App\Tasks\Housekeeping\TrashRetentionSweeper}'s docblock applies here too: the trash
 * root is shared with Sonarr, Radarr and whatever a user parked beside them, so everything
 * the page shows comes from the ledgers. This repository only queries or marks ledger rows.
 * The view checks one file per rendered row and manual emptying checks recorded copies.
 *
 * It lives here rather than in {@see MediaTableRepository}, which owns the Media Table's
 * queries and has no business growing a settings page's ledger actions.
 */
class TrashLedgerRepository
{
    /** The ledger columns the page query passes from its inner select to its outer one. */
    private const string PAGE_COLUMNS = 'l.kind, l.row_id, l.media_file_id, l.trash_path AS trashed_path, l.trash_volume, l.removed_at, l.removed_reason, '
        . 'l.filename, l.file_path, l.file_size, l.file_extension, l.deleted_at, l.deleted_reason, l.purged, l.role, l.carried_task_key, l.job_id';

    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * One page of the ledger, newest trashing first, plus the total the filters match.
     *
     * It is ordered by when the file was trashed rather than by when its copy left, because
     * the reader is looking for when they lost the file. `COALESCE` covers the case where
     * that timestamp is gone: a restored row is live again, so the restore cleared its
     * `deleted_at`, and ordering on the bare column sinks every restored file to the bottom
     * of the list, because SQLite sorts NULLs last under DESC, the moment it is put back.
     * Its `deleted_at` is when it left the trash, which is within seconds of the trashing it
     * undid and puts the row back where the reader last saw it.
     *
     * `row_id DESC` breaks ties so paging is stable across requests. A folder trashed in one
     * operation writes the same timestamp to every file in it, and without a tiebreak two of
     * them can swap places between page 1 and page 2, so one is shown twice and another
     * never.
     *
     * @param array<string, string> $taskChangeVerbs
     * @return Result<array{rows: list<TrashLedgerEntry>, total: int}>
     */
    public function page(
        string $search,
        TrashLedgerState $state,
        TrashLedgerSource $source,
        int $limit,
        int $offset,
        string $taskKey = '',
        TrashLedgerSort $sort = TrashLedgerSort::Trashed,
        string $direction = 'desc',
        array $taskChangeVerbs = [],
    ): Result {
        [$whereSql, $bindings] = TrashLedgerQuery::filters($search, $state, $source, $taskKey);
        $whereSql = ' WHERE ' . $whereSql;
        $pageBindings = $bindings;
        $pageBindings[':limit'] = [$limit, SQLITE3_INTEGER];
        $pageBindings[':offset'] = [$offset, SQLITE3_INTEGER];

        /* sql-identifier: the WHERE is a literal predicate list built by filters(), with every value bound */
        $countResult = $this->runner->fetchScalarInt(
            TrashLedgerQuery::LEDGER . ' SELECT COUNT(*) FROM ledger l' . $whereSql,
            $bindings,
            'trash ledger count',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return $countResult;
        }

        if ($sort === TrashLedgerSort::Why && !$this->db->createFunction(
            'trash_reason_label',
            static fn(?string $kind, ?string $role, ?string $deletedAt, ?string $reason, ?string $task): string => match (true) {
                $kind === TrashLedgerEntry::KIND_COPY => TrashCopyRoleVocabulary::of($role ?? '')['label'],
                $deletedAt === null => 'Put back',
                default => DeleteReasonVocabulary::of($reason ?? '', $taskChangeVerbs[$task ?? ''] ?? null)['label'],
            },
            5,
            SQLITE3_DETERMINISTIC,
        )) {
            return Result::databaseFailure('Could not prepare trash reason sorting.')->withCategory(LogCategory::forClass(self::class));
        }
        if ($sort === TrashLedgerSort::Extension && !$this->db->createFunction(
            'trash_extension',
            static fn(?string $name): string => strtolower(FileExtension::of($name ?? '')),
            1,
            SQLITE3_DETERMINISTIC,
        )) {
            return Result::databaseFailure('Could not prepare trash extension sorting.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->pageRows($whereSql, $pageBindings, $countResult->getValue(), $sort, $direction);
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $pageBindings
     * @return Result<array{rows: list<TrashLedgerEntry>, total: int}>
     */
    private function pageRows(string $whereSql, array $pageBindings, int $total, TrashLedgerSort $sort, string $direction): Result
    {
        $orderDirection = $direction === 'asc' ? 'ASC' : 'DESC';
        $orderExpression = $sort->expression();

        // The run that put this file in the trash, so the row can offer its log. It is the
        // per-file log the task monitor opens, reached from the page where someone is
        // asking what happened to this file.
        //
        // Two subqueries rather than a join: a join to `runtime.job_files` would multiply
        // the page's rows by every run that ever touched the file and break both the LIMIT
        // and the count above it. They are correlated on `media_file_id`, which
        // `idx_job_files_media` covers, and they sit in the outer select, so they run once per
        // RENDERED row.
        //
        // The ordering is the whole selection rule. `raw_output` non-empty first, because a
        // row with no log has no button to draw; then a run whose event recorded a trash move,
        // which is the run being asked about rather than merely the most recent one to touch
        // the file; then newest. A restore writes its own row afterwards, so "latest" alone
        // would routinely open the log of the undo.
        //
        // A backup copy names its run, whose log is there while the job is. The file's row in
        // that run may be gone, and the log still opens. The literal `> 0` lets SQLite use the
        // partial index on the run and the file together.
        $logSelector = 'FROM "runtime"."job_files" jf
                        WHERE jf.media_file_id = p.media_file_id
                          AND jf.raw_output IS NOT NULL AND jf.raw_output <> \'\'
                        ORDER BY EXISTS (SELECT 1 FROM media_file_events tev
                                          WHERE tev.media_file_id = jf.media_file_id AND tev.job_id = jf.job_id
                                            AND tev.details_json LIKE \'%"trash_files"%\') DESC, jf.id DESC
                        LIMIT 1';
        $copyLogRow = '(SELECT jf.id FROM "runtime"."job_files" jf
                         WHERE jf.job_id = p.job_id AND jf.media_file_id = p.media_file_id AND jf.media_file_id > 0
                         ORDER BY jf.id DESC LIMIT 1)';

        $sortNeedsTask = $sort === TrashLedgerSort::Why;

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound, and the selectors and the sort are literals */
        $rowsResult = $this->runner->fetchAll(
            TrashLedgerQuery::LEDGER . '
             SELECT /* bulk-read-allow: one page, which the LIMIT of the inner query bounds */ p.*,
                    CASE WHEN p.kind = \'copy\' THEN (SELECT j.id FROM jobs j WHERE j.id = p.job_id)
                         ELSE (SELECT jf.job_id ' . $logSelector . ') END AS log_job_id,
                    CASE WHEN p.kind = \'copy\' THEN ' . $copyLogRow . '
                         ELSE (SELECT jf.id ' . $logSelector . ') END AS log_file_history_id,
                    ' . TrashLedgerQuery::taskExpression('p') . ' AS change_task_key
               FROM (SELECT ' . self::PAGE_COLUMNS . ($sortNeedsTask ? ', ' . TrashLedgerQuery::taskExpression('l') . ' AS change_task_key' : '') . '
                       FROM ledger l' . $whereSql . '
                      ORDER BY ' . $orderExpression . ' ' . $orderDirection . ', l.row_id DESC, l.kind
                      LIMIT :limit OFFSET :offset) p
              ORDER BY ' . $orderExpression . ' ' . $orderDirection . ', p.row_id DESC, p.kind',
            $pageBindings,
            'trash ledger page',
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $rows = [];
        foreach ($rowsResult->getValue() as $row) {
            $rows[] = TrashLedgerEntry::fromRow($row);
        }

        return Result::successWithArray(
            ['rows' => $rows, 'total' => $total],
            'Trash ledger page loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<string>> Task keys represented in the ledgers, including removed copies. */
    public function taskKeys(): Result
    {
        /* sql-identifier: the selector is the literal subquery shared with the task filter. */
        $result = $this->runner->fetchAll(
            TrashLedgerQuery::LEDGER . ' SELECT DISTINCT /* bulk-read-allow: only task keys, bounded by the task catalog */ ' . TrashLedgerQuery::taskExpression('l') . ' AS task_key FROM ledger l',
            [],
            'trash ledger task keys',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithArray(array_values(array_filter(array_map(
            static fn(array $row): string => RowCast::string($row['task_key'] ?? null),
            $result->getValue(),
        ), static fn(string $key): bool => $key !== '')), 'Trash task keys loaded.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many entries the ledgers hold at all, ignoring every filter.
     *
     * It tells an empty trash from a filter set that matches nothing. A reader must not
     * confuse the two, because the second means their file may still be there under a
     * different chip.
     *
     * @return Result<int>
     */
    public function totalCount(): Result
    {
        return $this->runner->fetchScalarInt(
            'SELECT (SELECT COUNT(*) FROM media_file_trash_entries) + (SELECT COUNT(*) FROM task_trash_copies)',
            [],
            'trash ledger total',
            LogCategory::forClass(self::class),
        );
    }
}
