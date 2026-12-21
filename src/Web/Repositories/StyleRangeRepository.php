<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\StyleRangeQueryBuilder;

/**
 * Reads the range the middle 90% of a library's values fall in, for the style builder's
 * Suggest. It is one whole-library read, about 0.2 to 1 s on a 138,000-file library with a cold cache,
 * so a person asks for it and the table never does.
 */
class StyleRangeRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                            $mainDatabase,
        LoggerInterface                         $logger,
        SqliteRunnerFactory                     $runnerFactory,
        private readonly StyleRangeQueryBuilder $queryBuilder,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * @param non-empty-list<array{source: string, field: string}> $columns
     * @return Result<array{low: float|null, high: float|null, total: int}> Null ends when the scope holds no value.
     */
    public function middleRange(MediaQueryState $state, array $columns): Result
    {
        $query = $this->queryBuilder->build($state, $columns);
        /* sql-identifier: StyleRangeQueryBuilder names only catalog columns and integer ids */
        $row = $this->runner->fetchOne($query->sql, $query->bindings, 'middleRange', LogCategory::forClass(self::class));
        if ($row->isFailure()) {
            return $row;
        }
        $value = $row->getValue() ?? [];

        return Result::successWithArray([
            'low' => RowCast::nullableFloat($value['low'] ?? null),
            'high' => RowCast::nullableFloat($value['high'] ?? null),
            'total' => RowCast::int($value['total'] ?? 0),
        ], 'Read the middle range of ' . CountFormatter::withNoun(count($columns), 'column', 'columns') . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
