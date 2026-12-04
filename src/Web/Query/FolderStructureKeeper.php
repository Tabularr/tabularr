<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;

/**
 * Keeps the folders of a filtered Folder view by name, which
 * {@see FolderGroupQueryBuilder::buildGroupStructureQuery()} lists, in a TEMP table on this worker's
 * connection, with where each folder's rows end, so the next block of the view and a return to it
 * read the folders of their window from the table rather than run the structure query again.
 *
 * The structure walks the grouping index from its first folder and tests each file against the
 * filter until the window is covered, so on a large library each block of a filter that finds most
 * of its files cost hundreds of milliseconds, most of it the walk past the folders the filter
 * leaves out, and walking every folder costs several times one block. The table therefore holds the folders
 * read so far, and a block past them reads on from the last folder with a bound that seeks the
 * index, see the `$after` of the builder, so each block walks only its own window. A view with
 * Natural sorting orders its folders by another rule, and a statement that names no index, as the
 * builder leaves one to the planner for a filter that finds few files, groups every match before
 * it answers the first, so those tables are filled whole at once, which costs what one block cost.
 *
 * A kept structure is found under the view's {@see MediaQueryState::keptKey()} and the statement
 * with its bindings, and holds while none of the change counts of what the statement read has
 * moved, see {@see ConnectionChangeProbe::watch()}, which counts a filter set the statement reads
 * at the counts that set was filled at. The counts are checked again after the table is read on,
 * so a write that landed meanwhile drops the table rather than join folders of two moments. A
 * statement that reads anything no count covers is never kept, and its view reads the structure
 * itself as before. A connection that was opened again has lost the table, and its view fills it
 * again.
 *
 * At most {@see self::KEPT} structures are kept, and the one asked for longest ago gives up its
 * table. A view with no filter is never kept here, because its structure walks the grouping index
 * past no file and answers its first folders in a few milliseconds.
 *
 * @phpstan-type Kept = array{table: string, watched: array<string, int>, rows: int, ends: int, last: string|null, complete: bool, whole: bool}
 */
class FolderStructureKeeper
{
    /** How many structures a worker keeps, each a filtered view of one row per folder read. */
    private const int KEPT = 2;

    private const string TABLE_PREFIX = 'tbr_folder_structure_';

    /**
     * A read that goes on from a folder and costs more than this many milliseconds did not seek
     * the index, so the rest of that structure is read whole the next time.
     */
    private const float SLOW_READ_ON_MS = 40.0;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /**
     * The kept structures by their key, asked for longest ago first.
     *
     * @var array<string, Kept>
     */
    private array $kept = [];

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * The folders of the view whose rows reach into the window from `$offset` up to `$end`, in
     * the view's order, each with the position of its first row, its label, its file count, and
     * how many folders whose names differ only in capital letters it holds, read from the kept
     * structure, read on where the window passes it. Null says the structure is not kept here,
     * because the view has no filter or the statement reads what no count covers, or because a
     * write landed while it was read on, and the caller reads it itself.
     *
     * `$structure` builds the statement, starting after the folder it is given, or at the first.
     *
     * @param \Closure(?string): BuiltQuery $structure
     * @return Result<list<array{pos: int, label: string, count: int, spellings: int}>>|null
     */
    public function window(MediaQueryState $state, \Closure $structure, int $offset, int $end): ?Result
    {
        if ($state->isPersistable() || $state->view !== 'folder') {
            return null;
        }
        $first = $structure(null);
        $key = hash('sha256', $state->keptKey(time()) . "\n" . $first->sql . "\n" . (Json::encodeValue($first->bindings) ?? serialize($first->bindings)));
        $kept = $this->held($key);
        $startedAt = $this->monotonicClock->now();
        if ($kept === null) {
            // Read before the fill, so a write that lands during it moves them.
            $watched = $this->connectionChangeProbe->watch([$first->sql]);
            if ($watched === null) {
                return null;
            }
            $made = $this->make($key, $watched);
            if ($made->isFailure()) {
                return $made;
            }
            $kept = $made->getValue();
        }
        $filled = 0;
        if (!$kept['complete'] && $kept['ends'] < $end) {
            // A statement that names no index groups every match before it answers the first, as
            // Natural sorting does, so reading it whole costs what reading one window costs.
            $whole = $kept['whole'] || $state->naturalSort || !str_contains($first->sql, ' INDEXED BY ');
            $readAt = $this->monotonicClock->now();
            // A whole read starts at the first folder for Natural sorting, whose order no bound follows.
            $read = $this->readOn($key, $kept, $kept['last'] === null ? $first : $structure($kept['last']), $whole ? PHP_INT_MAX : $end);
            if ($read->isFailure()) {
                $this->drop($key);

                return $read;
            }
            if (!$this->connectionChangeProbe->stillCounted($kept['watched'])) {
                $this->drop($key);

                return null;
            }
            $filled = $read->getValue()['rows'] - $kept['rows'];
            // A statement that lists what its filter finds again each time, such as the items of
            // the titles a rule on titles matches, costs as much from a folder as from the first.
            $slow = $kept['last'] !== null && ($this->monotonicClock->now() - $readAt) * 1000 > self::SLOW_READ_ON_MS;
            $kept = $read->getValue();
            if ($slow) {
                $kept['whole'] = true;
                $this->kept[$key] = $kept;
            }
        }
        $this->logger->debug(sprintf(
            'Folder structure kept (%s folders, %s read now%s) in %.1fms.',
            CountFormatter::format($kept['rows']),
            CountFormatter::format($filled),
            $kept['complete'] ? ', all of them' : '',
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));

        return $this->windowOf($kept['table'], $offset, $end);
    }

