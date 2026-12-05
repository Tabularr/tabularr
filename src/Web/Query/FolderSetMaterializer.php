<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;

/**
 * Keeps the folders of one Folder view in the order of a column, in TEMP tables of this worker's
 * connection, so a block is a seek of the folders it reaches rather than a value of every folder.
 * An order whose values were read at change counts is also stored in runtime.db through
 * {@see SharedQuerySets}, so the other worker reads it while none of those counts moved, and one
 * worker puts the folders in order while a request on the other waits for it.
 *
 * The values are one table and their order another, so the other direction reads no value again.
 * When {@see ConnectionChangeProbe} reports a database change, a set whose values were read only
 * from tables and columns that `app_table_changes` counts, and TEMP sets kept on such counts, is
 * kept while none of those counts moved, and any other set is dropped then, except as
 * {@see TitleSetMaterializer} keeps one. The order reads only the values, so the counts the values
 * were filled at are the set's. Values worked out in steps beforehand, see
 * {@see PreparedSortFiles}, record the counts their steps were read at, which the file that holds
 * them keeps, joined with the counts of the files the folders are named by. Folder view by name
 * never comes here. See
 * docs/VIRTUAL_SCROLL.md "Folders by a column".
 *
 * @phpstan-type FolderSet = array{folders: int, files: int}
 */
class FolderSetMaterializer
{
    /** Table-name prefix of the set's tables. */
    public const string TABLE_PREFIX = 'tbr_folders_';

    private const string VALUES = self::TABLE_PREFIX . 'values';
    private const string ORDER = self::TABLE_PREFIX . 'order';
    private const string PARTS = 'tbr_folder_parts';

    /** How many stored orders the workers keep, the ones read longest ago making room. */
    private const int KEPT_ORDERS = 4;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /** @var array{values: string, order: string, filled_at: float, folders: int, files: int, stamp: int|null, watched: array<string, int>|null}|null */
    private ?array $kept = null;

    /**
     * The change counts the values {@see fillValues()} filled last were read at, or null when no
     * count covers what they read.
     *
     * @var array<string, int>|null
     */
    private ?array $valued = null;

    private ?int $dataVersion = null;

    private ?int $totalChanges = null;

    /**
     * The stored order the request reads, which {@see find()} or {@see fill()} found, or null when
     * the request reads this connection's own tables.
     *
     * @var array{id: int, folders: int, files: int}|null
     */
    private ?array $shared = null;

    /**
     * @param (\Closure(): int)|null $wallClock the Unix time at which the dates of a filter that name
     *     a time from now are read, which a test holds still, or null for `time()`
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MediaTableQueryBuilder $mediaTableQueryBuilder,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
        private readonly FolderGroupCountCacheRepository $fileStamps,
        private readonly PreparedSortFiles $preparedSorts,
        private readonly SharedQuerySets $sharedQuerySets,
        private readonly ?\Closure $wallClock = null,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * Whether the request's set is kept. It is read before anything else of the request writes to
     * TEMP, because those writes move the connection's change count.
     */
    public function find(MediaQueryState $state): bool
    {
        $state->folderSetKey = $this->valuesKey($state);
        $this->shared = null;
        $marks = $this->connectionChangeProbe->read(self::TABLE_PREFIX);
        if ($this->kept === null || $marks === null || $marks->tables < 2) {
            // Nothing is kept, or the connection was reopened and its TEMP tables are gone.
            $this->kept = null;

            return $this->readsStored($state);
        }
        $held = $this->kept['values'] === $this->valuesKey($state);
        $ordered = $held && $this->kept['order'] === self::orderKey($state);
        if ($marks->changedSince($this->dataVersion, $this->totalChanges, 2) && !$this->stillHolds($held, $ordered, $state) && !$this->connectionChangeProbe->stillCounted($this->kept['watched'])) {
            $this->drop();

            return $this->readsStored($state);
        }

        return $ordered || $this->readsStored($state);
    }

