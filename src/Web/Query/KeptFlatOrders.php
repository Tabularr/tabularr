<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * Keeps the order of a Flat view, the ids of every file the view shows by their position, so each
 * block of the grid reads its 200 files by position rather than sorting every file the view shows
 * again. A Flat view with a filter, or sorted by a column no index of `media_files` holds, sorted
 * every matching file for each block: 1.2 to 2.4 s a block for the series of a library of a million
 * files, and up to 22 s a block sorted by a track's column, where a block read by position takes
 * under a millisecond.
 *
 * An order is built in one read of the database, with the marks of the change journal, see
 * {@see \App\Core\Database\Schema\MediaChangeJournal}, and copied to runtime.db. The first block
 * of a view that finds no order, or one a change reached, is read as before, because building the
 * order costs more than reading one block, and the order is built once that block's answer is
 * sent, see {@see keep()}, so the person waits for neither. The first block holds the view's
 * lock from before it looks for the order until the build ends, so a block another request asks
 * for meanwhile waits for the order and reads it. A later block that still finds none
 * builds it before it answers. A later block reads the files that changed since from the journal and from the file
 * ids above the highest the order saw, as {@see KeptFolderViews} does. When none of them is in the
 * order and none of them is a file the view shows now, the order stays as it is and only its marks
 * move. When one of them is, its place in the order is not known without its sort value compared
 * with those of every file around it, so the order is built again. An order whose query reads a
 * table the journal does not cover is kept on that table's change count, and built again once the
 * count moves. A query that reads a filter set or a rollup the request materialized is kept on the
 * counts it was filled at, see {@see SharedQuerySets}, and a query that reads what no count covers,
 * such as a TEMP table a request filled for itself, is never kept.
 *
 * At most {@see SettingsRegistry::KEPT_FLAT_ORDERS_MAX} orders are kept, and the one read longest
 * ago makes room. {@see KeptFolderViews::prune()} drops an order no page read for a week, or that
 * is too far behind the journal, with the journal rows every kept view and order applied.
 */
class KeptFlatOrders
{
    /** The TEMP table an order is built in, in the view's order. */
    private const string BUILD_TABLE = 'kept_flat_build';

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    /** @var array<string, true> The query hashes this worker found the journal cannot keep. */
    private array $refused = [];

    private bool $tempReady = false;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly ConnectionChangeProbe $probe,
        private readonly KeptFolderViews $folderViews,
        private readonly MonotonicClock $clock,
        private readonly FolderCountLock $lock,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * The ids of the files of the view `$key` from position `$offset`, at most `$limit` of them in
     * the view's order, and how many files the view shows, read from the order kept of it, or null
     * when the view cannot be kept or a read failed, and then the caller reads the block as before.
     * An order that is missing or out of date is built now when `$build` is true, and otherwise the
     * answer is null and {@see keep()} builds it later.
     *
     * `$order` builds {@see MediaTableQueryBuilder::buildKeptOrderQuery()}, of every file with false
     * and of the changed files with true. The text and bindings of the first say which view the
     * order holds, so an order whose filter, sort, or hidden libraries changed is built again.
     *
     * A request that holds the view's lock, see {@see hold()}, passes it as `$held`, and the block
     * then takes the lock no second time.
     *
     * @param \Closure(bool): BuiltQuery $order
     * @return array{ids: list<int>, total_files: int}|null
     */
    public function block(string $key, \Closure $order, int $offset, int $limit, bool $build = true, ?HeldFolderCountLock $held = null): ?array
    {
        $full = $order(false);
        $hash = self::hashOf($full);
        if (isset($this->refused[$hash])) {
            return null;
        }
        $kept = $held !== null
            ? $this->current($key, $hash, $full, $order, $build)
            : $this->lock->run('flat ' . $key, fn(): ?array => $this->current($key, $hash, $full, $order, $build));
        if (!is_array($kept)) {
            return null;
        }
        $orderId = RowCast::int($kept['id'] ?? null);
        $ids = $this->ok($this->runner->fetchColumnList(
            'SELECT file_id FROM "runtime"."cache_flat_order_files" WHERE order_id = :order AND position > :from AND position <= :to ORDER BY position',
            [':order' => [$orderId, SQLITE3_INTEGER], ':from' => [max(0, $offset), SQLITE3_INTEGER], ':to' => [max(0, $offset) + max(0, $limit), SQLITE3_INTEGER]],
            'kept flat view order block',
            LogCategory::forClass(self::class),
        ));

        return $ids === null ? null : ['ids' => array_map(RowCast::int(...), array_values($ids)), 'total_files' => RowCast::int($kept['total_files'] ?? null)];
    }

