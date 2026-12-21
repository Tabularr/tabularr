<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * The read runner and the keyset page fetch the v1 queries share.
 *
 * A v1 query reads the main database and holds no state between requests, so one instance
 * serves every request of a worker.
 */
abstract class KeysetQuery
{
    protected readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * One page of rows past the order's seek, at most `$fetchLimit` of them, each with its keyset.
     *
     * @param string $select The columns, without the keyset columns this adds.
     * @param string $from The FROM clause with its joins.
     * @param list<string> $conditions Predicates joined with AND, each value bound in `$bindings`.
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @param string $groupBy A GROUP BY list, for a page of aggregated rows.
     * @param string $pageFrom The base table, with any index hint, that picks the page's ids
     *     before `$from` joins the rest. The conditions then name only that table. A join
     *     ahead of a sort widens every row the sort holds, which costs a 14,000-row collection
     *     about 30 times the sort of its ids.
     * @return Result<list<array{row: array<string, mixed>, keyset: array<string, scalar|null>}>>
     */
    protected function fetchPage(
        string $select,
        string $from,
        array $conditions,
        array $bindings,
        KeysetOrder $order,
        int $fetchLimit,
        string $context,
        string $groupBy = '',
        string $pageFrom = '',
    ): Result {
        $conditions[] = $order->seek;
        $bindings = $order->bindings + $bindings;
        $bindings[':page_limit'] = [$fetchLimit, SQLITE3_INTEGER];

        $where = implode(' AND ', $conditions);
        if ($pageFrom !== '') {
            $where = $order->idExpression . ' IN (SELECT ' . $order->idExpression
                . ' FROM ' . $pageFrom
                . ' WHERE ' . $where
                . ' ORDER BY ' . $order->orderBy()
                . ' LIMIT :page_limit)';
        }
        $sql = 'SELECT ' . $select . ', ' . $order->selectColumns()
            . ' FROM ' . $from
            . ' WHERE ' . $where
            . ($groupBy === '' ? '' : ' GROUP BY ' . $groupBy)
            . ' ORDER BY ' . $order->orderBy()
            . ' LIMIT :page_limit';
        /* sql-identifier: the select, the joins and the predicates are literals of the calling query, and KeysetOrder builds the seek and the order from the sort allowlist's expressions */
        $rows = $this->runner->fetchAll($sql, $bindings, $context, LogCategory::forClass(static::class));
        if ($rows->isFailure()) {
            return $rows;
        }

        $page = [];
        foreach ($rows->getValue() as $row) {
            $page[] = ['row' => $row, 'keyset' => $order->keyset($row)];
        }

        return Result::successWithArray($page, $context . ' read ' . CountFormatter::withNoun(count($page), 'row', 'rows') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(static::class));
    }

    /**
     * How many rows match, for a collection that offers `includeTotal`.
     *
     * @param list<string> $conditions
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<int>
     */
    protected function countWhere(string $from, array $conditions, array $bindings, string $context): Result
    {
        $sql = 'SELECT COUNT(*) FROM ' . $from . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions));

        /* sql-identifier: the joins and the predicates are literals of the calling query, with every value bound */
        return $this->runner->fetchScalarInt($sql, $bindings, $context, LogCategory::forClass(static::class));
    }
}
