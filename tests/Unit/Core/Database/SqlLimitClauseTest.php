<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqlLimitClause;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The reading of "does this SQL carry its own LIMIT" that both `fetchOne()` and
 * `FetchOneMustNotIncludeLimitRule` run on.
 *
 * A false positive here refuses a legal query, so the negative cases carry as much weight
 * as the positive ones.
 */
final class SqlLimitClauseTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function topLevelLimitProvider(): array
    {
        return [
            'trailing limit'          => ['SELECT id FROM media_files LIMIT 1'],
            'lower case'              => ['select id from media_files limit 1'],
            'with an offset'          => ['SELECT id FROM media_files LIMIT 1 OFFSET 4'],
            'after a subquery'        => ['SELECT id FROM t WHERE id IN (SELECT id FROM u LIMIT 5) LIMIT 1'],
            'newline before it'       => ["SELECT id\n  FROM media_files\n  LIMIT 1"],
            'after a line comment'    => ["SELECT id FROM t -- no limit here\n LIMIT 1"],
            'after a block comment'   => ['SELECT id FROM t /* limit */ LIMIT 1'],
            'subtraction operator' => ['SELECT 3-2 LIMIT 1'],
            'division operator' => ['SELECT 6/2 LIMIT 1'],
            'empty block comment' => ['SELECT 1 /**/LIMIT 1'],
            'empty literal beside the keyword' => ["SELECT ''LIMIT 1"],
            'escaped quote before the closing quote' => ["SELECT 'a'''LIMIT 1"],
            'escaped quote inside a finished literal' => ["SELECT 'a''b'LIMIT 1"],
            'after a string literal'  => ["SELECT id FROM t WHERE name = 'LIMIT 1' LIMIT 1"],
        ];
    }

    /** @return array<string, array{string}> */
    public static function noTopLevelLimitProvider(): array
    {
        return [
            'no limit at all'          => ['SELECT id FROM media_files WHERE deleted_at IS NULL'],
            'limit inside a subquery'  => ['SELECT (SELECT id FROM u ORDER BY id LIMIT 1) AS first FROM t'],
            'limit in a derived table' => ['SELECT 1 FROM (SELECT id FROM t LIMIT 1)'],
            'limit inside a literal'   => ["SELECT id FROM t WHERE filename = 'LIMIT 1'"],
            'escaped quote in literal' => ["SELECT id FROM t WHERE name = 'it''s LIMIT 1'"],
            'quoted identifier'        => ['SELECT "limit" FROM t'],
            'bracket identifier'       => ['SELECT [limit] FROM t'],
            'longer identifier'        => ['SELECT rate_limit FROM quotas ORDER BY rate_limit'],
            'limit only in a comment'  => ['SELECT id FROM t /* LIMIT 1 */'],
            'line comment through the end' => ['SELECT 1 -- LIMIT 1'],
            'unterminated block comment' => ['SELECT 1 /* LIMIT 1'],
            'backtick identifier' => ['SELECT `limit` FROM t'],
            'trailing minus after a quoted keyword' => ['SELECT "limit"-'],
            'trailing slash after a quoted keyword' => ['SELECT "limit"/'],
            'unterminated literal'     => ["SELECT id FROM t WHERE name = 'LIMIT 1"],
        ];
    }

    #[DataProvider('topLevelLimitProvider')]
    public function testATopLevelLimitIsFound(string $sql): void
    {
        self::assertTrue(SqlLimitClause::hasTopLevel($sql));
    }

    #[DataProvider('noTopLevelLimitProvider')]
    public function testSqlWithoutATopLevelLimitIsLeftAlone(string $sql): void
    {
        self::assertFalse(SqlLimitClause::hasTopLevel($sql));
    }

    public function testAnEmptyStatementHasNoLimit(): void
    {
        self::assertFalse(SqlLimitClause::hasTopLevel(''));
    }
}