    /**
     * Takes the lock of the view `$key`, which a first block holds from before it looks for the
     * order until {@see keep()} has built it, or null when the lock file cannot be opened. A lock
     * another request held past the time limit comes back holding nothing, and the request then
     * goes on without it, as {@see FolderCountLock::run()} does.
     */
    public function hold(string $key): ?HeldFolderCountLock
    {
        return $this->lock->hold('flat ' . $key);
    }

    /** Whether this worker found that the order of `$full` cannot be kept, see {@see KeptFolderViews::fixedTables()}. */
    public function refuses(BuiltQuery $full): bool
    {
        return isset($this->refused[self::hashOf($full)]);
    }

    /**
     * Builds the order of the view `$key` when none is kept or a change reached it, and brings a
     * kept one up to date, while holding the view's {@see FolderCountLock} as a block does. It runs
     * once the answer of the view's first block is sent, so a later block reads the order rather
     * than build it, and a block another worker asks for meanwhile waits for the build and reads
     * what it stored.
     *
     * A first block that held the view's lock since it looked for the order passes it as `$held`,
     * which is let go once the build ends.
     *
     * @param \Closure(bool): BuiltQuery $order the same as {@see block()} takes
     */
    public function keep(string $key, \Closure $order, ?HeldFolderCountLock $held = null): void
    {
        try {
            $this->keepHeld($key, $order, $held);
        } finally {
            $held?->release();
        }
    }

    /**
     * @param \Closure(bool): BuiltQuery $order
     */
    private function keepHeld(string $key, \Closure $order, ?HeldFolderCountLock $held): void
    {
        $startedAt = $this->clock->now();
        $full = $order(false);
        $hash = self::hashOf($full);
        if (isset($this->refused[$hash])) {
            return;
        }
        $kept = $held !== null
            ? $this->current($key, $hash, $full, $order, true)
            : $this->lock->run('flat ' . $key, fn(): ?array => $this->current($key, $hash, $full, $order, true));
        $this->logger->debug(sprintf(
            'Kept Flat view order made ready after the first block in %.2fms (files=%s).',
            ($this->clock->now() - $startedAt) * 1000,
            is_array($kept) ? CountFormatter::format($kept['total_files']) : 'none',
        ), LogCategory::forClass(self::class));
    }

    /**
     * The kept order of `$key`, brought up to date, or built now when it is missing or a change
     * reached it and `$build` is true, or null when it is not built now, the view cannot be kept,
     * or a read or a write failed.
     *
     * @param \Closure(bool): BuiltQuery $order
     * @return array{id: int, total_files: int}|null
     */
    private function current(string $key, string $hash, BuiltQuery $full, \Closure $order, bool $build): ?array
    {
        $kept = $this->find($key);
        if ($kept !== null && $kept['query_hash'] === $hash) {
            $applied = $this->apply($kept, $order);
            if ($applied === null) {
                return null;
            }
            if ($applied) {
                return ['id' => $kept['id'], 'total_files' => $kept['total_files']];
            }
        }
        if (!$build) {
            return null;
        }
        $fixed = $this->folderViews->fixedTables($full);
        if ($fixed === null) {
            $this->refused[$hash] = true;
            $this->logger->debug('This Flat view reads what the journal of changed files does not cover, so its order is not kept.', LogCategory::forClass(self::class));

            return null;
        }

        return $this->build($key, $hash, $full, $fixed);
    }