    /**
     * Fills or reorders the set. The caller runs it where the request's filter sets are
     * materialized, and no TEMP write of the request follows it.
     *
     * @return Result<null>
     */
    public function fill(MediaQueryState $state): Result
    {
        $this->shared = null;

        return $this->sharedQuerySets->alone(
            SharedQuerySets::FOLDER_ORDER,
            $this->storedKey($state),
            function () use ($state): Result {
                if ($this->readsStored($state)) {
                    $this->logger->debug('Folder order found after waiting for another worker.', LogCategory::forClass(self::class));

                    return Result::success('Folder order found.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
                $filled = $this->fillHere($state);
                if ($filled->isSuccess()) {
                    $this->store($state);
                }

                return $filled;
            },
            fn(): Result => $this->fillHere($state),
        );
    }

    /**
     * Fills or reorders this connection's own tables.
     *
     * @return Result<null>
     */
    private function fillHere(MediaQueryState $state): Result
    {
        $startedAt = $this->monotonicClock->now();
        if ($this->kept === null || $this->kept['values'] !== $this->valuesKey($state)) {
            $this->drop();
            // Read before the files are, so one that arrives meanwhile moves it.
            $stamp = $this->stampOf($state);
            $filled = $this->fillValues($state);
            if ($filled->isFailure()) {
                $this->drop();

                return $this->failed($filled);
            }
            $this->kept = ['values' => $this->valuesKey($state), 'order' => '', 'filled_at' => $this->monotonicClock->now(), 'folders' => 0, 'files' => 0, 'stamp' => $stamp, 'watched' => $this->valued];
        }
        $order = self::quoted(self::ORDER);
        $ordered = $this->run([
            ['DROP TABLE IF EXISTS ' . self::quoted('temp.' . self::ORDER), []],
            ['CREATE TEMP TABLE ' . $order . ' (start INTEGER PRIMARY KEY, d TEXT NOT NULL, cnt INTEGER NOT NULL)', []],
            ['INSERT INTO ' . $order . ' (start, d, cnt) ' . self::orderedSql($state), []],
        ]);
        $totals = $ordered->isFailure() ? $ordered : $this->sqliteStatementRunner->fetchOne(
            /* sql-identifier: a quoted constant */
            'SELECT COUNT(1) AS folders, COALESCE(SUM(cnt), 0) AS files FROM ' . $order,
            [],
            'folder order totals',
            LogCategory::forClass(self::class),
        );
        if ($totals->isFailure()) {
            $this->drop();

            return $this->failed($totals);
        }
        $row = $totals->getValue();
        $this->kept['order'] = self::orderKey($state);
        $this->kept['folders'] = RowCast::int($row['folders'] ?? null);
        $this->kept['files'] = RowCast::int($row['files'] ?? null);
        $marks = $this->connectionChangeProbe->read(self::TABLE_PREFIX);
        $this->dataVersion = $marks?->dataVersion;
        $this->totalChanges = $marks?->totalChanges;
        $this->logger->debug(sprintf(
            'Folder order of %s folders in %.1fms.',
            CountFormatter::format($this->kept['folders']),
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));

        return Result::success('Folder order filled.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return FolderSet how many folders and files the filled set holds */
    public function totals(): array
    {
        if ($this->shared !== null) {
            return ['folders' => $this->shared['folders'], 'files' => $this->shared['files']];
        }

        return ['folders' => $this->kept['folders'] ?? 0, 'files' => $this->kept['files'] ?? 0];
    }

    /**
     * The folders whose rows reach into a window of the interleaved sequence, with the position of
     * each one's header.
     *
     * @return Result<list<array{pos: int, label: string, count: int}>>
     */
    public function window(int $offset, int $end): Result
    {
        $order = self::quoted('temp.' . self::ORDER);
        $rows = $this->shared !== null
            ? $this->sqliteStatementRunner->fetchAll(
                'SELECT n AS start, group_label AS d, cnt FROM "runtime"."cache_query_set_folders" WHERE set_id = :id'
                    . ' AND n >= COALESCE((SELECT MAX(n) FROM "runtime"."cache_query_set_folders" WHERE set_id = :id AND n <= :offset), 0) AND n < :end ORDER BY n',
                [':id' => [$this->shared['id'], SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER], ':end' => [$end, SQLITE3_INTEGER]],
                'stored folder order window',
                LogCategory::forClass(self::class),
            )
            : $this->sqliteStatementRunner->fetchAll(
                /* sql-identifier: a quoted constant */
                'SELECT start, d, cnt FROM ' . $order . ' WHERE start >= COALESCE((SELECT MAX(start) FROM ' . $order . ' WHERE start <= :offset), 0) AND start < :end ORDER BY start',
                [':offset' => [$offset, SQLITE3_INTEGER], ':end' => [$end, SQLITE3_INTEGER]],
                'folder order window',
                LogCategory::forClass(self::class),
            );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'pos' => RowCast::int($row['start'] ?? null),
            'label' => RowCast::string($row['d'] ?? null),
            'count' => RowCast::int($row['cnt'] ?? null),
        ], array_values($rows->getValue())), 'Folder order window read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether a sort has to be prepared first, see {@see PreparedSortFiles::holds()}. */
    public function hasToBePrepared(MediaQueryState $state, bool $ofOpenView): bool
    {
        return FolderColumnValues::isSlow($state->folderSort) && !$this->preparedSorts->holds($this->valuesKey($state), $ofOpenView);
    }

    /**
     * Reads the folders' values in steps, see {@see PreparedSortFiles::prepare()}.
     *
     * @return Result<string>
     */
    public function prepare(MediaQueryState $state, string $ticket): Result
    {
        return FolderColumnValues::isSlow($state->folderSort)
            ? $this->preparedSorts->prepare($this->valuesKey($state), $ticket, function () use ($state): \Generator {
                return $this->steps($state);
            })
            : Result::successWithString('ready', '', LogLevel::Debug);
    }

    /** Drops the set's tables, so the next request fills it again. */
    public function drop(): void
    {
        $this->kept = null;
        $this->shared = null;
        foreach ([self::VALUES, self::ORDER, self::PARTS] as $table) {
            $this->run([['DROP TABLE IF EXISTS ' . self::quoted('temp.' . $table), []]])->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Whether runtime.db holds the request's order at the change counts it was read at, which
     * {@see window()} then reads.
     */
    private function readsStored(MediaQueryState $state): bool
    {
        $key = $this->storedKey($state);
        $stored = $this->sharedQuerySets->find(SharedQuerySets::FOLDER_ORDER, [$key])[$key] ?? null;
        if ($stored === null || !SharedQuerySets::holds($stored['watched'], $this->connectionChangeProbe->changeCounts())) {
            return false;
        }
        $this->sharedQuerySets->touch($stored['id']);
        $this->shared = ['id' => $stored['id'], 'folders' => RowCast::int($stored['meta']['folders'] ?? null), 'files' => RowCast::int($stored['meta']['files'] ?? null)];
        $this->logger->debug(sprintf('Folder order of %s folders read from runtime.db.', CountFormatter::format($this->shared['folders'])), LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Stores the order this connection filled in runtime.db when its values were read at change
     * counts, which a write to a table they read moves, so the other worker reads it.
     */
    private function store(MediaQueryState $state): void
    {
        $kept = $this->kept;
        if ($kept === null || $kept['watched'] === null) {
            return;
        }
        $order = self::quoted('temp.' . self::ORDER);
        $this->sharedQuerySets->store(
            SharedQuerySets::FOLDER_ORDER,
            $this->storedKey($state),
            $kept['watched'],
            ['folders' => $kept['folders'], 'files' => $kept['files']],
            fn(int $id): bool => $this->sqliteStatementRunner->execute(
                /* sql-identifier: a quoted constant */
                'INSERT INTO "runtime"."cache_query_set_folders" (set_id, n, group_label, cnt, spellings, ends) SELECT :id, start, d, cnt, 1, start + cnt FROM ' . $order,
                [':id' => [$id, SQLITE3_INTEGER]],
                'store folder order',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__)->isSuccess(),
            self::KEPT_ORDERS,
        );
    }

    /** What a stored order is found by: what its values depend on and the order they are put in. */
    private function storedKey(MediaQueryState $state): string
    {
        return $this->valuesKey($state) . ' ' . self::orderKey($state);
    }

    private function stillHolds(bool $held, bool $ordered, MediaQueryState $state): bool
    {
        if (!$held || $this->kept === null) {
            return false;
        }
        $age = $this->monotonicClock->now() - $this->kept['filled_at'];
        if ($ordered && $state->knownTotalRows !== null && $age < SettingsRegistry::TITLE_SET_BLOCK_SECONDS) {
            return true;
        }

        return $age < SettingsRegistry::TITLE_SET_STAMP_SECONDS && $this->kept['stamp'] !== null && $this->kept['stamp'] === $this->stampOf($state);
    }

    /**
     * Fills the values table, and records in {@see $valued} the change counts the values were read at.
     *
     * @return Result<int>
     */
    private function fillValues(MediaQueryState $state): Result
    {
        $this->valued = null;
        $values = self::quoted(self::VALUES);
        $made = $this->run([
            ['DROP TABLE IF EXISTS ' . self::quoted('temp.' . self::VALUES), []],
            ['CREATE TEMP TABLE ' . $values . ' (d TEXT NOT NULL, cnt INTEGER NOT NULL, v)', []],
        ]);
        if ($made->isFailure()) {
            return $made;
        }
        if (FolderColumnValues::isSlow($state->folderSort)) {
            return $this->fillPreparedValues($state, $values);
        }
        $files = $this->mediaTableQueryBuilder->buildFolderFilesQuery($state, [$state->folderSort]);
        $sql = FolderColumnValues::sql($state->folderSort, $files->sql, $state->filterNarrows() || $state->path !== '');
        $before = $this->connectionChangeProbe->countsBefore();
        $filled = $this->run([['INSERT INTO ' . $values . ' (d, cnt, v) ' . $sql, $files->bindings]]);
        if ($filled->isSuccess()) {
            $this->valued = $this->connectionChangeProbe->watchedSince($before, [$sql]);
        }

        return $filled;
    }

    /**
     * Fills the values table from the values a request prepared, and records in {@see $valued}
     * the counts they were read at, joined with the counts of the files that name the folders.
     *
     * @return Result<int>
     */
    private function fillPreparedValues(MediaQueryState $state, string $values): Result
    {
        if ($this->hasToBePrepared($state, true)) {
            $prepared = $this->prepare($state, bin2hex(random_bytes(8)));
            if ($prepared->isFailure()) {
                return $prepared;
            }
            if ($prepared->getValue() !== 'ready') {
                return Result::runtimeFailure('Another sort is being worked out.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
        }
        $held = $this->preparedSorts->held($this->valuesKey($state));
        if ($held === null) {
            return Result::fileNotFoundFailure('The values of ' . $state->folderSort . ' are not held.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $parts = self::quoted(self::PARTS);
        // A folder is named by one of its files, because its path may be no text JSON can hold.
        $named = 'INSERT INTO ' . $parts . " SELECT f.directory, json_extract(j.value, '$[1]'), json_extract(j.value, '$[2]'), json_extract(j.value, '$[3]'), json_extract(j.value, '$[4]'),"
            . " json_extract(j.value, '$[5]'), json_extract(j.value, '$[6]') FROM json_each(:line) j CROSS JOIN media_files f ON f.id = json_extract(j.value, '$[0]')";
        $merged = 'INSERT INTO ' . $values . ' (d, cnt, v) ' . FolderColumnValues::ofPartialSql($state->folderSort, FolderColumnValues::mergedPartialsSql($parts));
        $statements = [
            ['DROP TABLE IF EXISTS ' . self::quoted('temp.' . self::PARTS), []],
            ['CREATE TEMP TABLE ' . $parts . ' (d TEXT NOT NULL, cnt INTEGER NOT NULL, n INTEGER, c INTEGER, a, b, o)', []],
        ];
        foreach ($held['lines'] as $line) {
            $statements[] = [$named, [':line' => [$line, SQLITE3_TEXT]]];
        }
        $before = $this->connectionChangeProbe->countsBefore();
        $filled = $this->run([...$statements, [$merged, []]]);
        if ($filled->isFailure()) {
            return $filled;
        }
        // Read while the parts table is there, because the probe prepares the statements again.
        $this->valued = ConnectionChangeProbe::joined([$held['watched'], $this->connectionChangeProbe->watchedSince($before, [$named, $merged], [self::PARTS])]);

        return $this->run([['DROP TABLE ' . self::quoted('temp.' . self::PARTS), []]]);
    }

    /**
     * The steps, each reading one range of files, which answer when they end the change counts of
     * what they read, read before the first step.
     *
     * @return \Generator<int, \Closure(): Result<string>, mixed, array<string, int>|null>
     */
    private function steps(MediaQueryState $state): \Generator
    {
        $before = $this->connectionChangeProbe->countsBefore();
        $last = $this->sqliteStatementRunner->fetchScalarInt('SELECT COALESCE(MAX(id), 0) FROM media_files', [], 'folder sort steps', LogCategory::forClass(self::class));
        if ($last->isFailure()) {
            yield static fn(): Result => $last;

            return null;
        }
        $texts = [];
        for ($after = 0; $after < $last->getValue(); $after += SettingsRegistry::FOLDER_VALUES_STEP) {
            $files = $this->mediaTableQueryBuilder->buildFolderFilesQuery($state, [$state->folderSort], [$after, $after + SettingsRegistry::FOLDER_VALUES_STEP]);
            $sql = 'SELECT json_group_array(json_array(r, cnt, n, c, a, b, o)) AS line FROM (' . FolderColumnValues::partialSql($state->folderSort, $files->sql, true) . ')';
            $texts[] = $sql;
            yield fn(): Result => $this->read($sql, $files->bindings);
        }

        // A file added after the last step's range is in no step, and it moves the count of
        // media_files, which every step reads.
        return $this->connectionChangeProbe->watchedSince($before, $texts);
    }

    /**
     * What one step's files say of their folders, as a JSON array of arrays.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<string>
     */
    private function read(string $sql, array $bindings): Result
    {
        $read = $this->sqliteStatementRunner->fetchOne(
            /* sql-identifier: the statement is built from the column catalog and the builder's bound statement */
            $sql,
            $bindings,
            'folder sort values',
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : Result::successWithString(RowCast::string($read->getValue()['line'] ?? null), '', LogLevel::Debug);
    }

    /** The SELECT that puts the folders in order, each with the position of its header. */
    private static function orderedSql(MediaQueryState $state): string
    {
        $text = ' COLLATE ' . ($state->naturalSort ? NaturalCollation::NAME : 'NOCASE');
        $direction = $state->folderDirection === 'desc' ? 'DESC' : 'ASC';
        $order = 'v' . (TitleColumnValues::isNumber($state->folderSort) ? '' : $text) . " {$direction} NULLS LAST, d{$text} ASC, d ASC";

        return "SELECT COALESCE(SUM(cnt + 1) OVER (ORDER BY {$order} ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), 0) AS start, d, cnt FROM " . self::quoted('temp.' . self::VALUES) . " ORDER BY {$order}";
    }

    private function stampOf(MediaQueryState $state): ?int
    {
        if (!$state->isPersistable()) {
            return null;
        }
        $stamp = $this->fileStamps->stamp($state->scopeLibraryIds())->log($this->resultHandler, __METHOD__);

        return $stamp->isSuccess() ? $stamp->getValue() : null;
    }

    /**
     * What the values depend on, worked out before the request's filter sets change the state,
     * with the times the filter's dates name now when one names a time from now, see
     * {@see MediaQueryState::keptKey()}. The change counts that {@see find()} reads cover
     * everything else the values read.
     */
    private function valuesKey(MediaQueryState $state): string
    {
        if ($state->folderSetKey !== '') {
            return $state->folderSetKey;
        }
        $now = $this->wallClock === null ? time() : ($this->wallClock)();

        return 'folders ' . $state->additionalFiles->value . ' ' . $state->folderSort . ' ' . $state->keptKey($now);
    }

    private static function orderKey(MediaQueryState $state): string
    {
        return $state->folderDirection . ($state->naturalSort ? ' natural' : '');
    }

    /**
     * @param Result<mixed> $cause
     * @return Result<never>
     */
    private function failed(Result $cause): Result
    {
        return Result::databaseFailure('The folders of the view could not be sorted. ' . $cause->getMessage())->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs the statements up to the first failure.
     *
     * @param list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> $statements
     * @return Result<int>
     */
    private function run(array $statements): Result
    {
        $ran = Result::successWithInt(0);
        foreach ($statements as [$sql, $bindings]) {
            /* sql-identifier: the table names are constants quoted through SqlIdentifier and the values are the builder's bound statement */
            $ran = $this->sqliteStatementRunner
                ->execute($sql, $bindings, 'folder order', LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($ran->isFailure()) {
                return $ran;
            }
        }

        return $ran;
    }

    private static function quoted(string $table): string
    {
        return SqlIdentifier::quote($table)->quoted;
    }
}
