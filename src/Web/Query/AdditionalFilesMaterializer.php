<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;

/**
 * Materializes a filter's matches once for requests that show additional files, and keeps them
 * for every web worker's later requests. Counts, pages and folder queries share the membership.
 *
 * The matches are read into TEMP tables of this worker's connection and, when every table and
 * column their statements read is counted by `app_table_changes`, or is a filter set kept on such
 * counts, stored in runtime.db for every worker, see {@see SharedQuerySets}. A later request of
 * either worker for the same filter reads them through the TEMP views
 * `tbr_additional_files_groups_s<id>` and `tbr_additional_files_items_s<id>` while none of those
 * counts moved, so a scan's or a task's commit to any other table keeps them. When two workers need
 * one set at once, one builds it and the other waits for it, or reads the membership inline once
 * the wait passes the lock's limit. At most {@see SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS}
 * sets are kept, and the one read longest ago makes room. A set whose statements read what no count
 * covers serves its request alone. See docs/FILTERS.md "Kept match sets".
 *
 * @phpstan-type KeptMatchSet = array{groups: string, items: string|null, untitled: bool, groups_count: int, matches: int}
 */
class AdditionalFilesMaterializer
{
    /** Table-name prefix shared by every kept set's tables and views. */
    public const string TABLE_PREFIX = 'tbr_additional_files_';

    private readonly SqliteStatementRunner $sqliteStatementRunner;

    /** @var KeptMatchSet|null The set the open request reads. */
    private ?array $requestSet = null;

    /** @var list<string> The TEMP tables of the open request's set when it is not stored, which closeRequest() drops. */
    private array $requestTables = [];

    private bool $requestOpen = false;

    /** Numbers the TEMP tables this worker fills. */
    private int $fills = 0;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MediaTableQueryBuilder $mediaTableQueryBuilder,
        private readonly ConnectionChangeProbe $connectionChangeProbe,
        private readonly SharedQuerySets $sharedQuerySets,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /** Starts a request. A fetch calls it before its other work. */
    public function openRequest(): void
    {
        $this->requestOpen = true;
        $this->requestSet = null;
    }

    /**
     * The copy of `$state` the request's statements run in, which tests membership in a stored
     * set or in one this call filled, or null when Additional files does not apply. The caller
     * calls {@see self::closeRequest()} once its fetching is done.
     */
    public function materializeForRequest(MediaQueryState $state): ?MediaQueryState
    {
        if (!$state->additionalFilesApplies()) {
            return null;
        }
        if (!$this->requestOpen) {
            $this->openRequest();
        }

        $startedAt = $this->monotonicClock->now();
        $match = $state->filterMatchState();
        $matchSet = $this->mediaTableQueryBuilder->buildFilterMatchSetQuery($match);
        $key = self::setKey($state->additionalFiles, $match, $matchSet);

        $how = 'reused the kept';
        $set = $this->held($key);
        if ($set === null) {
            $how = 'filled';
            $set = $this->sharedQuerySets->alone(
                SharedQuerySets::MATCHES,
                $key,
                function () use ($key, $state, $matchSet, &$how): ?array {
                    $again = $this->held($key, false);
                    if ($again !== null) {
                        $how = 'reused, after waiting for another worker, the kept';

                        return $again;
                    }

                    return $this->build($key, $state->additionalFiles, $matchSet);
                },
                static fn(): bool => false,
            );
        }
        if (!is_array($set)) {
            $this->logger->debug($set === false
                ? 'Additional files: another worker is filling these matches, so the request tests the inline membership.'
                : 'Additional files tables failed, so the request tests the inline membership.', LogCategory::forClass(self::class));

            return self::inlineState($state);
        }
        $this->requestSet = $set;

        $this->logger->debug(sprintf(
            'Additional files %s: %s %s folder and title groups in %.1fms.',
            $state->additionalFiles->value,
            $how,
            CountFormatter::format($set['groups_count']),
            ($this->monotonicClock->now() - $startedAt) * 1000,
        ), LogCategory::forClass(self::class));

        return $state->withFilterMembership(new FilterMembership($state->additionalFiles, $set['groups'], $set['items'], $set['untitled']), $match);
    }

    /**
     * The state a statement that runs without these tables uses: `$state` itself when Filter
     * context does not apply, and otherwise a copy that compiles the membership inline. Select
     * all, the copied paths, the selection count and a Shift range use it.
     */
    public static function inlineState(MediaQueryState $state): MediaQueryState
    {
        if (!$state->additionalFilesApplies()) {
            return $state;
        }

        return $state->withFilterMembership(new FilterMembership($state->additionalFiles), $state->filterMatchState());
    }

    /** The number of matches in the open request's set, or null when it reads none. */
    public function totalMatches(): ?int
    {
        return $this->requestSet['matches'] ?? null;
    }

