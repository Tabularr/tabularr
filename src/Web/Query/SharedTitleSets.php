<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;

/**
 * Stores the sets of titles the Posters view lists in runtime.db, once for every web worker, so a
 * worker that did not build a set reads it rather than matching and ordering the library again.
 *
 * {@see TitleSetMaterializer} builds a set in TEMP tables of its own connection, which no other
 * worker sees. FrankenPHP runs two workers or more, and the page and the grid's first block often
 * land on two of them, so each built the set, which on a library of 70,000 titles takes half a
 * second with the database in memory and five seconds after an idle spell. Each set is stored here
 * with what tells whether it still holds: the change count of each table its build read, the stamp
 * of its files when it shows the files of whole libraries, and when it was built. The materializer
 * reads a stored set by the same rules as a set of its own.
 *
 * A key names one view in one order. Each build stores a new row, and the older rows of its key
 * stay until two builds later, so a block of a worker that read the older row's id reads its titles
 * to the end. Runtime.db keeps {@see SettingsRegistry::TITLE_SETS_SHARED} sets, the newest.
 *
 * @phpstan-type SharedTitleSet = array{id: int, titles: int, matches: int, untitled: int, albums_only: bool, stamp: int|null, watched: array<string, int>|null, filled_at: int}
 */
class SharedTitleSets
{
    private const string SETS = 'cache_title_sets';

    private const string POSITIONS = 'cache_title_set_positions';

