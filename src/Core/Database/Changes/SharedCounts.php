<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * Keeps the counts every page shows, such as the titles Metadata Matches waits on, in
 * `runtime.cache_shared_counts`, so every web worker reads one stored value and a page does not
 * count it again after each write, which on a large library costs a second or more once the
 * database pages it reads have left memory.
 *
 * Each value is stored with the change count of each table it read, see
 * {@see ConnectionChangeProbe::watchedSince()}, as those counts were before it was read, so a write
 * that landed during the read leaves the value stale and never wrong. A value whose counts have
 * not moved is current. A stale value is counted again by the process that made the write, before
 * that process finishes: a task run's worker runs {@see SharedCountRefresher} as the task ends, and
 * the web kernel runs it after a request whose own writes moved a count, so a decision a person
 * makes shows on the next page. While a task run is running, a page shows the stale value, because
 * that run counts it again when it ends. While none is, which is the case after a run that was
 * stopped partway or a restart, the page counts the value itself and stores it for every worker, so
 * no value stays wrong.
 *
 * A value no change count covers, see {@see TableChangeCounts}, is never stored, and is read each
 * time. A failed read is never stored. A stored value is an integer or an array, as `Json` gives
 * them back, and a key names a count and its few parameters, never a person's input.
 */
class SharedCounts
{
    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    /** Whether {@see SharedCountRefresher} is counting the stale values again, see {@see refreshing()}. */
    private bool $refreshing = false;

    /**
     * The tables whose stale values {@see refreshing()} counts again, keyed as
     * {@see ConnectionChangeProbe::changeCounts()} keys a table, or null for every stale value.
     *
     * @var array<string, true>|null
     */
    private ?array $touched = null;

    /** How many values this process counted since {@see beginRequest()}, for the slow request line. */
    private int $recounts = 0;

    /** How many milliseconds those counts took together. */
    private float $recountMilliseconds = 0.0;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly ConnectionChangeProbe $probe,
        private readonly RunningWriters $writers,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * The stored value of `$key`, or the value `$read` reads now when none is stored, when the
     * stored one is stale and no task run is running that will count it again, or when the
     * refresher asks for it and it is stale. A value read now is stored for every worker.
     *
     * A table in `$unwatched`, keyed as {@see ConnectionChangeProbe::changeCounts()} keys it, such
     * as `main.media_titles`, leaves the value current when only it changes, for a value
     * whose every writer of that table keeps what the value says itself. `$counted` runs with a
     * value that was read now, after it is stored, and never with one read from the store, so it
     * may write what the value says, such as a stored state that the count reads, and says
     * whether it did. It runs in a write transaction, and only while no table the value read has
     * changed since the read, an unwatched one included, so it never writes over what another
     * writer wrote meanwhile, such as a person's decision or a scan's write. When it cannot run, or
     * fails, the stored value is dropped, so the next page reads it again.
     *
     * @template T
     * @param callable(): Result<T> $read
     * @param list<string> $unwatched
     * @param (callable(T): bool)|null $counted
     * @return Result<T>
     */
    public function remember(string $key, callable $read, array $unwatched = [], ?callable $counted = null): Result
    {
        $stored = $this->find($key);
        if ($stored !== null) {
            $counts = $this->probe->changeCounts();
            $current = $counts !== null && ConnectionChangeProbe::unchanged($stored['watched'], $counts);
            $leftAlone = $this->refreshing && $this->touched !== null && array_intersect_key($stored['watched'], $this->touched) === [];
            if ($current || $leftAlone || (!$this->refreshing && $this->writers->anyRunning())) {
                /** @var Result<T> */
                return $stored['result'];
            }
        }
        [$result, $readAt, $stored] = $this->count($key, $read, $unwatched);
        if ($counted !== null && $result->isSuccess()) {
            $this->settle($key, $result->getValue(), $readAt, $counted, $stored);
        }

        return $result;
    }