    /**
     * Whether the kept order is still the view's order once the files that changed since were read,
     * and moves its marks past them when it is, or null when a read or a write failed. A table the
     * journal does not cover that changed, a journal that no longer holds every change since, or a
     * changed file that is in the order or is a file the view shows now says it is not.
     *
     * @param array{id: int, journal_token: string, journal_seq: int, file_seq: int, fixed: array<string, int>, read_at: int} $kept
     * @param \Closure(bool): BuiltQuery $order
     */
    private function apply(array $kept, \Closure $order): ?bool
    {
        if ($kept['fixed'] !== []) {
            $counts = $this->probe->countsBefore();
            if ($counts === null || !ConnectionChangeProbe::unchanged($kept['fixed'], $counts)) {
                return false;
            }
        }
        $marks = $this->folderViews->journalMarks();
        if ($marks === null) {
            return null;
        }
        if ($marks['token'] === $kept['journal_token'] && $marks['journal'] === $kept['journal_seq'] && $marks['files'] === $kept['file_seq'] && $marks['pruned'] <= $kept['journal_seq']) {
            // An order no write reached since is read without a write, and its read time is
            // written once a day, which is all the pruning needs.
            $readAt = time();
            if ($kept['read_at'] < $readAt - 86400) {
                $this->touch($kept['id'], $marks);
            }

            return true;
        }
        // Before the transaction, which rolls back when the order is built again.
        if (!$this->folderViews->ensureTempTables()) {
            return null;
        }
        $startedAt = $this->clock->now();
        $outcome = $this->transactions->runImmediateOn('runtime', 'cache_flat_orders', function () use ($kept, $order): bool|string {
            $marks = $this->folderViews->journalMarks();
            if ($marks === null) {
                return 'failed';
            }
            // A new token means a restore brought back other files, none of which the journal names.
            if ($marks['token'] !== $kept['journal_token'] || $kept['journal_seq'] < $marks['pruned'] || $kept['journal_seq'] > $marks['journal'] || $kept['file_seq'] > $marks['files']) {
                return false;
            }
            $pending = $this->ok($this->runner->fetchScalarInt(
                'SELECT COUNT(*) FROM media_changes WHERE seq > :from AND seq <= :to',
                [':from' => [$kept['journal_seq'], SQLITE3_INTEGER], ':to' => [$marks['journal'], SQLITE3_INTEGER]],
                'kept flat view order journal size',
                LogCategory::forClass(self::class),
            ));
            if ($pending === null) {
                return 'failed';
            }
            if ($pending + $marks['files'] - $kept['file_seq'] > SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES) {
                return false;
            }
            if (!$this->folderViews->fillChanged($kept['journal_seq'], $marks['journal'], $kept['file_seq'], $marks['files'])) {
                return 'failed';
            }
            $changed = $order(true);
            $listed = $this->ok($this->runner->fetchScalarInt(
                'SELECT EXISTS (SELECT 1 FROM "runtime"."cache_flat_order_files" WHERE order_id = :order AND file_id IN (SELECT id FROM temp.' . KeptFolderViews::CHANGED_TABLE . '))',
                [':order' => [$kept['id'], SQLITE3_INTEGER]],
                'kept flat view order changed files',
                LogCategory::forClass(self::class),
            ));
            /* sql-identifier: the query is the builder's */
            $shown = $this->ok($this->runner->fetchScalarInt('SELECT EXISTS (' . $changed->sql . ')', $changed->bindings, 'kept flat view order changed files shown', LogCategory::forClass(self::class)));
            if ($listed === null || $shown === null) {
                return 'failed';
            }
            if ($listed !== 0 || $shown !== 0) {
                return false;
            }

            return $this->touch($kept['id'], $marks) ? true : 'failed';
        }, 'apply kept flat view order');
        if ($outcome === true) {
            $this->logger->debug(sprintf('Kept Flat view order read past the changed files in %.2fms.', ($this->clock->now() - $startedAt) * 1000), LogCategory::forClass(self::class));
        }

        return is_bool($outcome) ? $outcome : null;
    }

    /**
     * Writes the journal's marks and the read time to the order's row.
     *
     * @param array{token: string, journal: int, files: int, pruned: int} $marks
     */
    private function touch(int $orderId, array $marks): bool
    {
        return $this->ok($this->runner->execute(
            'UPDATE "runtime"."cache_flat_orders" SET journal_seq = :journal, file_seq = :files, read_at = :now WHERE id = :id',
            [
                ':journal' => [$marks['journal'], SQLITE3_INTEGER],
                ':files' => [$marks['files'], SQLITE3_INTEGER],
                ':now' => [time(), SQLITE3_INTEGER],
                ':id' => [$orderId, SQLITE3_INTEGER],
            ],
            'kept flat view order read',
            LogCategory::forClass(self::class),
        )) !== null;
    }