    /**
     * Every folder of the view in its order, as {@see window()} reads a window of them, or null
     * when the structure is not kept here.
     *
     * @param \Closure(?string): BuiltQuery $structure
     * @return Result<list<array{pos: int, label: string, count: int, spellings: int}>>|null
     */
    public function all(MediaQueryState $state, \Closure $structure): ?Result
    {
        return $this->window($state, $structure, 0, PHP_INT_MAX);
    }

    /**
     * The kept structure under `$key` when it still holds, moved to the end of the list, or null
     * after dropping one that does not.
     *
     * @return Kept|null
     */
    private function held(string $key): ?array
    {
        $kept = $this->kept[$key] ?? null;
        if ($kept === null) {
            return null;
        }
        if (!$this->present($kept['table']) || !$this->connectionChangeProbe->stillCounted($kept['watched'])) {
            $this->drop($key);

            return null;
        }
        unset($this->kept[$key]);
        $this->kept[$key] = $kept;

        return $kept;
    }

    /**
     * Makes an empty table in a free slot and records it under `$key`.
     *
     * @param array<string, int> $watched
     * @return Result<Kept>
     */
    private function make(string $key, array $watched): Result
    {
        while (count($this->kept) >= self::KEPT) {
            $this->drop((string) array_key_first($this->kept));
        }
        $taken = array_column($this->kept, 'table');
        $slot = 0;
        while (in_array(self::TABLE_PREFIX . $slot, $taken, true)) {
            $slot++;
        }
        $table = self::TABLE_PREFIX . $slot;
        foreach ([
            'DROP TABLE IF EXISTS temp."' . $table . '"',
            'CREATE TEMP TABLE "' . $table . '" (n INTEGER PRIMARY KEY, group_label TEXT NOT NULL, cnt INTEGER NOT NULL, spellings INTEGER NOT NULL, ends INTEGER NOT NULL)',
            'CREATE INDEX "' . $table . '_ends" ON "' . $table . '" (ends)',
        ] as $sql) {
            /* sql-identifier: the table name is this class's prefix and a slot number */
            $done = $this->sqliteStatementRunner->execute($sql, [], 'folder structure', LogCategory::forClass(self::class));
            if ($done->isFailure()) {
                $this->dropTable($table);

                return $done;
            }
        }
        $this->kept[$key] = ['table' => $table, 'watched' => $watched, 'rows' => 0, 'ends' => 0, 'last' => null, 'complete' => false, 'whole' => false];

        return Result::successWithArray($this->kept[$key], '', LogLevel::Debug);
    }

