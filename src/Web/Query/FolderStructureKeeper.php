<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\RunningWriters;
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
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;

/**
 * Keeps the folders of a Folder view by name, which
 * {@see FolderGroupQueryBuilder::buildGroupStructureQuery()} lists, in runtime.db for every web
 * worker, with where each folder's rows end, so the next block of the view and a return to it, on
 * either worker, read the folders of their window from there rather than run the structure query
 * again.
 *
 * The structure walks the grouping index from its first folder and tests each file against the
 * filter until the window is covered, so on a large library each block of a filter that finds most
 * of its files cost hundreds of milliseconds, most of it the walk past the folders the filter
 * leaves out, and walking every folder costs several times one block. The store therefore holds the
 * folders read so far, and a block past them reads on from the last folder with a bound that seeks
 * the index, see the `$after` of the builder, so each block walks only its own window. A view with
 * Natural sorting orders its folders by another rule, and a statement that names no index, as the
 * builder leaves one to the planner for a filter that finds few files, groups every match before
 * it answers the first, so those structures are filled whole at once, which costs what one block cost.
 *
 * A kept structure is found under the view's {@see MediaQueryState::keptKey()} and the statement
 * with its bindings, see {@see SharedQuerySets}, and holds while none of the change counts of what
 * the statement read has moved, see {@see ConnectionChangeProbe::watch()}, which counts a filter set
 * the statement reads at the counts that set was built at. A window the kept folders already reach
 * is read without a lock. A block that has to read on takes the structure's lock, so one worker
 * reads on at a time and the other waits for the folders it adds, or reads the structure itself
 * once the wait passes the lock's limit. The counts are checked again after the folders are read
 * on, so a write that landed meanwhile leaves the structure unread rather than join folders of two
 * moments. A statement that reads anything no count covers is never kept, and its view reads the
 * structure itself as before.
 *
 * A view with no filter walks the grouping index past no file, so its first folders answer in a few
 * milliseconds and are read without this store. A block far down it walks every folder before it, which
 * took 400 ms for the last blocks of a large library, so from the first block that starts at
 * {@see self::UNFILTERED_FROM_ROW} or later, one folder in {@see self::UNFILTERED_STEP} is kept with
 * where its rows end. A later block seeks the index at the last of those before it and walks on from
 * there. Writing down every folder took longer than half the walk itself. With Natural sorting no
 * bound finds a folder in the index, so that structure is kept whole, as a filtered one is. While a task run writes, each of its writes
 * would leave the structure unread, so it is not filled then, and such a block reads its folders as
 * {@see KeptFolderViews} keeps them across the run's writes, or walks them. A block that finds the
 * structure not filled, because a scan just ended or a file changed, reads its folders from there too
 * when that view is kept, and {@see fillAfterAnswer()} fills the structure once the block is sent, so
 * nobody waits for the walk.
 *
 * At most {@see self::KEPT} structures are kept, and the one read longest ago makes room.
 *
 * @phpstan-type Kept = array{id: int, watched: array<string, int>, rows: int, ends: int, last: string|null, complete: bool, whole: bool}
 */
class FolderStructureKeeper
{
    /** How many structures are kept, each a view of one row per folder read: two filtered ones and the unfiltered one. */
    private const int KEPT = 3;

    /** The row a block of a view with no filter starts at before its structure is kept, whose walk to there takes about 10 ms. */
    private const int UNFILTERED_FROM_ROW = 20_000;

    /** How many folders lie between two kept ones of a view with no filter, whose walk takes about 2 ms. */
    private const int UNFILTERED_STEP = 200;

