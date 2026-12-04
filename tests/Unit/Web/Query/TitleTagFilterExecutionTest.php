<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Web\Query\FilterConditionBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Executes every title-tag set operator against the production schema. */
final class TitleTagFilterExecutionTest extends TestCase
{
    private SqliteConnection $db;
    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema(
            $mainDatabase,
            new SchemaDdlOperations($mainDatabase, $logger),
        ))->create();
        $this->runner = new SqliteStatementRunner($this->db, $logger);

        $now = '2026-07-29 00:00:00';
        for ($titleId = 1; $titleId <= 3; $titleId++) {
            self::assertTrue($this->db->exec(
                "INSERT INTO media_titles
                    (id, title, title_path, kind, created_at, updated_at)
                 VALUES
                    ({$titleId}, 'Title {$titleId}', '/media/title-{$titleId}', 'movie', '{$now}', '{$now}')",
            ));
        }
        self::assertTrue($this->db->exec(
            "INSERT INTO tags
                (id, tag_key, label, label_normalized, created_at, updated_at)
             VALUES
                (10, 'anime', 'Anime', 'anime', '{$now}', '{$now}'),
                (20, 'priority', 'Priority', 'priority', '{$now}', '{$now}')",
        ));
        self::assertTrue($this->db->exec(
            "INSERT INTO media_title_tags
                (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
             VALUES
                (1, 10, 'manual', 'manual', '{$now}', '{$now}'),
                (1, 10, 'rule', 'rule-1', '{$now}', '{$now}'),
                (1, 20, 'manual', 'manual', '{$now}', '{$now}'),
                (2, 10, 'manual', 'manual', '{$now}', '{$now}')",
        ));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, list<int>, list<string>, list<int>}> */
    public static function operatorProvider(): iterable
    {
        yield 'any' => ['has_any', [10], [], [1, 2]];
        yield 'all' => ['has_all', [10, 20], [], [1]];
        yield 'none' => ['has_none', [20], [], [2, 3]];
        yield 'exactly' => ['has_exactly', [10], [], [2]];
        yield 'untagged' => ['is_untagged', [], [], [3]];
        yield 'tagged' => ['is_tagged', [], [], [1, 2]];
        yield 'unknown positive' => ['has_any', [], ['missing'], []];
        yield 'unknown all' => ['has_all', [10], ['missing'], []];
        yield 'unknown negative is safe' => ['has_none', [], ['missing'], [1, 2, 3]];
    }

    /**
     * @param list<int> $tagIds
     * @param list<string> $unresolved
     * @param list<int> $expectedTitleIds
     */
    #[DataProvider('operatorProvider')]
    public function testSetOperatorSemantics(
        string $operator,
        array $tagIds,
        array $unresolved,
        array $expectedTitleIds,
    ): void {
        $condition = (new FilterConditionBuilder())->buildFilterConditions([[
            'source' => 'title',
            'field' => 'title_tags',
            'operator' => $operator,
            'values' => [],
            'resolved_lookup' => [
                'tag_ids' => $tagIds,
                'unresolved' => $unresolved,
            ],
        ]], new SqlPlaceholderAllocator());

        self::assertCount(1, $condition);
        $result = $this->runner->fetchAll(
            'SELECT mt.id FROM media_titles mt WHERE ' . $condition[0]->sql . ' ORDER BY mt.id',
            $condition[0]->bindings,
            'execute operator',
            'TitleTagFilterExecutionTest',
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            $expectedTitleIds,
            array_map(
                static fn(array $row): int => RowCast::int($row['id'] ?? null),
                $result->getValue(),
            ),
        );
    }

    /** @return iterable<string, array{string, list<string>, list<int>}> */
    public static function tagCountProvider(): iterable
    {
        // Title 1 carries anime+priority (2 distinct), title 2 carries anime (1), title 3 none.
        yield 'eq' => ['eq', ['2'], [1]];
        yield 'eq zero' => ['eq', ['0'], [3]];
        yield 'neq' => ['neq', ['1'], [1, 3]];
        yield 'gte' => ['gte', ['1'], [1, 2]];
        yield 'lt' => ['lt', ['2'], [2, 3]];
        yield 'is_null means zero' => ['is_null', [], [3]];
        yield 'is_not_null means tagged' => ['is_not_null', [], [1, 2]];
        yield 'non-numeric value matches nothing' => ['eq', ['abc'], []];
    }

    /**
     * Pins title.tag_count as a derived expression with integer bindings: the
     * generic column path would compile the non-existent mt.tag_count, and a
     * text-bound eq against the affinity-less COUNT would never match.
     *
     * @param list<string> $values
     * @param list<int> $expectedTitleIds
     */
    #[DataProvider('tagCountProvider')]
    public function testTagCountFilterSemantics(string $operator, array $values, array $expectedTitleIds): void
    {
        $conditions = (new FilterConditionBuilder())->buildFilterConditions([[
            'source' => 'title',
            'field' => 'tag_count',
            'operator' => $operator,
            'values' => $values,
        ]], new SqlPlaceholderAllocator());

        $where = $conditions === [] ? '1 = 1' : $conditions[0]->sql;
        $bindings = $conditions === [] ? [] : $conditions[0]->bindings;
        $result = $this->runner->fetchAll(
            'SELECT mt.id FROM media_titles mt WHERE ' . $where . ' ORDER BY mt.id',
            $bindings,
            'execute tag_count',
            'TitleTagFilterExecutionTest',
        );
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            $expectedTitleIds,
            array_map(
                static fn(array $row): int => RowCast::int($row['id'] ?? null),
                $result->getValue(),
            ),
        );
    }

    public function testBothTagLookupDirectionsHaveIndexedQueryPlans(): void
    {
        $byTitle = $this->queryPlan(
            'SELECT tag_id FROM media_title_tags WHERE media_title_id = 1',
        );
        self::assertStringContainsString('sqlite_autoindex_media_title_tags_1', $byTitle);

        $byTag = $this->queryPlan(
            'SELECT media_title_id FROM media_title_tags WHERE tag_id = 10',
        );
        self::assertStringContainsString('idx_media_title_tags_tag_title', $byTag);
    }

    private function queryPlan(string $sql): string
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result);
        $details = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $details[] = RowCast::string($row['detail'] ?? null);
        }

        return implode("\n", $details);
    }
}