    /**
     * The number of matches in each of `$directories`, keyed by the directory as given. A
     * folder with none is absent.
     *
     * @param list<string> $directories
     * @return array<string, int>
     */
    public function matchCountsByDirectory(array $directories): array
    {
        $groups = $this->requestSet['groups'] ?? null;
        if ($directories === [] || $groups === null) {
            return [];
        }

        $in = SqlFragment::placeholders(array_values(array_unique($directories)), new SqlPlaceholderAllocator(), SQLITE3_TEXT);
        $result = $this->sqliteStatementRunner
            ->fetchAll(
                'SELECT directory, SUM(match_count) AS match_count FROM ' . SqlIdentifier::quote('temp.' . $groups)
                . ' WHERE directory IN (' . $in->sql . ') GROUP BY directory',
                $in->bindings,
                'additional files folder totals',
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }

        $counts = [];
        foreach ($result->getValue() as $row) {
            $counts[RowCast::string($row['directory'] ?? '')] = RowCast::int($row['match_count'] ?? 0);
        }

        return $counts;
    }

    /**
     * Ends the request, and drops the TEMP tables of its set when it was not stored. It does
     * nothing without an open request.
     */
    public function closeRequest(): void
    {
        if (!$this->requestOpen) {
            return;
        }
        $this->requestOpen = false;
        $this->requestSet = null;
        foreach ($this->requestTables as $name) {
            $this->dropTable($name);
        }
        $this->requestTables = [];
    }

