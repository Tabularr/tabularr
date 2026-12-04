<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqlPlaceholderAllocator;
use PHPUnit\Framework\TestCase;

final class SqlFragmentTest extends TestCase
{
    public function testRawFragmentHasNoBindings(): void
    {
        $fragment = SqlFragment::raw('mf.id = mf.id');

        self::assertSame('mf.id = mf.id', $fragment->sql);
        self::assertSame([], $fragment->bindings);
    }

    public function testMergeJoinsSqlWithGlue(): void
    {
        $merged = SqlFragment::merge(
            ' AND ',
            new SqlFragment('t.a = :v1', [':v1' => [1, SQLITE3_INTEGER]]),
            new SqlFragment('t.b = :v2', [':v2' => ['x', SQLITE3_TEXT]]),
        );

        self::assertSame('t.a = :v1 AND t.b = :v2', $merged->sql);
    }

    public function testMergeUnionsBindingsFromEveryPart(): void
    {
        $merged = SqlFragment::merge(
            ' OR ',
            new SqlFragment('t.a = :v1', [':v1' => [1, SQLITE3_INTEGER]]),
            SqlFragment::raw('t.always'),
            new SqlFragment('t.b = :v2', [':v2' => ['x', SQLITE3_TEXT]]),
        );

        self::assertSame(
            [
                ':v1' => [1, SQLITE3_INTEGER],
                ':v2' => ['x', SQLITE3_TEXT],
            ],
            $merged->bindings,
        );
    }

    public function testMergeWithNoPartsYieldsEmptyFragment(): void
    {
        $merged = SqlFragment::merge(' AND ');

        self::assertSame('', $merged->sql);
        self::assertSame([], $merged->bindings);
    }

    public function testAllocatorProducesUniqueSequentialNames(): void
    {
        $allocator = new SqlPlaceholderAllocator();

        $names = [$allocator->next(), $allocator->next(), $allocator->next()];

        self::assertSame([':v1', ':v2', ':v3'], $names);
        self::assertCount(3, array_unique($names));
    }

    public function testSeparateAllocatorsAreIndependentPerBuild(): void
    {
        // A fresh allocator per public build* call restarts numbering, so two
        // concurrent builds never share (or collide on) placeholder names.
        $first = new SqlPlaceholderAllocator();
        $second = new SqlPlaceholderAllocator();

        self::assertSame(':v1', $first->next());
        self::assertSame(':v1', $second->next());
        self::assertSame(':v2', $first->next());
    }

    /**
     * A float binds as text on the `Pdo\Sqlite` engine, and an expression with no affinity
     * compares that text with a number as unequal. The cast keeps a float list matching.
     */
    public function testAFloatInAnInListMatchesAnExpressionWithoutAffinity(): void
    {
        $fragment = SqlFragment::inList('(t.v * 1)', [1.5, 'x', 3], new SqlPlaceholderAllocator());
        self::assertSame('(t.v * 1) IN (CAST(:v1 AS REAL), :v2, :v3)', $fragment->sql);

        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v REAL)');
        $db->exec('INSERT INTO t (v) VALUES (1.5), (2.5), (3.0)');
        $statement = $db->prepare('SELECT id FROM t WHERE ' . $fragment->sql . ' ORDER BY id');
        self::assertNotFalse($statement, $db->lastErrorMsg());
        foreach ($fragment->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result, $db->lastErrorMsg());
        $rows = $result->fetchAll(SQLITE3_NUM);
        $db->close();

        self::assertSame([[1], [3]], $rows);
    }

    public function testPlaceholdersBindEachValueByItsTypeUnderOneAllocator(): void
    {
        $allocator = new SqlPlaceholderAllocator();
        $first = SqlFragment::placeholders([4, 'a'], $allocator);
        $second = SqlFragment::placeholders([2.5], $allocator);

        self::assertSame(':v1, :v2', $first->sql);
        self::assertSame([':v1' => [4, SQLITE3_INTEGER], ':v2' => ['a', SQLITE3_TEXT]], $first->bindings);
        self::assertSame('CAST(:v3 AS REAL)', $second->sql);
        self::assertSame([':v3' => [2.5, SQLITE3_FLOAT]], $second->bindings);
    }

    public function testPositionalIsARunOfQuestionMarksWithNoBindings(): void
    {
        $run = SqlFragment::positional(3);

        self::assertSame('?, ?, ?', $run->sql);
        self::assertSame([], $run->bindings);
    }

    public function testPlaceholdersBindEveryValueAsAGivenType(): void
    {
        $run = SqlFragment::placeholders(['7', 8], new SqlPlaceholderAllocator(), SQLITE3_INTEGER);

        self::assertSame(':v1, :v2', $run->sql);
        self::assertSame([':v1' => ['7', SQLITE3_INTEGER], ':v2' => [8, SQLITE3_INTEGER]], $run->bindings);
    }
}
