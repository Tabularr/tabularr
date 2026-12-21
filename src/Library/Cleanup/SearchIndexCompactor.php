<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;

/**
 * Reclaims the FTS5 general-search indexes after rows leave the canonical tables.
 *
 * Deleting from one of these indexes makes it bigger. They are external-content, so the
 * triggers in {@see GeneralSearchIndexSchema} keep them in sync by writing a `'delete'`
 * command per removed row, and FTS5 records that as a delete marker appended to a new segment
 * rather than erasing the original posting. A purge leaves the index logically empty and
 * physically larger, and the normal write path never reclaims it. `VACUUM` cannot reclaim
 * those pages either, because they hold dead index data rather than free pages.
 *
 * {@see compactAfterRemoving()} serves a purge. It merges an index with `optimize`, whose
 * cost follows the index's size, and rebuilds one with `rebuild`, whose cost follows the rows
 * left, only when the purge removed {@see REBUILD_FROM_REMOVED_SHARE} or more of its rows.
 * Measured on 2026-11-26 on a large library, PHP's SQLite 3.53.2, where `optimize` took about the same time at every share:
 *
 * | Share removed | `rebuild` against `optimize` | Index after `optimize` against `rebuild` |
 * |---|---|---|
 * | 0.1% | 12 times as long | 4% smaller |
 * | 10% | 15 times as long | 5% smaller |
 * | 50% | 7 times as long | 7% smaller |
 * | 95% | 0.84 times as long | 7% smaller |
 * | 100% | a sixteenth as long | 94 bytes against 37 |
 *
 * Both answer every search the same and pass FTS5's `integrity-check` against the table.
 *
 * {@see compact()} rebuilds every index, which also repairs any drift between an index and
 * its table, for {@see \App\Tasks\System\DatabaseOptimizeSystemTask}. That task rebuilds
 * before it vacuums, so the pages freed here are returned in the same run. A purge stops at
 * the freelist rather than locking the database with a `VACUUM`.
 */
class SearchIndexCompactor
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase                  $mainDatabase,
        SqliteRunnerFactory              $sqliteRunnerFactory,
        private readonly ResultHandler   $resultHandler,
        private readonly LoggerInterface $logger,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $this->logger,
        );
    }

    /**
     * The share of an index's rows a purge removes from which `rebuild` costs less than
     * `optimize`. The table in the class docblock measures it.
     */
    public const float REBUILD_FROM_REMOVED_SHARE = 0.95;

    /**
     * The rows of each index's content table, keyed by the index, which a purge reads before
     * it deletes so {@see compactAfterRemoving()} knows the share it removed.
     *
     * @return Result<array<string, int>>
     */
    public function rowCounts(): Result
    {
        $counts = [];
        foreach (GeneralSearchIndexSchema::contentTables() as $index => $table) {
            /* sql-identifier: the table comes from GeneralSearchIndexSchema's own literal map */
            $count = $this->sqliteStatementRunner->fetchScalarInt(
                "SELECT count(*) FROM {$table}",
                [],
                'count ' . $table,
                LogCategory::forClass(self::class),
            );
            if ($count->isFailure()) {
                return $count;
            }
            $counts[$index] = $count->getValue();
        }

        return Result::successWithArray($counts);
    }

    /**
     * Merges or rebuilds each index a purge removed rows from, and leaves the others.
     *
     * An index whose count before is unknown is merged, because `optimize` is right whatever
     * the share. The value names the command each index took, `optimize`, `rebuild`, or
     * `none`. One index failing does not skip the others.
     *
     * @param array<string, int> $countsBefore {@see rowCounts()} before the purge
     * @return Result<array<string, string>>
     */
    public function compactAfterRemoving(array $countsBefore): Result
    {
        $after = $this->rowCounts();
        $this->resultHandler->log($after, __METHOD__);
        $countsAfter = $after->isSuccess() ? $after->getValue() : [];

        $commands = [];
        $failed = [];
        foreach (GeneralSearchIndexSchema::tableNames() as $table) {
            $command = self::commandAfterRemoving($countsBefore[$table] ?? null, $countsAfter[$table] ?? null);
            $commands[$table] = $command;
            if ($command === 'none') {
                continue;
            }
            /* sql-identifier: GeneralSearchIndexSchema builds the statement from its own literal table list */
            $result = $this->sqliteStatementRunner->execute(
                $command === 'rebuild' ? GeneralSearchIndexSchema::rebuildSqlFor($table) : GeneralSearchIndexSchema::optimizeSqlFor($table),
                [],
                $command . ' ' . $table,
                LogCategory::forClass(self::class),
            );
            $this->resultHandler->log($result, __METHOD__);
            if ($result->isFailure()) {
                $failed[] = $table;
            }
        }

        if ($failed !== []) {
            return Result::databaseFailure(sprintf(
                'Could not compact %s after a purge: %s.',
                CountFormatter::withNoun(count($failed), 'search index', 'search indexes'),
                implode(', ', $failed),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($commands, 'Compacted the search indexes after a purge.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The command an index takes after a purge: none when no row left it, `rebuild` from
     * {@see REBUILD_FROM_REMOVED_SHARE} removed, else `optimize`.
     */
    public static function commandAfterRemoving(?int $before, ?int $after): string
    {
        if ($before === null || $after === null) {
            return 'optimize';
        }
        if ($after >= $before) {
            return 'none';
        }

        return ($before - $after) / $before >= self::REBUILD_FROM_REMOVED_SHARE ? 'rebuild' : 'optimize';
    }

    /**
     * Rebuilds every general-search index, reclaiming whatever a purge left behind.
     *
     * One index failing does not skip the others, because they are independent and a partial
     * reclaim beats none. The returned failure names every index that did not rebuild.
     *
     * @return Result<int> number of indexes reclaimed
     */
    public function compact(): Result
    {
        $tables = GeneralSearchIndexSchema::tableNames();

        /** @var list<string> $failed */
        $failed = [];
        $compacted = 0;

        foreach ($tables as $table) {
            /* sql-identifier: GeneralSearchIndexSchema builds the statement from its own literal table list */
            $result = $this->sqliteStatementRunner->execute(
                GeneralSearchIndexSchema::rebuildSqlFor($table),
                [],
                'rebuild ' . $table,
                LogCategory::forClass(self::class),
            );
            $this->resultHandler->log($result, __METHOD__);

            if ($result->isFailure()) {
                $failed[] = $table;
                continue;
            }

            $compacted++;
        }

        if ($failed !== []) {
            return Result::databaseFailure(sprintf(
                'Reclaimed %d of %s; failed: %s.',
                $compacted,
                CountFormatter::withNoun(count($tables), 'search index', 'search indexes'),
                implode(', ', $failed),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt(
            $compacted,
            sprintf('Reclaimed %s.', CountFormatter::withNoun($compacted, 'search index', 'search indexes')),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