    /**
     * Reads the groups of `$structure` until one ends at or past `$end`, or to the last, appends
     * them to the table, and answers the kept structure as it stands then.
     *
     * @param Kept $kept
     * @return Result<Kept>
     */
    private function readOn(string $key, array $kept, BuiltQuery $structure, int $end): Result
    {
        $ends = $kept['ends'];
        $rows = [];
        $read = $this->sqliteStatementRunner->fetchUntil(
            $structure->sql,
            $structure->bindings,
            'folder structure',
            static function (array $row) use (&$ends, &$rows, $end): bool {
                $count = RowCast::int($row['cnt'] ?? null);
                $spellings = max(1, RowCast::int($row['spellings'] ?? null));
                $ends += $spellings + $count;
                $rows[] = [RowCast::string($row['group_label'] ?? null), $count, $spellings, $ends];

                return $ends < $end;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        if ($rows !== []) {
            $added = $this->sqliteStatementRunner->execute(
                /* sql-identifier: the table name is this class's prefix and a slot number */
                'INSERT INTO "' . $kept['table'] . '" (group_label, cnt, spellings, ends)'
                . " SELECT json_extract(value, '$[0]'), json_extract(value, '$[1]'), json_extract(value, '$[2]'), json_extract(value, '$[3]') FROM json_each(:rows) ORDER BY key",
                [':rows' => [Json::encodeValue($rows) ?? '[]', SQLITE3_TEXT]],
                'folder structure rows',
                LogCategory::forClass(self::class),
            );
            if ($added->isFailure()) {
                return $added;
            }
        }
        $this->kept[$key] = [
            'table'    => $kept['table'],
            'watched'  => $kept['watched'],
            'rows'     => $kept['rows'] + count($rows),
            'ends'     => $ends,
            'last'     => $rows === [] ? $kept['last'] : $rows[array_key_last($rows)][0],
            'whole'    => $kept['whole'],
            // The walk stops short of the window only when no group is left.
            'complete' => $ends < $end || $end === PHP_INT_MAX,
        ];

        return Result::successWithArray($this->kept[$key], '', LogLevel::Debug);
    }

    /**
     * The groups of the table that reach into the window.
     *
     * @return Result<list<array{pos: int, label: string, count: int, spellings: int}>>
     */
    private function windowOf(string $table, int $offset, int $end): Result
    {
        $read = $this->sqliteStatementRunner->fetchAll(
            /* sql-identifier: the table name is this class's prefix and a slot number */
            'SELECT group_label, cnt, spellings, ends FROM "' . $table . '"'
            . ' WHERE n >= COALESCE((SELECT MIN(n) FROM "' . $table . '" WHERE ends > :offset), 9223372036854775807)'
            . ' AND n <= COALESCE((SELECT MIN(n) FROM "' . $table . '" WHERE ends >= :end), 9223372036854775807)'
            . ' ORDER BY n',
            [':offset' => [$offset, SQLITE3_INTEGER], ':end' => [$end, SQLITE3_INTEGER]],
            'kept folder structure',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $groups = [];
        foreach ($read->getValue() as $row) {
            $count = RowCast::int($row['cnt'] ?? null);
            $spellings = max(1, RowCast::int($row['spellings'] ?? null));
            $groups[] = ['pos' => RowCast::int($row['ends'] ?? null) - $spellings - $count, 'label' => RowCast::string($row['group_label'] ?? null), 'count' => $count, 'spellings' => $spellings];
        }

        return Result::successWithArray($groups, 'Kept folder structure read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether the table is still on this connection, which a connection opened again has lost. */
    private function present(string $table): bool
    {
        $found = $this->sqliteStatementRunner->fetchScalarInt(
            "SELECT COUNT(*) FROM temp.sqlite_master WHERE type = 'table' AND name = :name",
            [':name' => [$table, SQLITE3_TEXT]],
            'kept folder structure table',
            LogCategory::forClass(self::class),
        );

        return $found->isSuccess() && $found->getValue() === 1;
    }

    private function drop(string $key): void
    {
        $table = $this->kept[$key]['table'] ?? null;
        unset($this->kept[$key]);
        if ($table !== null) {
            $this->dropTable($table);
        }
    }

    private function dropTable(string $table): void
    {
        /* sql-identifier: the table name is this class's prefix and a slot number */
        $this->sqliteStatementRunner
            ->execute('DROP TABLE IF EXISTS temp."' . $table . '"', [], 'drop folder structure', LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
    }
}
