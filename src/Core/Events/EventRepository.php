<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Config\SettingsRegistry;
use App\Core\Database\LikePattern;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\StaleReadSnapshot;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Logging\LogThreshold;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * SQL owner for `runtime.events`. All statements qualify the attached schema.
 */
class EventRepository
{
    private readonly SqliteConnection $db;
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $this->db,
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Whether no transaction is open on the shared connection, so {@see insertBatch()} can
     * take its own. A batch landed inside another transaction would roll back with it.
     */
    public function connectionIsFree(): bool
    {
        return StaleReadSnapshot::connectionIsInAutocommit($this->db, $this->logger);
    }

    /**
     * Whether a row of `$type` is stored for the run `$jobId`.
     *
     * @return Result<bool>
     */
    public function hasJobEvent(int $jobId, EventType $type): Result
    {
        $count = $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM "runtime"."events" WHERE kind = :kind AND job_id = :job_id',
            [':kind' => [$type->value, SQLITE3_TEXT], ':job_id' => [$jobId, SQLITE3_INTEGER]],
            'job event lookup',
            LogCategory::forClass(self::class),
        );
        if ($count->isFailure()) {
            return $count;
        }

        return Result::successWithBool($count->getValue() > 0, 'Job event looked up.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Lands a drained buffer in one transaction.
     *
     * An entry whose {@see EventType::coalesces()} is true bumps the `repeat_count` and
     * `last_at` of the newest stored row with the same type, origin, run and
     * {@see EventEntry::matchKey()}, as long as that row's `last_at` is at or after
     * `$coalesceCutoff`. Rows written within this transaction are visible to that lookup, so
     * a burst inside one flush collapses too.
     *
     * With `$lockWaitMs` the write waits that long for runtime.db's write lock rather than the
     * connection's whole busy timeout, and fails as a busy database fails when another
     * connection holds the lock longer, so the caller can keep the entries for a later flush.
     *
     * The connection's last error is left as the batch found it. A command-line run lands a
     * warning or an error as soon as it is logged, on the connection whose write just failed, and
     * the code that logged the failure reads it afterwards, so the batch's own answer, such as a
     * rollback that found no transaction on a full disk, must not take its place.
     *
     * An entry that replaces stored rows, which the lines of its cause chain made before an
     * earlier flush, takes their place: a row that stands for one occurrence becomes this entry,
     * keeping its id and its time, and a row that counts repeats counts one fewer.
     *
     * @param list<EventEntry> $entries
     * @param string|null $coalesceCutoff UTC `Y-m-d H:i:s.v`; null disables coalescing.
     * @return Result<int> rows written (inserted + coalesced)
     */
    public function insertBatch(array $entries, ?string $coalesceCutoff = null, ?int $lockWaitMs = null): Result
    {
        $landed = $this->land($entries, $coalesceCutoff, $lockWaitMs);
        if ($landed->isFailure()) {
            return $landed;
        }

        return Result::successWithInt(count($landed->getValue()), $landed->getMessage(), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * {@see insertBatch()}, answering the stored row each entry went to, in the order of the
     * entries, so the buffer can fold a row a later line of the same cause chain names.
     *
     * @param list<EventEntry> $entries
     * @return Result<list<int>>
     */
    public function land(array $entries, ?string $coalesceCutoff = null, ?int $lockWaitMs = null): Result
    {
        /** @var Result<list<int>> */
        return $this->db->keepingLastError(fn(): Result => $this->insertBatchInOneTransaction($entries, $coalesceCutoff, $lockWaitMs));
    }

    /**
     * {@see land()}, which keeps the connection's last error around this.
     *
     * @param list<EventEntry> $entries
     * @return Result<list<int>>
     */
    private function insertBatchInOneTransaction(array $entries, ?string $coalesceCutoff, ?int $lockWaitMs): Result
    {
        if ($entries === []) {
            return Result::successWithArray([], 'No events to insert.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // The write lock comes first, because coalescibleRowId() reads before the first
        // INSERT. A deferred BEGIN whose first statement is a SELECT opens a read transaction,
        // and in WAL mode its upgrade to a write fails with SQLITE_BUSY once another writer
        // has appended to the log, which no retry clears.
        //
        // BEGIN IMMEDIATE would lock the attached tabularr.db too, holding up every main
        // writer for the flush. The deferred BEGIN and a no-row UPDATE take runtime.db's
        // write lock alone, before anything is read, as SqliteTransactionRunner::runImmediateOn()
        // does. The busy handler covers waiting for that lock.
        if ($this->db->exec('BEGIN DEFERRED') === false) {
            return Result::databaseFailure(
                'BEGIN failed: ' . $this->db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }
        if (!$this->lockEvents($lockWaitMs)) {
            // Read before the ROLLBACK, which resets the connection's error.
            $failure = sprintf(
                'events write lock failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            );
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure($failure)->withCategory(LogCategory::forClass(self::class));
        }

        $sql = 'INSERT INTO "runtime"."events" (
                    created_at, last_at, level, kind, message, origin, source_tag, pid, job_id,
                    repeat_count, match_key
                ) VALUES (
                    :created_at, :last_at, :level, :type, :message, :origin, :source_tag, :pid, :job_id,
                    :repeat_count, :match_key
                )';
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            // Before the ROLLBACK, for the same reason as the two branches below.
            $failure = sprintf(
                'prepare failed (%d): %s | SQL: %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
                $sql,
            );
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure($failure)->withCategory(LogCategory::forClass(self::class));
        }
        $rowIds = [];
        foreach ($entries as $entry) {
            // The rows of the cause chain this entry folds, each counting one occurrence fewer,
            // and those that stood for one occurrence alone, which this entry takes the place of.
            $alone = $this->releaseReplacedRows($entry);
            if ($alone->isFailure()) {
                $stmt->close();
                $this->db->exec('ROLLBACK');
                return $alone;
            }
            $aloneRows = $alone->getValue();

            $coalescedInto = $coalesceCutoff === null
                ? null
                : $this->coalescibleRowId($entry, $coalesceCutoff);
            if ($coalescedInto !== null) {
                $bump = $this->bumpRepeat($coalescedInto, $entry->lastAt, $entry->repeatCount);
                $gone = $bump->isFailure() ? $bump : $this->deleteRows($aloneRows);
                if ($gone->isFailure()) {
                    $stmt->close();
                    $this->db->exec('ROLLBACK');
                    return $gone;
                }
                $rowIds[] = $coalescedInto;
                continue;
            }

            if ($aloneRows !== []) {
                $turned = $this->turnRowInto(array_shift($aloneRows), $entry);
                $gone = $turned->isFailure() ? $turned : $this->deleteRows($aloneRows);
                if ($gone->isFailure()) {
                    $stmt->close();
                    $this->db->exec('ROLLBACK');
                    return $gone;
                }
                if ($turned->getValue() > 0) {
                    $rowIds[] = $turned->getValue();
                    continue;
                }
            }

            $stmt->bindValue(':created_at', $entry->createdAt, SQLITE3_TEXT);
            // A buffered occurrence can arrive after a newer writer, so the row stays
            // internally valid on its first insert. Lexical order is chronological because
            // both values use the canonical UTC millisecond shape.
            $stmt->bindValue(':last_at', max($entry->createdAt, $entry->lastAt), SQLITE3_TEXT);
            $stmt->bindValue(':level', $entry->level, SQLITE3_TEXT);
            $stmt->bindValue(':type', $entry->type, SQLITE3_TEXT);
            $stmt->bindValue(':message', $entry->message, SQLITE3_TEXT);
            $stmt->bindValue(':origin', $entry->origin, $entry->origin === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $stmt->bindValue(':source_tag', $entry->sourceTag, SQLITE3_TEXT);
            $stmt->bindValue(':pid', $entry->pid, SQLITE3_INTEGER);
            $stmt->bindValue(':job_id', $entry->jobId, $entry->jobId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $stmt->bindValue(':repeat_count', $entry->repeatCount, SQLITE3_INTEGER);
            $stmt->bindValue(':match_key', $entry->matchKey(), SQLITE3_TEXT);
            $write = $this->runner->executeWrite($stmt, 'event insert', LogCategory::forClass(self::class));
            if ($write === false) {
                // The error is read before the rollback. `lastErrorMsg()` reports the
                // connection's most recent result, and a ROLLBACK that succeeds resets it
                // to "not an error", which is what this line reported on a fresh NAS
                // install.
                $failure = sprintf(
                    'event insert failed (%d): %s',
                    $this->db->lastErrorCode(),
                    $this->db->lastErrorMsg(),
                );
                $this->db->exec('ROLLBACK');
                return Result::databaseFailure($failure)->withCategory(LogCategory::forClass(self::class));
            }
            $write->finalize();
            $stmt->reset();
            $rowIds[] = $this->db->lastInsertRowID();
        }

        if ($this->db->exec('COMMIT') === false) {
            // Same order as the insert failure above. The ROLLBACK would overwrite the
            // reason with "not an error".
            $failure = sprintf(
                'COMMIT failed (%d): %s',
                $this->db->lastErrorCode(),
                $this->db->lastErrorMsg(),
            );
            $this->db->exec('ROLLBACK');
            return Result::databaseFailure($failure)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($rowIds, 'Events written. rows=' . count($rowIds), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Counts one occurrence fewer on each stored row `$entry` replaces that counts repeats, and
     * answers the rows that stood for one occurrence alone, which `$entry` takes the place of.
     * A row pruned since is in neither.
     *
     * @return Result<list<int>>
     */
    private function releaseReplacedRows(EventEntry $entry): Result
    {
        $alone = [];
        foreach ($entry->replacesRows as $rowId) {
            $fewer = $this->runner->execute(
                'UPDATE "runtime"."events" SET repeat_count = repeat_count - 1 WHERE id = :id AND repeat_count > 1',
                [':id' => [$rowId, SQLITE3_INTEGER]],
                'event fold',
                LogCategory::forClass(self::class),
            );
            if ($fewer->isFailure()) {
                return $fewer;
            }
            if ($fewer->getValue() === 0) {
                $alone[] = $rowId;
            }
        }

        return Result::successWithArray($alone, 'Replaced events released.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Turns the stored row `$rowId` into `$entry`, keeping its id and its time, and answers the
     * id, or 0 when the row is gone, so the entry is inserted instead.
     *
     * @return Result<int>
     */
    private function turnRowInto(int $rowId, EventEntry $entry): Result
    {
        $turned = $this->runner->execute(
            'UPDATE "runtime"."events"
             SET level = :level, kind = :type, message = :message, origin = :origin, source_tag = :source_tag,
                 pid = :pid, job_id = :job_id, repeat_count = :repeat_count, match_key = :match_key,
                 last_at = MAX(last_at, :last_at, created_at)
             WHERE id = :id',
            [
                ':level' => [$entry->level, SQLITE3_TEXT],
                ':type' => [$entry->type, SQLITE3_TEXT],
                ':message' => [$entry->message, SQLITE3_TEXT],
                ':origin' => [$entry->origin, $entry->origin === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':source_tag' => [$entry->sourceTag, SQLITE3_TEXT],
                ':pid' => [$entry->pid, SQLITE3_INTEGER],
                ':job_id' => [$entry->jobId, $entry->jobId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':repeat_count' => [$entry->repeatCount, SQLITE3_INTEGER],
                ':match_key' => [$entry->matchKey(), SQLITE3_TEXT],
                ':last_at' => [$entry->lastAt, SQLITE3_TEXT],
                ':id' => [$rowId, SQLITE3_INTEGER],
            ],
            'event fold',
            LogCategory::forClass(self::class),
        );
        if ($turned->isFailure()) {
            return $turned;
        }

        return Result::successWithInt($turned->getValue() > 0 ? $rowId : 0, 'Replaced event turned.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the stored rows a folded entry stands for beside the one it took the place of.
     *
     * @param list<int> $rowIds
     * @return Result<int>
     */
    private function deleteRows(array $rowIds): Result
    {
        $deleted = 0;
        foreach ($rowIds as $rowId) {
            $gone = $this->runner->execute(
                'DELETE FROM "runtime"."events" WHERE id = :id',
                [':id' => [$rowId, SQLITE3_INTEGER]],
                'event fold',
                LogCategory::forClass(self::class),
            );
            if ($gone->isFailure()) {
                return $gone;
            }
            $deleted += $gone->getValue();
        }

        return Result::successWithInt($deleted, 'Folded events deleted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @return Result<array{rows: list<EventEntry>, total: int}>
     */
    public function page(
        ?string $minLevel,
        ?EventDomain $domain,
        string $search,
        int $limit,
        int $offset,
    ): Result {
        [$where, $bindings] = $this->filters($minLevel, $domain, $search);
        $whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $countResult = $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM "runtime"."events"' . $whereSql,
            $bindings,
            'events count',
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return $countResult;
        }
        $total = $countResult->getValue();

        $pageBindings = $bindings;
        $pageBindings[':limit'] = [$limit, SQLITE3_INTEGER];
        $pageBindings[':offset'] = [$offset, SQLITE3_INTEGER];
        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $rowsResult = $this->runner->fetchAll(
            'SELECT id, created_at, last_at, level, kind, message, origin, source_tag, pid, job_id, repeat_count
             FROM "runtime"."events"' . $whereSql . '
             ORDER BY id DESC
             LIMIT :limit OFFSET :offset',
            $pageBindings,
            'events page',
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        $rows = [];
        foreach ($rowsResult->getValue() as $row) {
            $rows[] = EventEntry::fromRow($row);
        }

        return Result::successWithArray(
            ['rows' => $rows, 'total' => $total],
            'Events page loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The newest events below an id, for a page of `GET /api/v1/events`, which seeks by id
     * where the Events page counts an offset.
     *
     * @param int|null $beforeId The id the previous page ended on, or null for the newest page.
     * @return Result<list<EventEntry>>
     */
    public function pageBefore(?int $beforeId, ?string $minLevel, ?EventDomain $domain, ?int $jobId, int $limit): Result
    {
        [$where, $bindings] = $this->filters($minLevel, $domain, '');
        if ($beforeId !== null) {
            $where[] = 'id < :before_id';
            $bindings[':before_id'] = [$beforeId, SQLITE3_INTEGER];
        }
        if ($jobId !== null) {
            $where[] = 'job_id = :job_id';
            $bindings[':job_id'] = [$jobId, SQLITE3_INTEGER];
        }
        $bindings[':limit'] = [$limit, SQLITE3_INTEGER];
        $whereSql = $where === [] ? '' : (' WHERE ' . implode(' AND ', $where));

        /* sql-identifier: the WHERE is a literal predicate list built above, with every value bound */
        $rows = $this->runner->fetchAll(
            'SELECT id, created_at, last_at, level, kind, message, origin, source_tag, pid, job_id, repeat_count
             FROM "runtime"."events"' . $whereSql . '
             ORDER BY id DESC
             LIMIT :limit',
            $bindings,
            'events seek page',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(EventEntry::fromRow(...), $rows->getValue()),
            'Events seek page loaded.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The predicates and bindings of the level, domain and search filters.
     *
     * @return array{list<string>, array<string, array{0: mixed, 1: int}>}
     */
    private function filters(?string $minLevel, ?EventDomain $domain, string $search): array
    {
        $where = [];
        /** @var array<string, array{0: mixed, 1: int}> $bindings */
        $bindings = [];

        $admitted = $this->levelsAtOrAbove($minLevel);
        if ($admitted !== []) {
            $placeholders = [];
            foreach (array_values($admitted) as $i => $level) {
                $key = ':lvl' . $i;
                $placeholders[] = $key;
                $bindings[$key] = [$level, SQLITE3_TEXT];
            }
            $where[] = 'level IN (' . implode(',', $placeholders) . ')';
        }

        // A domain is a property of the vocabulary rather than a column, so the filter is
        // translated here into the type list the domain covers.
        if ($domain !== null) {
            $placeholders = [];
            foreach ($domain->types() as $i => $type) {
                $key = ':type' . $i;
                $placeholders[] = $key;
                $bindings[$key] = [$type->value, SQLITE3_TEXT];
            }
            $where[] = $placeholders === []
                ? '0'
                : 'kind IN (' . implode(',', $placeholders) . ')';
        }

        // A row isolates each right-to-left name it holds between two marks a person does not
        // see, so the search compares the row and the search without them, and a path pasted
        // from a file manager, or words that run across a name, still find the row.
        $search = trim(LogText::withoutIsolates($search));
        if ($search !== '') {
            $where[] = "REPLACE(REPLACE(message, char(8296), ''), char(8297), '') LIKE :search ESCAPE '\\'";
            $bindings[':search'] = [LikePattern::contains($search), SQLITE3_TEXT];
        }

        return [$where, $bindings];
    }

    /**
     * How many error and warning rows the Events page shows that last happened at or after
     * `$since`, a UTC `Y-m-d H:i:s.v`. A row that repeated counts once, as the page lists it.
     * It seeks `idx_events_level` for each level and filters on `last_at`, which retention
     * keeps to about a thousand rows. Forcing the `idx_events_last_at` range measured slower.
     *
     * @return Result<array{error: int, warning: int}>
     */
    public function countProblemsSince(string $since): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT level, COUNT(*) AS cnt FROM "runtime"."events"
              WHERE last_at >= :since AND level IN (:error, :warning)
              GROUP BY level',
            [
                ':since'   => [$since, SQLITE3_TEXT],
                ':error'   => [LogLevel::Error->value, SQLITE3_TEXT],
                ':warning' => [LogLevel::Warning->value, SQLITE3_TEXT],
            ],
            'events problems since',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $counts = ['error' => 0, 'warning' => 0];
        foreach ($rows->getValue() as $row) {
            $level = RowCast::string($row['level'] ?? null);
            if ($level === 'error' || $level === 'warning') {
                $counts[$level] = RowCast::int($row['cnt'] ?? null);
            }
        }

        return Result::successWithArray($counts, 'Recent problems counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @return Result<int> rows deleted
     */
    public function pruneOlderThan(int $days): Result
    {
        $cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . $days . ' days')
            ->format('Y-m-d H:i:s');

        // On `last_at` rather than `created_at`. A coalesced row's first occurrence can be
        // much older than its latest one, and a condition that repeated an hour ago is not
        // an old row however long ago it started.
        $result = $this->runner->execute(
            'DELETE FROM "runtime"."events" WHERE last_at < :cutoff',
            [':cutoff' => [$cutoff, SQLITE3_TEXT]],
            'events prune',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithInt(
            $result->getValue(),
            'Events pruned. deleted=' . $result->getValue(),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }


    /**
     * Takes runtime.db's write lock with a no-row UPDATE inside the deferred transaction, waiting
     * `$waitMs` for it when given and the connection's busy timeout otherwise. The connection's
     * own busy timeout is back before the batch is written, and the lock's error stays readable.
     */
    private function lockEvents(?int $waitMs): bool
    {
        if ($waitMs === null) {
            return $this->db->exec('UPDATE "runtime"."events" SET id = id WHERE 0');
        }
        $timeout = $this->db->currentBusyTimeout();
        $this->db->busyTimeout($waitMs);
        try {
            return $this->db->exec('UPDATE "runtime"."events" SET id = id WHERE 0');
        } finally {
            $this->db->keepingLastError(fn(): bool => $this->db->busyTimeout($timeout ?? SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS));
        }
    }
    /**
     * The id of the newest row this entry merges into, or null to insert.
     *
     * The match is on this entry's own identity of type, origin, run and
     * {@see EventEntry::matchKey()}, rather than on whatever row is newest. A repeat in
     * another run, or outside any run, is that run's occurrence. Two conditions
     * failing in turn interleave, which is the flapping this collapses, and anchoring on the
     * newest row alone would give each of them a fresh row every other occurrence.
     *
     * The window bounds it. Past `$cutoff` the same condition is a second occurrence and
     * gets a row of its own.
     */
    private function coalescibleRowId(EventEntry $entry, string $cutoff): ?int
    {
        if ($entry->eventType()?->coalesces() !== true) {
            return null;
        }

        $bindings = [
            ':type' => [$entry->type, SQLITE3_TEXT],
            ':match_key' => [$entry->matchKey(), SQLITE3_TEXT],
            ':cutoff' => [$cutoff, SQLITE3_TEXT],
            ':job_id' => [$entry->jobId, $entry->jobId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
        ];
        $originSql = 'origin IS NULL';
        if ($entry->origin !== null) {
            $originSql = 'origin = :origin';
            $bindings[':origin'] = [$entry->origin, SQLITE3_TEXT];
        }

        $match = $this->runner->fetchAll(
            'SELECT id FROM "runtime"."events"
             WHERE kind = :type AND match_key = :match_key AND ' . $originSql . ' AND job_id IS :job_id AND last_at >= :cutoff
             ORDER BY id DESC LIMIT 1',
            $bindings,
            'events coalesce lookup',
            LogCategory::forClass(self::class),
        );
        if ($match->isFailure()) {
            return null;
        }
        $row = $match->getValue()[0] ?? null;
        if ($row === null) {
            return null;
        }

        $id = RowCast::int($row['id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    /** @return Result<int> */
    private function bumpRepeat(int $id, string $lastAt, int $occurrences): Result
    {
        return $this->runner->execute(
            // SQLite evaluates MAX against the stored values while holding this
            // transaction's write lock. Computing it in PHP would reopen the read and write
            // race this update closes.
            'UPDATE "runtime"."events"
             SET repeat_count = repeat_count + :occurrences,
                 last_at = MAX(last_at, :last_at, created_at)
             WHERE id = :id',
            [
                ':occurrences' => [max(1, $occurrences), SQLITE3_INTEGER],
                ':last_at' => [$lastAt, SQLITE3_TEXT],
                ':id' => [$id, SQLITE3_INTEGER],
            ],
            'event coalesce',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @return list<string>
     */
    private function levelsAtOrAbove(?string $minLevel): array
    {
        if ($minLevel === null || $minLevel === '') {
            return [];
        }
        $threshold = LogThreshold::tryFromName($minLevel);
        if ($threshold === null || $threshold === LogThreshold::Silent) {
            return [];
        }

        $admitted = [];
        foreach (LogLevel::cases() as $level) {
            if ($level === LogLevel::Echo) {
                continue;
            }
            if ($threshold->allows($level)) {
                $admitted[] = $level->value;
            }
        }

        return $admitted;
    }
}