    /** How many rows of one key stay, the newest and the one a block may still read. */
    private const int ROWS_OF_A_KEY = 2;

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    /** @param (\Closure(): int)|null $clock the Unix time, which a test sets */
    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly ?\Closure $clock = null,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $this->logger);
    }

    /**
     * The newest set stored under `$key`, or null when none is, or when its row cannot be read.
     *
     * @return SharedTitleSet|null
     */
    public function find(string $key): ?array
    {
        $read = $this->runner->fetchOne(
            'SELECT id, titles, matches, untitled, albums_only, stamp, watched_json, filled_at FROM "runtime"."cache_title_sets"'
                . ' WHERE set_key = :key ORDER BY id DESC',
            [':key' => [$key, SQLITE3_TEXT]],
            'find shared title set',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        $row = $read->isSuccess() ? $read->getValue() : null;
        if ($row === null) {
            return null;
        }

        return [
            'id' => RowCast::int($row['id'] ?? null),
            'titles' => RowCast::int($row['titles'] ?? null),
            'matches' => RowCast::int($row['matches'] ?? null),
            'untitled' => RowCast::int($row['untitled'] ?? null),
            'albums_only' => RowCast::int($row['albums_only'] ?? null) === 1,
            'stamp' => RowCast::nullableInt($row['stamp'] ?? null),
            'watched' => self::decodedCounts(RowCast::nullableString($row['watched_json'] ?? null)),
            'filled_at' => RowCast::int($row['filled_at'] ?? null),
        ];
    }

    /**
     * Stores the titles of the TEMP table `$orderTable`, whose rows are `position`, `id`, and
     * `matches`, under `$key`, with the totals, stamp, and change counts of the set, and drops the
     * rows no block reads any more. A failure rolls the write back and leaves the set unstored,
     * which the next worker builds, and so does runtime.db held by another connection past
     * {@see SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS}, which answers a no-op rather than wait
     * out the whole busy timeout.
     *
     * @param array{titles: int, matches: int, untitled: int, albums_only: bool, stamp: int|null, watched: array<string, int>|null} $set
     * @return Result<int> The id of the stored set.
     */
    public function store(string $key, array $set, string $orderTable, int $now): Result
    {
        $watched = $set['watched'] === null ? null : Json::encodeValue($set['watched']);
        $order = SqlIdentifier::quote('temp.' . $orderTable)->quoted;
        $category = LogCategory::forClass(self::class);
        /** @var Result<mixed>|null $failure */
        $failure = null;
        $stored = $this->transactions->runImmediateOnUnlessBusy('runtime', self::SETS, function () use ($key, $set, $watched, $order, $now, $category, &$failure): int|false {
            $inserted = $this->runner->executeReturning(
                'INSERT INTO "runtime"."cache_title_sets" (set_key, titles, matches, untitled, albums_only, stamp, watched_json, filled_at)'
                    . ' VALUES (:key, :titles, :matches, :untitled, :albums, :stamp, :watched, :at) RETURNING id',
                [
                    ':key' => [$key, SQLITE3_TEXT],
                    ':titles' => [$set['titles'], SQLITE3_INTEGER],
                    ':matches' => [$set['matches'], SQLITE3_INTEGER],
                    ':untitled' => [$set['untitled'], SQLITE3_INTEGER],
                    ':albums' => [$set['albums_only'] ? 1 : 0, SQLITE3_INTEGER],
                    ':stamp' => [$set['stamp'], $set['stamp'] === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                    ':watched' => [$watched, $watched === null ? SQLITE3_NULL : SQLITE3_TEXT],
                    ':at' => [$now, SQLITE3_INTEGER],
                ],
                'store shared title set',
                $category,
            );
            $id = $inserted->isSuccess() ? RowCast::int($inserted->getValue()[0]['id'] ?? null) : 0;
            if ($id <= 0) {
                $failure = Result::databaseFailure('The Posters view set could not be stored. ' . $inserted->getMessage())->withCategory($category);

                return false;
            }
            $copied = $this->runner->execute(
                /* sql-identifier: the order table is a TEMP table name quoted through SqlIdentifier */
                'INSERT INTO "runtime"."cache_title_set_positions" (set_id, position, title_id, matches) SELECT :id, position, id, matches FROM ' . $order,
                [':id' => [$id, SQLITE3_INTEGER]],
                'store shared title set positions',
                $category,
            );
            $pruned = $copied->isFailure() ? $copied : $this->prune($key);
            if ($pruned->isFailure()) {
                $failure = $pruned;

                return false;
            }

            return $id;
        }, 'store shared title set', SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS);
        if (is_int($stored)) {
            return Result::successWithInt($stored, 'Posters view set stored for every worker.', LogLevel::Debug)->withCategory($category);
        }
        if ($failure !== null) {
            /** @var Result<int> */
            return $failure;
        }

        return Result::noOp('The Posters view set was not stored, because another connection is writing runtime.db, so the next worker builds it.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The Unix time a set is stored at and its age is read against, the same in every worker and
     * after a restart, so a set built by one worker is as old in the next.
     */
    public function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    /**
     * The table a block of the set `$id` reads, with the columns `position`, `id`, and `matches`
     * of a set's TEMP order table, so a block reads either the same way.
     */
    public static function table(int $id): string
    {
        return '(SELECT position, title_id AS id, matches FROM "runtime"."cache_title_set_positions" WHERE set_id = ' . $id . ')';
    }

    /**
     * Drops the rows of `$key` older than the two newest, and the sets past the newest
     * {@see SettingsRegistry::TITLE_SETS_SHARED} keys' newest rows, with their titles.
     *
     * @return Result<int>
     */
    private function prune(string $key): Result
    {
        $category = LogCategory::forClass(self::class);
        $gone = $this->runner->fetchColumnList(
            'SELECT id FROM "runtime"."cache_title_sets" WHERE set_key = :key AND id NOT IN'
                . ' (SELECT id FROM "runtime"."cache_title_sets" WHERE set_key = :key ORDER BY id DESC LIMIT ' . self::ROWS_OF_A_KEY . ')'
                . ' UNION SELECT id FROM "runtime"."cache_title_sets" WHERE id NOT IN'
                . ' (SELECT id FROM "runtime"."cache_title_sets" ORDER BY id DESC LIMIT ' . (SettingsRegistry::TITLE_SETS_SHARED * self::ROWS_OF_A_KEY) . ')',
            [':key' => [$key, SQLITE3_TEXT]],
            'shared title sets to drop',
            $category,
        );
        if ($gone->isFailure() || $gone->getValue() === []) {
            return $gone->isFailure() ? $gone : Result::successWithInt(0, '', LogLevel::Debug);
        }
        $ids = implode(',', array_map('intval', $gone->getValue()));
        foreach ([self::POSITIONS => 'set_id', self::SETS => 'id'] as $table => $column) {
            $dropped = $this->runner->execute(
                /* sql-identifier: the table and column are this class's constants and the ids are integers */
                'DELETE FROM "runtime".' . SqlIdentifier::quote($table)->quoted . ' WHERE ' . $column . ' IN (' . $ids . ')',
                [],
                'drop shared title sets',
                $category,
            );
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::successWithInt(count($gone->getValue()), '', LogLevel::Debug);
    }

    /** @return array<string, int>|null */
    private static function decodedCounts(?string $json): ?array
    {
        if ($json === null) {
            return null;
        }
        $error = null;
        $decoded = Json::decodeValue($json, $error);
        if (!is_array($decoded)) {
            return null;
        }
        $counts = [];
        foreach ($decoded as $table => $count) {
            if (!is_string($table) || !is_int($count)) {
                return null;
            }
            $counts[$table] = $count;
        }

        return $counts;
    }
}