    /**
     * Runs `$counted` with a value read now, in a write transaction, when no table the value read
     * has changed since `$readAt`, and drops the value `$stored` says this read stored when it
     * does not run or fails. A value no change count covers, or one read inside a transaction, has
     * no `$readAt`, and then `$counted` runs as it is, because nothing tells whether a write landed
     * since. A value this read did not store needs no drop, because the row left in its place,
     * if any, was counted at change counts that have moved since, so the next page counts it again.
     *
     * @template T
     * @param T $value
     * @param array<string, int>|null $readAt
     * @param callable(T): bool $counted
     */
    private function settle(string $key, mixed $value, ?array $readAt, callable $counted, bool $stored): void
    {
        if ($readAt === null) {
            $counted($value);

            return;
        }
        $settle = function () use ($value, $readAt, $counted): bool {
            $now = $this->probe->changeCounts();

            return $now !== null && ConnectionChangeProbe::unchanged($readAt, $now) && $counted($value);
        };
        // A value that read only the main database locks only the main database, so another
        // process that holds runtime.db does not hold every page that counts it.
        $readsOnlyMain = array_filter(array_keys($readAt), static fn(string $table): bool => !str_starts_with($table, 'main.') && !str_starts_with($table, 'temp.')) === [];
        $settled = $readsOnlyMain
            ? $this->transactions->runImmediateOnKey('main', 'app_table_changes', 'name', $settle, 'settle shared count')
            : $this->transactions->runImmediate($settle, 'settle shared count');
        if ($settled !== true && $stored) {
            $this->forget($key);
        }
    }