    /**
     * A read that goes on from a folder and costs more than this many milliseconds did not seek
     * the index, so the rest of that structure is read whole the next time.
     */
    private const float SLOW_READ_ON_MS = 40.0;

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
        private readonly SharedQuerySets $sharedQuerySets,
        private readonly RunningWriters $writers,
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
     * structure, read on where the window passes it. Null says the structure is not kept, because
     * the statement reads what no count covers, or a view with no filter is read near its start or
     * while a task run writes, or because a write landed while it was read on, or another worker held
     * it past the lock's limit, and the caller reads it itself.
     *
     * `$structure` builds the statement, starting after the folder it is given, or at the first. With
     * `$fill` false a window the kept folders do not reach is null as well, so nothing is walked.
     *
     * @param \Closure(?string): BuiltQuery $structure
     * @return Result<list<array{pos: int, label: string, count: int, spellings: int}>>|null
     */
    public function window(MediaQueryState $state, \Closure $structure, int $offset, int $end, bool $fill = true): ?Result
    {
        $unfiltered = $state->isPersistable();
        if (!self::keeps($state, $offset)) {
            return null;
        }
        $first = $structure(null);
        $key = hash('sha256', $state->keptKey(time()) . "\n" . $first->sql . "\n" . (Json::encodeValue($first->bindings) ?? serialize($first->bindings)));
        $startedAt = $this->monotonicClock->now();
        $kept = $this->held($key);
        $filled = 0;
        if ($kept === null || (!$kept['complete'] && $kept['ends'] < $end)) {
            if (!$fill || ($unfiltered && $this->writers->anyRunning())) {
                return null;
            }
            $read = $this->sharedQuerySets->alone(
                SharedQuerySets::STRUCTURE,
                $key,
                fn(): ?Result => $this->readOnAlone($state, $key, $first, $structure, $end),
                static fn(): ?Result => null,
            );
            if ($read === null || $read->isFailure()) {
                return $read;
            }
            ['kept' => $kept, 'filled' => $filled] = $read->getValue();
        }
        $this->logger->debug(sprintf(
            'Folder structure kept (%s folders, %s read now%s) in %.1fms.',
            CountFormatter::format($kept['rows']),
            CountFormatter::format($filled),
            $kept['complete'] ? ', all of them' : '',
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));

        return self::isSparse($state) ? $this->walkedWindow($kept, $structure, $offset, $end) : $this->windowOf($kept['id'], $offset, $end);
    }

    /** Whether the folders of a block that starts at `$offset` are kept: every block of a filtered Folder view, and one far down a view with no filter. */
    private static function keeps(MediaQueryState $state, int $offset): bool
    {
        return $state->view === 'folder' && (!$state->isPersistable() || $offset >= self::UNFILTERED_FROM_ROW);
    }

    /**
     * The work that fills the kept structure up to `$end`, for a block that read its folders elsewhere
     * because the structure did not reach it, or null for a block whose folders are never kept or while
     * a task run writes. The caller leaves it in {@see MediaQueryState::$afterAnswer}. A worker that
     * finds another one filling it waits for that one and walks nothing.
     *
     * @param \Closure(?string): BuiltQuery $structure
     * @return (\Closure(): void)|null
     */
    public function fillAfterAnswer(MediaQueryState $state, \Closure $structure, int $offset, int $end): ?\Closure
    {
        if (!self::keeps($state, $offset) || ($state->isPersistable() && $this->writers->anyRunning())) {
            return null;
        }

        return function () use ($state, $structure, $offset, $end): void {
            $this->window($state, $structure, $offset, $end)?->log($this->resultHandler, __METHOD__);
        };
    }

    /** Whether the kept structure of the view holds one folder in {@see UNFILTERED_STEP} rather than each. */
    private static function isSparse(MediaQueryState $state): bool
    {
        return $state->isPersistable() && !$state->naturalSort;
    }