    /**
     * Drops every Additional Files TEMP table and view on this connection. The sets stored in
     * runtime.db stay, and the next request reads them through new views.
     */
    public function dropKeptSets(): void
    {
        $rows = $this->sqliteStatementRunner->fetchAll(
            "SELECT name, type FROM temp.sqlite_master WHERE type IN ('table', 'view') AND name GLOB :pattern",
            [':pattern' => [self::TABLE_PREFIX . '*', SQLITE3_TEXT]],
            'additional files tables',
            LogCategory::forClass(self::class),
        )->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $row) {
            $name = RowCast::string($row['name'] ?? '');
            if (RowCast::string($row['type'] ?? '') === 'view') {
                $this->connectionChangeProbe->forgetTempSet($name);
                $this->sharedQuerySets->dropView($name);
            } else {
                $this->dropTable($name);
            }
        }
        $this->requestTables = [];
        $this->requestSet = null;
    }

    /**
     * The stored set of `$key`, read through this connection's views, when it still holds. A set
     * that no longer holds is logged as dropped when `$note` says so, once a request.
     *
     * @return KeptMatchSet|null
     */
    private function held(string $key, bool $note = true): ?array
    {
        $stored = $this->sharedQuerySets->find(SharedQuerySets::MATCHES, [$key])[$key] ?? null;
        if ($stored === null) {
            return null;
        }
        if (!SharedQuerySets::holds($stored['watched'], $this->connectionChangeProbe->changeCounts())) {
            if (!$note) {
                return null;
            }
            $this->logger->debug('Additional files dropped 1 of 1 kept match sets, because the database changed.', LogCategory::forClass(self::class));

            return null;
        }
        $id = $stored['id'];
        $groups = self::TABLE_PREFIX . 'groups_s' . $id;
        $items = ($stored['meta']['items'] ?? false) === true ? self::TABLE_PREFIX . 'items_s' . $id : null;
        if (!$this->sharedQuerySets->view($groups, 'SELECT directory, media_title_id, match_count FROM "runtime"."cache_query_set_groups" WHERE set_id = ' . $id)
            || ($items !== null && !$this->sharedQuerySets->view($items, 'SELECT id FROM "runtime"."cache_query_set_keys" WHERE set_id = ' . $id, [$groups]))
        ) {
            return null;
        }
        $this->connectionChangeProbe->keepTempSet($groups, $stored['watched']);
        if ($items !== null) {
            $this->connectionChangeProbe->keepTempSet($items, $stored['watched']);
        }
        $this->sharedQuerySets->touch($id);

        return [
            'groups' => $groups,
            'items' => $items,
            'untitled' => ($stored['meta']['untitled'] ?? false) === true,
            'groups_count' => RowCast::int($stored['meta']['groups_count'] ?? null),
            'matches' => RowCast::int($stored['meta']['matches'] ?? null),
        ];
    }

    /**
     * Fills TEMP tables for `$mode` from `$matchSet`, and stores them for every worker when a count
     * covers what they read, or keeps them for this request alone. Returns null when a statement
     * failed, after dropping what it created.
     *
     * @return KeptMatchSet|null
     */
    private function build(string $key, AdditionalFiles $mode, BuiltQuery $matchSet): ?array
    {
        $n = ++$this->fills;
        $groupsName = self::TABLE_PREFIX . 'groups_t' . $n;
        $itemsName = self::TABLE_PREFIX . 'items_t' . $n;
        $before = $this->connectionChangeProbe->countsBefore();
        $groups = SqlIdentifier::quote($groupsName)->quoted;
        $statements = [
            ['CREATE TEMP TABLE ' . $groups . ' (directory TEXT NOT NULL, media_title_id INTEGER, match_count INTEGER NOT NULL)', []],
            ['INSERT INTO ' . $groups . ' (directory, media_title_id, match_count) ' . $matchSet->sql, $matchSet->bindings],
            ['CREATE INDEX ' . SqlIdentifier::quote('idx_' . $groupsName)->quoted . ' ON ' . $groups . ' (directory, media_title_id)', []],
        ];
        $reads = [$matchSet->sql];
        $whole = $mode === AdditionalFiles::WholeTitle;
        if ($whole) {
            $items = SqlIdentifier::quote($itemsName)->quoted;
            $itemsSql = 'SELECT mi.id FROM'
                . ' (SELECT DISTINCT media_title_id FROM ' . $groups . ' WHERE media_title_id IS NOT NULL) matched'
                . ' CROSS JOIN media_items mi ON mi.media_title_id = matched.media_title_id';
            $statements[] = ['CREATE TEMP TABLE ' . $items . ' (id INTEGER PRIMARY KEY)', []];
            $statements[] = ['INSERT INTO ' . $items . ' (id) ' . $itemsSql, []];
            $reads[] = $itemsSql;
        }
        if (!$this->run($statements)) {
            $this->dropTable($groupsName);
            $this->dropTable($itemsName);
            return null;
        }
        // The match set is read again under the authorizer only, never run, so its bindings do not matter.
        $watched = $this->connectionChangeProbe->watchedSince($before, $reads, [$groupsName]);

        $totals = $this->sqliteStatementRunner
            ->fetchOne(
                'SELECT COUNT(*) AS groups_count, COALESCE(SUM(match_count), 0) AS matches, COUNT(*) - COUNT(media_title_id) AS untitled FROM '
                . SqlIdentifier::quote($groupsName),
                [],
                'additional files totals',
                LogCategory::forClass(self::class),
            )
            ->log($this->resultHandler, __METHOD__);
        $row = $totals->isSuccess() ? $totals->getValue() : null;
        if ($row === null) {
            $this->dropTable($groupsName);
            $this->dropTable($itemsName);
            return null;
        }
        $meta = [
            'items' => $whole,
            'untitled' => RowCast::int($row['untitled'] ?? null) > 0,
            'groups_count' => RowCast::int($row['groups_count'] ?? null),
            'matches' => RowCast::int($row['matches'] ?? null),
        ];
        $id = $watched === null ? null : $this->sharedQuerySets->store(
            SharedQuerySets::MATCHES,
            $key,
            $watched,
            $meta,
            fn(int $id): bool => $this->run(array_merge(
                [['INSERT INTO "runtime"."cache_query_set_groups" (set_id, directory, media_title_id, match_count) SELECT :id, directory, media_title_id, match_count FROM temp.' . $groups, [':id' => [$id, SQLITE3_INTEGER]]]],
                $whole ? [['INSERT INTO "runtime"."cache_query_set_keys" (set_id, id) SELECT :id, id FROM temp.' . SqlIdentifier::quote($itemsName)->quoted, [':id' => [$id, SQLITE3_INTEGER]]]] : [],
            )),
            SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS,
        );
        if ($id !== null) {
            $this->dropTable($groupsName);
            $this->dropTable($itemsName);

            return $this->held($key);
        }
        // No count covers what the set read, or it could not be stored, so it serves this request alone.
        $this->connectionChangeProbe->keepTempSet($groupsName, $watched);
        $this->requestTables[] = $groupsName;
        if ($whole) {
            $this->connectionChangeProbe->keepTempSet($itemsName, $watched);
            $this->requestTables[] = $itemsName;
        }

        return [
            'groups' => $groupsName,
            'items' => $whole ? $itemsName : null,
            'untitled' => $meta['untitled'],
            'groups_count' => $meta['groups_count'],
            'matches' => $meta['matches'],
        ];
    }

    /** @param list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> $statements */
    private function run(array $statements): bool
    {
        foreach ($statements as [$sql, $bindings]) {
            /* sql-identifier: the table names are constants quoted through SqlIdentifier and the match set is a bound statement */
            $result = $this->sqliteStatementRunner
                ->execute($sql, $bindings, 'additional files', LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return false;
            }
        }

        return true;
    }

    private function dropTable(string $name): void
    {
        $this->connectionChangeProbe->forgetTempSet($name);
        $this->sqliteStatementRunner
            ->execute('DROP TABLE IF EXISTS ' . SqlIdentifier::quote('temp.' . $name), [], 'drop ' . $name, LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * The key a kept set answers. The statement carries what the rules compile to now, such as
     * a relative date, and the match state names the rules a filter set it reads holds.
     */
    private static function setKey(AdditionalFiles $mode, MediaQueryState $match, BuiltQuery $matchSet): string
    {
        $values = [$mode->value, $match->cacheKey(), $matchSet->sql, $matchSet->bindings];

        return hash('sha256', Json::encodeValue($values) ?? serialize($values));
    }
}