    /**
     * Builds the order from every file the view shows: a TEMP table is filled in the view's order
     * in one read of the database with the journal's marks, and then copied to runtime.db in place
     * of what the order held, and the order read longest ago makes room when more than
     * {@see SettingsRegistry::KEPT_FLAT_ORDERS_MAX} are kept.
     *
     * @param array<string, int> $fixed
     * @return array{id: int, total_files: int}|null
     */
    private function build(string $key, string $hash, BuiltQuery $full, array $fixed): ?array
    {
        if (!$this->ensureTempTable()) {
            return null;
        }
        $startedAt = $this->clock->now();
        $category = LogCategory::forClass(self::class);
        $build = 'temp.' . self::BUILD_TABLE;
        $marks = $this->transactions->runImmediateOn('temp', self::BUILD_TABLE, function () use ($full, $build, $category): array|false {
            $marks = $this->folderViews->journalMarks();
            if ($marks === null) {
                return false;
            }
            /* sql-identifier: the TEMP table is a class constant */
            if ($this->ok($this->runner->execute("DELETE FROM {$build}", [], 'kept flat view order build', $category)) === null) {
                return false;
            }
            // The rowid follows the order the statement gives its rows, so it is each file's position.
            /* sql-identifier: the TEMP table is a class constant and the query is the builder's */
            if ($this->ok($this->runner->execute("INSERT INTO {$build} (file_id) SELECT id FROM (" . $full->sql . ')', $full->bindings, 'kept flat view order build', $category)) === null) {
                return false;
            }

            return $marks;
        }, 'build kept flat view order');
        if (!is_array($marks)) {
            return null;
        }
        $readMs = ($this->clock->now() - $startedAt) * 1000;
        $fixedJson = Json::encodeValue((object) $fixed) ?? '{}';
        $stored = $this->transactions->runImmediateOn('runtime', 'cache_flat_orders', function () use ($key, $hash, $fixedJson, $marks, $build, $category): array|false {
            $now = time();
            $rows = $this->ok($this->runner->executeReturning(
                'INSERT INTO "runtime"."cache_flat_orders" (view_key, query_hash, fixed_json, journal_token, journal_seq, file_seq, total_files, built_at, read_at)
                 VALUES (:key, :hash, :fixed, :token, :journal, :files, 0, :now, :now)
                 ON CONFLICT (view_key) DO UPDATE SET query_hash = excluded.query_hash, fixed_json = excluded.fixed_json, journal_token = excluded.journal_token,
                     journal_seq = excluded.journal_seq, file_seq = excluded.file_seq, built_at = excluded.built_at, read_at = excluded.read_at
                 RETURNING id',
                [
                    ':key' => [$key, SQLITE3_TEXT],
                    ':hash' => [$hash, SQLITE3_TEXT],
                    ':fixed' => [$fixedJson, SQLITE3_TEXT],
                    ':token' => [$marks['token'], SQLITE3_TEXT],
                    ':journal' => [$marks['journal'], SQLITE3_INTEGER],
                    ':files' => [$marks['files'], SQLITE3_INTEGER],
                    ':now' => [$now, SQLITE3_INTEGER],
                ],
                'kept flat view order row',
                $category,
            ));
            $orderId = RowCast::int(($rows[0] ?? [])['id'] ?? null);
            if ($rows === null || $orderId === 0) {
                return false;
            }
            $order = [':order' => [$orderId, SQLITE3_INTEGER]];
            /* sql-identifier: the TEMP table is a class constant */
            $copied = $this->ok($this->runner->execute('DELETE FROM "runtime"."cache_flat_order_files" WHERE order_id = :order', $order, 'kept flat view order forgotten', $category)) !== null
                && $this->ok($this->runner->execute("INSERT INTO \"runtime\".\"cache_flat_order_files\" (order_id, position, file_id) SELECT :order, rowid, file_id FROM {$build} ORDER BY rowid", $order, 'kept flat view order copy', $category)) !== null;
            $total = $copied ? $this->ok($this->runner->fetchScalarInt("SELECT COUNT(*) FROM {$build}", [], 'kept flat view order files', $category)) : null;
            if ($total === null || $this->ok($this->runner->execute('UPDATE "runtime"."cache_flat_orders" SET total_files = :total WHERE id = :order', $order + [':total' => [$total, SQLITE3_INTEGER]], 'kept flat view order total', $category)) === null) {
                return false;
            }
            $oldest = $this->ok($this->runner->fetchColumnList(
                'SELECT id FROM "runtime"."cache_flat_orders" ORDER BY read_at DESC, id DESC LIMIT -1 OFFSET :max',
                [':max' => [SettingsRegistry::KEPT_FLAT_ORDERS_MAX, SQLITE3_INTEGER]],
                'kept flat view orders past the most',
                $category,
            ));
            foreach ($oldest ?? [] as $id) {
                $dropped = [':order' => [RowCast::int($id), SQLITE3_INTEGER]];
                if ($this->ok($this->runner->execute('DELETE FROM "runtime"."cache_flat_order_files" WHERE order_id = :order', $dropped, 'kept flat view order dropped', $category)) === null
                    || $this->ok($this->runner->execute('DELETE FROM "runtime"."cache_flat_orders" WHERE id = :order', $dropped, 'kept flat view order dropped', $category)) === null) {
                    return false;
                }
            }

            return $oldest === null ? false : ['id' => $orderId, 'total_files' => $total];
        }, 'store kept flat view order');
        /* sql-identifier: the TEMP table is a class constant */
        $this->runner->execute("DELETE FROM {$build}", [], 'kept flat view order build cleared', $category)->log($this->resultHandler, __METHOD__);
        if (!is_array($stored)) {
            return null;
        }
        $kept = ['id' => RowCast::int($stored['id'] ?? null), 'total_files' => RowCast::int($stored['total_files'] ?? null)];
        $this->logger->debug(sprintf(
            'Kept Flat view order built in %.2fms (read=%.2fms files=%s).',
            ($this->clock->now() - $startedAt) * 1000,
            $readMs,
            CountFormatter::format($kept['total_files']),
        ), $category);

        return $kept;
    }