    /**
     * The groups that reach into the window, read from the view's own files from the last kept folder
     * before it, or null when a write landed since the folders were kept.
     *
     * @param Kept $kept
     * @param \Closure(?string): BuiltQuery $structure
     * @return Result<list<array{pos: int, label: string, count: int, spellings: int}>>|null
     */
    private function walkedWindow(array $kept, \Closure $structure, int $offset, int $end): ?Result
    {
        $from = $this->sqliteStatementRunner->fetchOne(
            'SELECT group_label, ends FROM "runtime"."cache_query_set_folders" WHERE set_id = :id AND ends <= :offset ORDER BY ends DESC',
            [':id' => [$kept['id'], SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER]],
            'kept folder before a block',
            LogCategory::forClass(self::class),
        );
        if ($from->isFailure()) {
            return $from;
        }
        $row = $from->getValue();
        $query = $structure($row === null ? null : RowCast::string($row['group_label'] ?? null));
        $pos = RowCast::int($row['ends'] ?? null);
        $groups = [];
        $read = $this->sqliteStatementRunner->fetchUntil(
            $query->sql,
            $query->bindings,
            'folders of a block',
            static function (array $row) use (&$pos, &$groups, $offset, $end): bool {
                $count = RowCast::int($row['cnt'] ?? null);
                $spellings = max(1, RowCast::int($row['spellings'] ?? null));
                $ends = $pos + $spellings + $count;
                if ($ends > $offset) {
                    $groups[] = ['pos' => $pos, 'label' => RowCast::string($row['group_label'] ?? null), 'count' => $count, 'spellings' => $spellings];
                }
                $pos = $ends;

                return $ends < $end;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return $this->connectionChangeProbe->stillCounted($kept['watched'])
            ? Result::successWithArray($groups, 'Folders of a block read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : null;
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
     * Under the structure's lock: finds it again, which another worker may have read on meanwhile,
     * makes it when none holds, and reads on until the window is covered. Null says it is not kept.
     *
     * @param \Closure(?string): BuiltQuery $structure
     * @return Result<array{kept: Kept, filled: int}>|null
     */
    private function readOnAlone(MediaQueryState $state, string $key, BuiltQuery $first, \Closure $structure, int $end): ?Result
    {
        $kept = $this->held($key);
        if ($kept !== null && ($kept['complete'] || $kept['ends'] >= $end)) {
            return Result::successWithArray(['kept' => $kept, 'filled' => 0], '', LogLevel::Debug);
        }
        if ($kept === null) {
            // Read before the fill, so a write that lands during it moves them.
            $watched = $this->connectionChangeProbe->watch([$first->sql]);
            if ($watched === null) {
                return null;
            }
            $id = $this->sharedQuerySets->store(SharedQuerySets::STRUCTURE, $key, $watched, self::meta(0, 0, null, false, false), null, self::KEPT);
            if ($id === null) {
                return null;
            }
            $kept = ['id' => $id, 'watched' => $watched, 'rows' => 0, 'ends' => 0, 'last' => null, 'complete' => false, 'whole' => false];
        }
        // A statement that names no index groups every match before it answers the first, as
        // Natural sorting does, so reading it whole costs what reading one window costs.
        $whole = $kept['whole'] || $state->naturalSort || !str_contains($first->sql, ' INDEXED BY ');
        $readAt = $this->monotonicClock->now();
        // A whole read starts at the first folder for Natural sorting, whose order no bound follows.
        $sparse = self::isSparse($state);
        $read = $this->readOn($kept, $kept['last'] === null ? $first : $structure($kept['last']), $whole ? PHP_INT_MAX : $end, $sparse ? self::UNFILTERED_STEP : 1);
        if ($read === null) {
            return null;
        }
        if ($read->isFailure()) {
            return $read;
        }
        $filled = $read->getValue()['rows'] - $kept['rows'];
        // A statement that lists what its filter finds again each time, such as the items of
        // the titles a rule on titles matches, costs as much from a folder as from the first.
        // A view with no filter always seeks, and a long read of it is a jump over many folders.
        $slow = !$sparse && $kept['last'] !== null && ($this->monotonicClock->now() - $readAt) * 1000 > self::SLOW_READ_ON_MS;
        $kept = $read->getValue();
        if ($slow && !$kept['whole']) {
            $kept['whole'] = true;
            $this->sharedQuerySets->update($kept['id'], self::meta($kept['rows'], $kept['ends'], $kept['last'], $kept['complete'], true));
        }

        return Result::successWithArray(['kept' => $kept, 'filled' => $filled], '', LogLevel::Debug);
    }

    /**
     * The kept structure under `$key` when it still holds, or null.
     *
     * @return Kept|null
     */
    private function held(string $key): ?array
    {
        $stored = $this->sharedQuerySets->find(SharedQuerySets::STRUCTURE, [$key])[$key] ?? null;
        if ($stored === null || !SharedQuerySets::holds($stored['watched'], $this->connectionChangeProbe->changeCounts())) {
            return null;
        }
        $this->sharedQuerySets->touch($stored['id']);
        $meta = $stored['meta'];
        $last = $meta['last'] ?? null;

        return [
            'id' => $stored['id'],
            'watched' => $stored['watched'],
            'rows' => RowCast::int($meta['rows'] ?? null),
            'ends' => RowCast::int($meta['ends'] ?? null),
            'last' => is_string($last) ? $last : null,
            'complete' => ($meta['complete'] ?? false) === true,
            'whole' => ($meta['whole'] ?? false) === true,
        ];
    }

    /**
     * What a kept structure records beside its folders.
     *
     * @return array<string, mixed>
     */
    private static function meta(int $rows, int $ends, ?string $last, bool $complete, bool $whole): array
    {
        return ['rows' => $rows, 'ends' => $ends, 'last' => $last, 'complete' => $complete, 'whole' => $whole];
    }

    /**
     * Reads the groups of `$structure` until one ends at or past `$end`, or to the last, adds each
     * `$step`th of them to the kept structure in one short write, and answers the kept structure as it stands then,
     * or null when a write landed while they were read.
     *
     * @param Kept $kept
     * @return Result<Kept>|null
     */
    private function readOn(array $kept, BuiltQuery $structure, int $end, int $step): ?Result
    {
        $ends = $kept['ends'];
        $folders = $kept['rows'];
        $last = $kept['last'];
        $rows = [];
        $read = $this->sqliteStatementRunner->fetchUntil(
            $structure->sql,
            $structure->bindings,
            'folder structure',
            static function (array $row) use (&$ends, &$folders, &$last, &$rows, $end, $step): bool {
                $count = RowCast::int($row['cnt'] ?? null);
                $spellings = max(1, RowCast::int($row['spellings'] ?? null));
                $ends += $spellings + $count;
                $last = RowCast::string($row['group_label'] ?? null);
                if (++$folders % $step === 0) {
                    $rows[] = [$folders, $last, $count, $spellings, $ends];
                }

                return $ends < $end;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        if (!$this->connectionChangeProbe->stillCounted($kept['watched'])) {
            return null;
        }
        $next = [
            'id'       => $kept['id'],
            'watched'  => $kept['watched'],
            'rows'     => $folders,
            'ends'     => $ends,
            'last'     => $last,
            'whole'    => $kept['whole'],
            // The walk stops short of the window only when no group is left.
            'complete' => $ends < $end || $end === PHP_INT_MAX,
        ];
        $added = $this->sharedQuerySets->update(
            $kept['id'],
            self::meta($next['rows'], $next['ends'], $next['last'], $next['complete'], $next['whole']),
            $rows === [] ? null : fn(): bool => $this->sqliteStatementRunner->execute(
                'INSERT INTO "runtime"."cache_query_set_folders" (set_id, n, group_label, cnt, spellings, ends)'
                . " SELECT :id, json_extract(value, '$[0]'), json_extract(value, '$[1]'), json_extract(value, '$[2]'), json_extract(value, '$[3]'), json_extract(value, '$[4]') FROM json_each(:rows)",
                [':id' => [$kept['id'], SQLITE3_INTEGER], ':rows' => [Json::encodeValue($rows) ?? '[]', SQLITE3_TEXT]],
                'folder structure rows',
                LogCategory::forClass(self::class),
            )->log($this->resultHandler, __METHOD__)->isSuccess(),
        );
        if (!$added) {
            return Result::databaseFailure(NameMark::fromStars('The folders of the *Folder* view could not be kept.'))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($next, '', LogLevel::Debug);
    }

    /**
     * The groups of the kept structure `$id` that reach into the window.
     *
     * @return Result<list<array{pos: int, label: string, count: int, spellings: int}>>
     */
    private function windowOf(int $id, int $offset, int $end): Result
    {
        $read = $this->sqliteStatementRunner->fetchAll(
            'SELECT group_label, cnt, spellings, ends FROM "runtime"."cache_query_set_folders"'
            . ' WHERE set_id = :id AND n >= COALESCE((SELECT MIN(n) FROM "runtime"."cache_query_set_folders" WHERE set_id = :id AND ends > :offset), 9223372036854775807)'
            . ' AND n <= COALESCE((SELECT MIN(n) FROM "runtime"."cache_query_set_folders" WHERE set_id = :id AND ends >= :end), 9223372036854775807)'
            . ' ORDER BY n',
            [':id' => [$id, SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER], ':end' => [$end, SQLITE3_INTEGER]],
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
}
