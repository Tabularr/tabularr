<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use App\Config\SettingsRegistry;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\BulkReadMustBeBoundedRule;

/**
 * @extends RuleTestCase<BulkReadMustBeBoundedRule>
 */
final class BulkReadMustBeBoundedRuleTest extends RuleTestCase
{
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../PHPStan/bulk-read-must-be-bounded.neon'];
    }

    protected function getRule(): Rule
    {
        return new BulkReadMustBeBoundedRule(
            runnerClass: 'App\\Core\\Database\\SqliteStatementRunner',
            methods: ['fetchAll', 'fetchColumnList'],
        );
    }

    /**
     * The two shapes that shipped, plus the near-misses that make the rule worth
     * having, against the shapes it must stay quiet about.
     */
    public function testFlagsUnboundedLibrarySizedReadsAndAllowsBoundedOnes(): void
    {
        $message = static fn(string $method, string $table): string => \sprintf(
            '%s() materializes every row of a query over %s (~%s rows on a real library), and '
            . 'nothing in the statement bounds how many come back — no top-level LIMIT, no `=` '
            . 'or IN on a row-identifying column, and the projection is not a bare aggregate. '
            . 'This is the shape that exhausted the 256 MB web-tier limit twice (the folder-growth '
            . 'read at 264 MB, the folder expansion at 402 MB); note that binding the parameters '
            . 'does not help, since a bound path range is how one folder becomes a third of the '
            . 'library. Stream it with fetchUntil() and keep only what you need, add a LIMIT, or — '
            . 'if the read really is bounded — mark the statement with %s and say what bounds it.',
            $method,
            $table,
            \number_format(SettingsRegistry::LIBRARY_SCALED_TABLES[$table] ?? 0),
            BulkReadMustBeBoundedRule::ALLOW_MARKER,
        );

        $boundList = static fn(string $column): string => \sprintf(
            'SqlBoundList::in() is the bound of the reads it sits in, so its column has to be a '
            . 'row-identifying column, one of SettingsRegistry::ROW_IDENTIFYING_COLUMNS, and %s is '
            . 'not one. Pass a column whose one value names a few rows, or build the test with '
            . 'SqlFragment::inList() and bound the read another way.',
            $column,
        );

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/bulk-read-must-be-bounded.php'],
            [
                // The folder-growth read. The scope is concatenated in, so there is no
                // constant string to read.
                [$message('fetchAll', 'media_files'), 35],
                // The folder expansion, with the scope concatenated in the same way.
                [$message('fetchAll', 'media_files'), 48],
                // A constant path range.
                [$message('fetchAll', 'media_files'), 58],
                // The scope predicate's `OR file_path = :eq` must not launder the range.
                [$message('fetchAll', 'media_files'), 72],
                // A LIMIT inside a subquery bounds the subquery, not the result.
                [$message('fetchAll', 'media_files'), 84],
                // fetchColumnList materializes too.
                [$message('fetchColumnList', 'media_files'), 96],
                // GROUP BY on a per-row column is one group per row.
                [$message('fetchAll', 'media_files'), 106],
                // A join's key compared with another table's column pins nothing.
                [$message('fetchAll', 'media_files'), 210],
                // An IN over a subquery nothing bounds is as big as its table.
                [$message('fetchAll', 'media_files'), 220],
                // An untyped fragment in a hole is no bound, so the join beside it pins nothing.
                [$message('fetchAll', 'media_files'), 263],
                // A run of placeholders in a string is no bound either.
                [$message('fetchAll', 'media_files'), 273],
                // A bound list on library_id selects a whole library.
                [$boundList('mf.library_id'), 303],
                // SQL built in a variable is read, and its scope bounds nothing.
                [$message('fetchAll', 'media_files'), 319],
                // A LIMIT added on one branch does not bound the other.
                [$message('fetchAll', 'media_files'), 337],
                // A run of bound values in the IN list of library_id pins nothing.
                [$message('fetchAll', 'media_files'), 353],
            ],
        );
    }
}
