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
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;

/**
 * Keeps the folders of a filtered Folder view by name, which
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
 * At most {@see self::KEPT} structures are kept, and the one read longest ago makes room. A view
 * with no filter is never kept here, because its structure walks the grouping index past no file
 * and answers its first folders in a few milliseconds.
 *
 * @phpstan-type Kept = array{id: int, watched: array<string, int>, rows: int, ends: int, last: string|null, complete: bool, whole: bool}
 */
class FolderStructureKeeper
{
    /** How many structures are kept, each a filtered view of one row per folder read. */
    private const int KEPT = 2;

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
     * the view has no filter or the statement reads what no count covers, or because a write landed
     * while it was read on, or another worker held it past the lock's limit, and the caller reads it
     * itself.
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
        $startedAt = $this->monotonicClock->now();
        $kept = $this->held($key);
        $filled = 0;
        if ($kept === null || (!$kept['complete'] && $kept['ends'] < $end)) {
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

        return $this->windowOf($kept['id'], $offset, $end);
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
        $read = $this->readOn($kept, $kept['last'] === null ? $first : $structure($kept['last']), $whole ? PHP_INT_MAX : $end);
        if ($read === null) {
            return null;
        }
        if ($read->isFailure()) {
            return $read;
        }
        $filled = $read->getValue()['rows'] - $kept['rows'];
        // A statement that lists what its filter finds again each time, such as the items of
        // the titles a rule on titles matches, costs as much from a folder as from the first.
        $slow = $kept['last'] !== null && ($this->monotonicClock->now() - $readAt) * 1000 > self::SLOW_READ_ON_MS;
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
     * Reads the groups of `$structure` until one ends at or past `$end`, or to the last, adds them
     * to the kept structure in one short write, and answers the kept structure as it stands then,
     * or null when a write landed while they were read.
     *
     * @param Kept $kept
     * @return Result<Kept>|null
     */
    private function readOn(array $kept, BuiltQuery $structure, int $end): ?Result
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
        if (!$this->connectionChangeProbe->stillCounted($kept['watched'])) {
            return null;
        }
        $next = [
            'id'       => $kept['id'],
            'watched'  => $kept['watched'],
            'rows'     => $kept['rows'] + count($rows),
            'ends'     => $ends,
            'last'     => $rows === [] ? $kept['last'] : $rows[array_key_last($rows)][0],
            'whole'    => $kept['whole'],
            // The walk stops short of the window only when no group is left.
            'complete' => $ends < $end || $end === PHP_INT_MAX,
        ];
        $from = $kept['rows'];
        $added = $this->sharedQuerySets->update(
            $kept['id'],
            self::meta($next['rows'], $next['ends'], $next['last'], $next['complete'], $next['whole']),
            $rows === [] ? null : fn(): bool => $this->sqliteStatementRunner->execute(
                'INSERT INTO "runtime"."cache_query_set_folders" (set_id, n, group_label, cnt, spellings, ends)'
                . " SELECT :id, :from + key + 1, json_extract(value, '$[0]'), json_extract(value, '$[1]'), json_extract(value, '$[2]'), json_extract(value, '$[3]') FROM json_each(:rows)",
                [':id' => [$kept['id'], SQLITE3_INTEGER], ':from' => [$from, SQLITE3_INTEGER], ':rows' => [Json::encodeValue($rows) ?? '[]', SQLITE3_TEXT]],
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
