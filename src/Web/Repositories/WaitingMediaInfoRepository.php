<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainConnection;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Web\Query\WaitingMediaInfo;

/**
 * Reads which files wait for a Media Table field whose value Tabularr is working out again, as
 * {@see WaitingMediaInfo} says, for the line a filter shows and for the cells of a page. Each read asks
 * first whether any file waits, which an index answers at once, so a page costs nothing more while
 * none does.
 */
class WaitingMediaInfoRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainConnection $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * How many live files wait for any of `$keys`, each `<group>.<field>`, 0 when none does.
     *
     * @param list<string> $keys
     * @return Result<int>
     */
    public function countWaiting(array $keys): Result
    {
        $any = $this->anyWaits($keys);
        if ($any->isFailure() || $any->getValue() !== true) {
            return $any->isFailure() ? $any : Result::successWithInt(0);
        }
        $count = WaitingMediaInfo::countSql($keys) ?? 'SELECT 0';
        $counted = $this->runner->fetchOne(
            /* sql-identifier: WaitingMediaInfo::countSql() builds the statement from its own constants and integer versions */
            $count . ' AS waiting',
            [],
            'countWaiting',
            LogCategory::forClass(self::class),
        );
        if ($counted->isFailure()) {
            return $counted;
        }

        return Result::successWithInt(RowCast::int($counted->getValue()['waiting'] ?? null));
    }

    /**
     * Whether any file waits for any of `$keys`, which two indexes answer at once, where a count of
     * the files that wait reads each of them.
     *
     * @param list<string> $keys
     * @return Result<bool>
     */
    public function anyWaits(array $keys): Result
    {
        $any = WaitingMediaInfo::anyWaitsSql($keys);
        if ($any === null) {
            return Result::successWithBool(false);
        }
        $asked = $this->runner->fetchOne(
            /* sql-identifier: WaitingMediaInfo::anyWaitsSql() builds the test from its own constants and integer versions */
            'SELECT ' . $any . ' AS any_waits',
            [],
            'anyWaiting',
            LogCategory::forClass(self::class),
        );
        if ($asked->isFailure()) {
            return $asked;
        }

        return Result::successWithBool(RowCast::int($asked->getValue()['any_waits'] ?? null) === 1);
    }

    /**
     * The keys of `$keys` each file of `$mediaFileIds` waits for, by file, holding only the files that
     * wait for one.
     *
     * @param list<int> $mediaFileIds
     * @param list<string> $keys
     * @return Result<array<int, list<string>>>
     */
    public function waitingFields(array $mediaFileIds, array $keys): Result
    {
        $waiting = [];
        foreach ($keys as $key) {
            if (WaitingMediaInfo::anyRowWaitsSql('_wait', [$key]) !== null) {
                $waiting[] = $key;
            }
        }
        $ids = array_values(array_unique(array_filter($mediaFileIds, static fn(int $id): bool => $id > 0)));
        if ($waiting === [] || $ids === []) {
            return Result::successWithArray([]);
        }
        $any = $this->anyWaits($waiting);
        if ($any->isFailure() || $any->getValue() !== true) {
            return $any->isFailure() ? $any : Result::successWithArray([]);
        }
        $columns = [];
        foreach ($waiting as $index => $key) {
            $columns[] = WaitingMediaInfo::anyRowWaitsSql('_wait', [$key]) . ' AS w' . $index;
        }
        $inPage = SqlFragment::placeholders($ids, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        $rows = $this->runner->fetchAll(
            /* sql-identifier: WaitingMediaInfo::anyRowWaitsSql() builds each test from its own constants and integer versions */
            'SELECT /* bulk-read-allow: one row for each file of a page, by its id */ _wait.media_file_id, ' . implode(', ', $columns) . ' FROM mediainfo_general_tracks _wait
              WHERE _wait.media_file_id IN (' . $inPage->sql . ')',
            $inPage->bindings,
            'waitingFields',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $byFile = [];
        foreach ($rows->getValue() as $row) {
            foreach ($waiting as $index => $key) {
                if (RowCast::int($row['w' . $index] ?? null) === 1) {
                    $byFile[RowCast::int($row['media_file_id'] ?? null)][] = $key;
                }
            }
        }

        return Result::successWithArray($byFile);
    }
}