    /** What says which view an order holds: the text and bindings of its query of every file. */
    private static function hashOf(BuiltQuery $full): string
    {
        return sha1($full->sql . "\n" . (Json::encodeValue($full->bindings) ?? ''));
    }

    /**
     * The kept order `$key`, or null when none is kept or its row cannot be read.
     *
     * @return array{id: int, query_hash: string, journal_token: string, journal_seq: int, file_seq: int, fixed: array<string, int>, total_files: int, read_at: int}|null
     */
    private function find(string $key): ?array
    {
        $row = $this->ok($this->runner->fetchOne(
            'SELECT id, query_hash, fixed_json, journal_token, journal_seq, file_seq, total_files, read_at FROM "runtime"."cache_flat_orders" WHERE view_key = :key',
            [':key' => [$key, SQLITE3_TEXT]],
            'kept flat view order',
            LogCategory::forClass(self::class),
        ));
        if ($row === null) {
            return null;
        }
        $error = null;
        $decoded = Json::decodeValue(RowCast::string($row['fixed_json'] ?? null), $error);
        if (!is_array($decoded)) {
            return null;
        }
        $fixed = [];
        foreach ($decoded as $table => $count) {
            if (!is_string($table) || !is_int($count)) {
                return null;
            }
            $fixed[$table] = $count;
        }

        return [
            'id' => RowCast::int($row['id'] ?? null),
            'query_hash' => RowCast::string($row['query_hash'] ?? null),
            'journal_token' => RowCast::string($row['journal_token'] ?? null),
            'journal_seq' => RowCast::int($row['journal_seq'] ?? null),
            'file_seq' => RowCast::int($row['file_seq'] ?? null),
            'fixed' => $fixed,
            'total_files' => RowCast::int($row['total_files'] ?? null),
            'read_at' => RowCast::int($row['read_at'] ?? null),
        ];
    }

    /** Creates this connection's TEMP table once. */
    private function ensureTempTable(): bool
    {
        if ($this->tempReady) {
            return true;
        }
        /* sql-identifier: the TEMP table is a class constant */
        $this->tempReady = $this->ok($this->runner->execute('CREATE TEMP TABLE IF NOT EXISTS ' . self::BUILD_TABLE . ' (file_id INTEGER NOT NULL)', [], 'kept flat view order temp table', LogCategory::forClass(self::class))) !== null;

        return $this->tempReady;
    }

    /**
     * The value of a successful `$result`, after it is logged, or null when it failed.
     *
     * @template T
     * @param Result<T> $result
     * @return T|null
     */
    private function ok(Result $result): mixed
    {
        $result->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : null;
    }
}