    /** Drops the stored value of `$key`, so the next page that asks reads it again. */
    private function forget(string $key): void
    {
        $this->runner->execute(
            'DELETE FROM "runtime"."cache_shared_counts" WHERE count_key = :key',
            [':key' => [$key, SQLITE3_TEXT]],
            'forget shared count',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Starts the tally of the values this process counts from zero, which the web kernel does at
     * the start of each request, because a FrankenPHP worker keeps this object across requests and
     * the "Slow request detail" line reports the counts of one request, so it says whether a slow
     * page counted a value a write had left stale.
     */
    public function beginRequest(): void
    {
        $this->recounts = 0;
        $this->recountMilliseconds = 0.0;
    }

    /**
     * How many values this process counted since {@see beginRequest()} by running a statement. A
     * value whose read ran none, such as the figures of a matching with no service turned on,
     * cost nothing and is not stored, so it is not counted here.
     */
    public function recounts(): int
    {
        return $this->recounts;
    }

    /** How many milliseconds the values counted since {@see beginRequest()} took together. */
    public function recountMilliseconds(): float
    {
        return $this->recountMilliseconds;
    }

    /**
     * Runs `$work` with {@see remember()} counting again every stale value it is asked for, for
     * {@see SharedCountRefresher}. With `$touched`, a list of tables keyed as
     * {@see ConnectionChangeProbe::changeCounts()} keys them, it counts again only a stale value
     * that read one of them and gives every other stale value as it is stored, for the process
     * that wrote it, or the next page, to count again.
     *
     * @param callable(): void $work
     * @param list<string>|null $touched
     */
    public function refreshing(callable $work, ?array $touched = null): void
    {
        $this->refreshing = true;
        $this->touched = $touched === null ? null : array_fill_keys($touched, true);
        try {
            $work();
        } finally {
            $this->refreshing = false;
            $this->touched = null;
        }
    }

    /**
     * Whether a value is stored that read one of the tables, keyed as
     * {@see ConnectionChangeProbe::changeCounts()} keys them, so the refresher asks no source for
     * its counts after a write that no stored value read. A failed read says that one may be.
     *
     * @param list<string> $tables
     */
    public function watchesAny(array $tables): bool
    {
        if ($tables === []) {
            return false;
        }
        $in = SqlFragment::inList('w.key', array_values($tables), new SqlPlaceholderAllocator('watched'));
        $found = $this->runner->fetchScalarInt(
            'SELECT EXISTS (SELECT 1 FROM "runtime"."cache_shared_counts" s, json_each(s.watched_json) w WHERE ' . $in->sql . ')',
            $in->bindings,
            'shared counts that read a table',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);

        return $found->isFailure() || $found->getValue() === 1;
    }

    /**
     * Deletes the rows no count was stored under for longer than
     * {@see SettingsRegistry::SHARED_COUNT_KEEP_DAYS}, for Prune History and Logs. A key of a
     * connection no library names any more, such as one of the Unplaced Albums counts, is never
     * read again, and a key a page still asks for is counted and stored again.
     *
     * @return Result<int> How many rows it deleted.
     */
    public function prune(int $now): Result
    {
        $deleted = $this->runner->execute(
            'DELETE FROM "runtime"."cache_shared_counts" WHERE counted_at < :before',
            [':before' => [$now - SettingsRegistry::SHARED_COUNT_KEEP_DAYS * 86_400, SQLITE3_INTEGER]],
            'prune shared counts',
            LogCategory::forClass(self::class),
        );

        return $deleted->isFailure() ? $deleted : Result::successWithInt($deleted->getValue(), 'Deleted ' . CountFormatter::withNoun($deleted->getValue(), 'stored count', 'stored counts') . ' not counted for ' . SettingsRegistry::SHARED_COUNT_KEEP_DAYS . ' days.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Reads the value now and stores it under the change counts read before it, unless no count
     * covers what it read, the read failed, or this connection is inside a transaction, whose
     * writes may yet be rolled back. It returns the value with the change count, read before it,
     * of every table it read, the unwatched ones included, or null in place of those counts when
     * no count covers what it read.
     *
     * @template T
     * @param callable(): Result<T> $read
     * @param list<string> $unwatched
     * The value is stored for every worker in a write that waits at most
     * {@see SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS} for runtime.db's write lock and is left
     * out after it, because the next page that asks counts it again, and a page that waited out
     * the whole busy timeout for it held the Media page for over a minute while another process
     * held runtime.db. The third value says whether it was stored.
     *
     * @return array{0: Result<T>, 1: array<string, int>|null, 2: bool}
     */
    private function count(string $key, callable $read, array $unwatched): array
    {
        $started = hrtime(true);
        $before = $this->probe->countsBefore();

        /** @var array{0: Result<T>, 1: list<string>} $recorded */
        $recorded = $this->probe->recording($read);
        [$result, $texts] = $recorded;
        if ($texts !== []) {
            $this->recounts++;
            $this->recountMilliseconds += max(0.0, (hrtime(true) - $started) / 1_000_000);
        }
        if ($result->isFailure() || $this->probe->inTransaction()) {
            return [$result, null, false];
        }
        $value = $result->getValue();
        $readAt = is_int($value) || is_array($value) ? $this->probe->watchedSince($before, $texts) : null;
        $watched = $readAt === null ? null : array_diff_key($readAt, array_flip($unwatched));
        $valueJson = $watched === null ? null : Json::encodeValue($value);
        $watchedJson = $watched === null ? null : Json::encodeValue($watched);
        if ($valueJson === null || $watchedJson === null) {
            return [$result, $readAt, false];
        }
        $stored = $this->transactions->runImmediateOnUnlessBusy('runtime', 'cache_shared_counts', fn(): bool => $this->runner->execute(
            'INSERT INTO "runtime"."cache_shared_counts" (count_key, value_json, watched_json, counted_at) VALUES (:key, :value, :watched, :at)
             ON CONFLICT (count_key) DO UPDATE SET value_json = excluded.value_json, watched_json = excluded.watched_json, counted_at = excluded.counted_at',
            [
                ':key'     => [$key, SQLITE3_TEXT],
                ':value'   => [$valueJson, SQLITE3_TEXT],
                ':watched' => [$watchedJson, SQLITE3_TEXT],
                ':at'      => [time(), SQLITE3_INTEGER],
            ],
            'store shared count',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__)->isSuccess(), 'store shared count', SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS, 'count_key');

        return [$result, $readAt, $stored === true];
    }

    /**
     * The stored value of `$key` with the change counts it was read at, or null when none is
     * stored, the row cannot be read, or it holds what no read gives.
     *
     * @return array{result: Result<int>|Result<array<array-key, mixed>>, watched: array<string, int>}|null
     */
    private function find(string $key): ?array
    {
        $read = $this->runner->fetchOne(
            'SELECT value_json, watched_json FROM "runtime"."cache_shared_counts" WHERE count_key = :key',
            [':key' => [$key, SQLITE3_TEXT]],
            'find shared count',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        $row = $read->isSuccess() ? $read->getValue() : null;
        if ($row === null) {
            return null;
        }
        $error = null;
        $value = Json::decodeValue(RowCast::string($row['value_json'] ?? null), $error);
        $watched = Json::decodeValue(RowCast::string($row['watched_json'] ?? null), $error);
        if (!is_array($watched) || $watched === []) {
            return null;
        }
        $counts = [];
        foreach ($watched as $table => $count) {
            if (!is_string($table) || !is_int($count)) {
                return null;
            }
            $counts[$table] = $count;
        }
        $category = LogCategory::forClass(self::class);

        return match (true) {
            is_int($value)   => ['result' => Result::successWithInt($value, 'Stored count read.', LogLevel::Debug)->withCategory($category), 'watched' => $counts],
            is_array($value) => ['result' => Result::successWithArray($value, 'Stored count read.', LogLevel::Debug)->withCategory($category), 'watched' => $counts],
            default          => null,
        };
    }
}
