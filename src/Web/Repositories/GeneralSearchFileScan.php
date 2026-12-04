<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\RowCast;
use App\Web\Query\GeneralSearchFileBranch;

/**
 * Walks the filename index for the names that hold a search's terms, and stops at its time limit.
 *
 * SQLite runs a statement to its end, so the walk is a run of short ones, a slice of names
 * each, and the clock is read between them. A slice grows while slices are fast and shrinks
 * after a slow one, as on a disk a scan keeps busy. A slice starts after the last name of the one before. The slices read one
 * snapshot, so a file a writer renames meanwhile is read once, under its name of before.
 */
class GeneralSearchFileScan
{
    private readonly SqliteStatementRunner $statementRunner;

    private readonly SqliteConnection $db;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
    ) {
        $this->db = $mainDatabase->getDb();
        $this->statementRunner = $runnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * The first $limit files in name order, and whether the walk read every name it had to.
     * Reaching $limit counts as complete, because the list says so itself.
     *
     * @param non-empty-list<string> $terms
     * @param list<int> $except files to leave out, which the list shows already
     * @return Result<array{ids: list<int>, complete: bool}>
     */
    public function find(array $terms, int $limit, array $except): Result
    {
        // A connection already in a transaction reads that one's snapshot.
        $snapshot = $this->db->exec('BEGIN');
        try {
            return $this->walk($terms, $limit, $except);
        } finally {
            if ($snapshot) {
                $this->db->exec('COMMIT');
            }
        }
    }

    /**
     * @param non-empty-list<string> $terms
     * @param list<int> $except
     * @return Result<array{ids: list<int>, complete: bool}>
     */
    private function walk(array $terms, int $limit, array $except): Result
    {
        $startedAt = $this->monotonicClock->now();
        $deadline = $startedAt + SettingsRegistry::GENERAL_SEARCH_FILE_SECONDS;
        $rows = SettingsRegistry::GENERAL_SEARCH_FILE_FIRST_SLICE_ROWS;
        $ids = [];
        $after = null;
        do {
            $end = $this->sliceEnd($after, $rows);
            if ($end->isFailure()) {
                return Result::databaseFailure($end->getMessage());
            }
            $upTo = $end->getValue()['end'];
            $matches = $this->matches($terms, $after, $upTo, $limit - count($ids), $except);
            if ($matches->isFailure()) {
                return Result::databaseFailure($matches->getMessage());
            }
            $ids = [...$ids, ...$matches->getValue()];
            $complete = $upTo === null || count($ids) >= $limit;
            $after = $upTo;
            $now = $this->monotonicClock->now();
            $rows = $now - $startedAt > SettingsRegistry::GENERAL_SEARCH_FILE_SLOW_SLICE_SECONDS
                ? max(SettingsRegistry::GENERAL_SEARCH_FILE_FEWEST_SLICE_ROWS, intdiv($rows, 4))
                : min(SettingsRegistry::GENERAL_SEARCH_FILE_SLICE_ROWS, $rows * 4);
            $startedAt = $now;
        } while (!$complete && $now < $deadline);

        return Result::successWithArray(
            ['ids' => $ids, 'complete' => $complete],
            $complete ? 'Filenames searched.' : 'The search of the filenames stopped at its time limit.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The last name of the slice after $after, or null when the slice reaches the index's end.
     *
     * @param array{name: string, id: int}|null $after
     * @return Result<array{end: array{name: string, id: int}|null}>
     */
    private function sliceEnd(?array $after, int $rows): Result
    {
        $range = self::range($after, null, new SqlPlaceholderAllocator());
        $fetch = $this->statementRunner->fetchAll(
            'SELECT mf.filename AS name, mf.id AS id FROM media_files mf INDEXED BY ' . GeneralSearchFileBranch::INDEX
                . ' WHERE mf.deleted_at IS NULL' . $range->sql
                . ' ORDER BY ' . GeneralSearchFileBranch::NAME_ORDER
                . ' LIMIT 1 OFFSET ' . ($rows - 1),
            $range->bindings,
            'sliceEnd',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return Result::databaseFailure($fetch->getMessage());
        }
        $last = $fetch->getValue()[0] ?? null;

        return Result::successWithArray(
            ['end' => $last === null ? null : [
                'name' => RowCast::string($last['name'] ?? null),
                'id' => RowCast::int($last['id'] ?? null),
            ]],
            'Slice measured.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param non-empty-list<string> $terms
     * @param array{name: string, id: int}|null $after
     * @param array{name: string, id: int}|null $upTo
     * @param list<int> $except
     * @return Result<list<int>>
     */
    private function matches(array $terms, ?array $after, ?array $upTo, int $limit, array $except): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $where = GeneralSearchFileBranch::conditions($terms, $allocator);
        $range = self::range($after, $upTo, $allocator);
        $left = $except === []
            ? SqlFragment::raw('')
            : SqlFragment::merge('', SqlFragment::raw(' AND NOT '), SqlFragment::inList('mf.id', $except, $allocator));
        $fetch = $this->statementRunner->fetchColumnList(
            'SELECT mf.id FROM media_files mf INDEXED BY ' . GeneralSearchFileBranch::INDEX
                . ' WHERE ' . $where->sql . $range->sql . $left->sql
                . ' ORDER BY ' . GeneralSearchFileBranch::NAME_ORDER . ' LIMIT ' . $limit,
            array_merge($where->bindings, $range->bindings, $left->bindings),
            'matches',
            LogCategory::forClass(self::class),
        );
        if ($fetch->isFailure()) {
            return Result::databaseFailure($fetch->getMessage());
        }

        return Result::successWithArray(
            array_values(array_map(RowCast::int(...), $fetch->getValue())),
            'Slice read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The names after $after and up to and including $upTo, in the index's order, which sorts
     * the files of one name by id downward.
     *
     * @param array{name: string, id: int}|null $after
     * @param array{name: string, id: int}|null $upTo
     */
    private static function range(?array $after, ?array $upTo, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $parts = [];
        $bindings = [];
        foreach ([[$after, '>', '<'], [$upTo, '<', '>=']] as [$edge, $past, $idSide]) {
            if ($edge === null) {
                continue;
            }
            $nameName = $allocator->next();
            $idName = $allocator->next();
            $parts[] = " AND mf.filename COLLATE NOCASE {$past}= {$nameName}"
                . " AND (mf.filename COLLATE NOCASE {$past} {$nameName} OR mf.id {$idSide} {$idName})";
            $bindings[$nameName] = [$edge['name'], SQLITE3_TEXT];
            $bindings[$idName] = [$edge['id'], SQLITE3_INTEGER];
        }

        return new SqlFragment(implode('', $parts), $bindings);
    }
}
