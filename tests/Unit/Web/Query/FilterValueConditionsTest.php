<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Query\FilterValueConditions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Executes value predicates against SQLite bindings and literal text.
 * Every fixture uses a private in-memory connection.
 */
final class FilterValueConditionsTest extends TestCase
{
    /** @param list<string> $values
     * @param list<int> $expected
     */
    #[DataProvider('datetimeEqualityCases')]
    public function testDatetimeEqualityComparesStoredInstants(string $operator, array $values, array $expected): void
    {
        self::assertTrue($this->db->exec('CREATE TABLE datetime_samples (id INTEGER PRIMARY KEY, instant TEXT)'));
        self::assertTrue($this->db->exec("INSERT INTO datetime_samples VALUES
            (1, '1970-01-02 00:00:00'), (2, '1970-01-02T00:00:00Z'),
            (3, '1970-01-02 00:00:00 UTC'), (4, '1970-01-02T02:00:00+02:00'),
            (5, '1970-01-03 00:00:00'), (6, NULL), (7, '1969-12-31 00:00:00'),
            (8, '1970-01-01T12:00:00-12:00'), (9, '1970-01-03T01:30:00+02:00'),
            (10, '2015/11/11 00:31:19')"));
        $condition = FilterValueConditions::buildColumnCondition('instant', $operator, $values, MediaTableMetadata::filterFields()['general.encoded_date'], new SqlPlaceholderAllocator());
        self::assertNotNull($condition);
        $result = $this->runner->fetchColumnList('SELECT id FROM datetime_samples WHERE ' . $condition->sql . ' ORDER BY id', $condition->bindings, 'datetime equality fixture');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($expected, $result->getValue());
    }

    /** @return iterable<string, array{string, list<string>, list<int>}> */
    public static function datetimeEqualityCases(): iterable
    {
        yield 'date equality' => ['eq', ['1970-01-02 00:00:00 UTC'], [1, 2, 3, 4, 8]];
        yield 'epoch equality' => ['eq', ['86400'], [1, 2, 3, 4, 8]];
        yield 'date inequality' => ['neq', ['1970-01-02T00:00:00Z'], [5, 6, 7, 9, 10]];
        yield 'epoch inequality' => ['neq', ['86400'], [5, 6, 7, 9, 10]];
        yield 'multiple equal instants' => ['eq', ['86400', '172800'], [1, 2, 3, 4, 5, 8]];
        yield 'multiple unequal instants' => ['neq', ['86400', '172800'], [6, 7, 9, 10]];
        yield 'offset on following date' => ['eq', ['171000'], [9]];
        yield 'noncanonical stored date is unequal' => ['neq', ['1447201879'], [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]];
        yield 'noncanonical stored date is not equal' => ['eq', ['1447201879'], []];
        yield 'negative epoch equality' => ['eq', ['-86400'], [7]];
        yield 'malformed equality stays restrictive' => ['eq', ['not-a-date'], []];
        yield 'malformed inequality retains every instant' => ['neq', ['not-a-date'], [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]];
        yield 'a time past year 9999 matches nothing' => ['eq', ['99999999999999999999'], []];
        yield 'a time past year 9999 is unequal to every instant' => ['neq', ['1e20'], [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]];
    }

    /** @param list<int> $expected */
    #[DataProvider('canonicalDatetimeCases')]
    public function testCanonicalDatetimeConditionsCompareRawText(string $operator, array $expected): void
    {
        self::assertTrue($this->db->exec('CREATE TABLE canonical_samples (id INTEGER PRIMARY KEY, instant TEXT)'));
        self::assertTrue($this->db->exec("INSERT INTO canonical_samples VALUES
            (1, '1970-01-01 23:59:59'), (2, '1970-01-02 00:00:00'),
            (3, '1970-01-02 00:00:01'), (4, NULL)"));
        $metadata = MediaTableMetadata::filterFields()['file.created_at'];
        $condition = FilterValueConditions::buildColumnCondition('instant', $operator, ['1970-01-02T02:00:00+02:00'], $metadata, new SqlPlaceholderAllocator());
        self::assertNotNull($condition);
        self::assertStringNotContainsString('strftime', $condition->sql);
        self::assertStringNotContainsString('REPLACE', $condition->sql);
        self::assertStringNotContainsString('CAST', $condition->sql);
        self::assertSame([['1970-01-02 00:00:00', SQLITE3_TEXT]], array_values($condition->bindings));
        $result = $this->runner->fetchColumnList('SELECT id FROM canonical_samples WHERE ' . $condition->sql . ' ORDER BY id', $condition->bindings, 'canonical datetime fixture');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($expected, $result->getValue());
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function canonicalDatetimeCases(): iterable
    {
        yield 'equal own instant' => ['eq', [2]];
        yield 'unequal instant' => ['neq', [1, 3, 4]];
        yield 'greater' => ['gt', [3]];
        yield 'greater or equal' => ['gte', [2, 3]];
        yield 'less' => ['lt', [1]];
        yield 'less or equal' => ['lte', [1, 2]];
    }

    private SqliteConnection $db;
    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('CREATE TABLE samples (id INTEGER PRIMARY KEY, amount REAL, name TEXT)'));
        self::assertTrue($this->db->exec("INSERT INTO samples VALUES
            (1, -2, 'A%_\\Z'), (2, 1.5, 'AxxxxZ'), (3, 3, 'AX'), (4, 100, 'B%_\\Z'), (5, NULL, NULL)"));
        $this->runner = new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->runner->forgetCachedStatements();
        $this->db->close();
    }

    /** @param list<string> $values
     * @param list<int> $expected
     */
    #[DataProvider('numericProvider')]
    public function testExpressionsCompareNumericValuesWithoutColumnAffinity(string $operator, array $values, array $expected): void
    {
        $condition = FilterValueConditions::buildExpressionCondition('amount + 0', $operator, $values, ['type' => 'integer'], new SqlPlaceholderAllocator());

        self::assertNotNull($condition);
        self::assertSame($expected, $this->ids($condition));
    }

    /** @return iterable<string, array{string, list<string>, list<int>}> */
    public static function numericProvider(): iterable
    {
        yield 'signed fractional and scientific list' => ['eq', ['-2', '1.5', '1e2', 'bad'], [1, 2, 4]];
        yield 'negated list' => ['neq', ['-2', '1.5', '1e2'], [3, 5]];
        yield 'single positive sign' => ['eq', ['+3'], [3]];
        yield 'greater than equality boundary' => ['gt', ['1.5'], [3, 4]];
        yield 'greater than or equal boundary' => ['gte', ['1.5'], [2, 3, 4]];
        yield 'less than equality boundary' => ['lt', ['1.5'], [1]];
        yield 'less than or equal boundary' => ['lte', ['1.5'], [1, 2]];
        yield 'null expression' => ['is_null', [], [5]];
        yield 'present expression' => ['is_not_null', [], [1, 2, 3, 4]];
    }

    /** Signed integers and fractions retain their SQLite binding types. */
    public function testNumericBindingsPreserveSignedIntegersAndFractions(): void
    {
        $condition = FilterValueConditions::buildExpressionCondition('amount + 0', 'eq', ['-2', '1.5', '1e2'], ['type' => 'integer'], new SqlPlaceholderAllocator());

        self::assertNotNull($condition);
        self::assertSame([[-2, SQLITE3_INTEGER], [1.5, SQLITE3_FLOAT], [100.0, SQLITE3_FLOAT]], array_values($condition->bindings));
        self::assertSame([1, 2, 4], $this->ids($condition));
    }

    /** @param list<string> $values
     * @param list<int> $expected
     */
    #[DataProvider('textProvider')]
    public function testLikeOperatorsTreatWildcardsAndBackslashesAsLiteralText(string $operator, array $values, array $expected): void
    {
        $condition = FilterValueConditions::buildColumnCondition('name', $operator, $values, ['type' => 'text'], new SqlPlaceholderAllocator());

        self::assertNotNull($condition);
        self::assertSame($expected, $this->ids($condition));
    }

    /** @return iterable<string, array{string, list<string>, list<int>}> */
    public static function textProvider(): iterable
    {
        yield 'literal wildcard substring' => ['contains', ['%_\\'], [1, 4]];
        yield 'literal wildcard prefix' => ['starts_with', ['A%'], [1]];
        yield 'literal backslash suffix' => ['ends_with', ['\\Z'], [1, 4]];
        yield 'multiple positive alternatives' => ['contains', ['%_\\', 'xxxx'], [1, 2, 4]];
        yield 'multiple negative exclusions' => ['not_contains', ['%_\\', 'xxxx'], [3, 5]];
        yield 'single equality' => ['eq', ['AX'], [3]];
        yield 'multiple equality values' => ['eq', ['AX', 'AxxxxZ'], [2, 3]];
        yield 'multiple inequality values' => ['neq', ['AX', 'AxxxxZ'], [1, 4, 5]];
        yield 'null column' => ['is_null', [], [5]];
        yield 'present column' => ['is_not_null', [], [1, 2, 3, 4]];
    }

    /** Text expressions reject numeric operators without broadening the predicate. */
    public function testTextExpressionsRetainTheirWordsAndRejectNumericRangeOperators(): void
    {
        $alloc = new SqlPlaceholderAllocator();
        $equal = FilterValueConditions::buildExpressionCondition('name || \'\'', 'eq', ['AX'], ['type' => 'text'], $alloc);
        $unequal = FilterValueConditions::buildExpressionCondition('name || \'\'', 'neq', ['AX'], ['type' => 'text'], $alloc);

        self::assertNotNull($equal);
        self::assertNotNull($unequal);
        self::assertSame([3], $this->ids($equal));
        self::assertSame([1, 2, 4, 5], $this->ids($unequal));
        self::assertSame([], array_intersect_key($equal->bindings, $unequal->bindings));
        self::assertNull(FilterValueConditions::buildExpressionCondition('name', 'gt', ['3'], ['type' => 'text'], $alloc));
        self::assertNull(FilterValueConditions::buildExpressionCondition('amount', 'contains', ['3'], ['type' => 'integer'], $alloc));
        self::assertNull(FilterValueConditions::buildExpressionCondition('amount', 'eq', ['bad'], ['type' => 'integer'], $alloc));
        self::assertNull(FilterValueConditions::buildColumnCondition('name', 'eq', [], null, $alloc));
        self::assertNull(FilterValueConditions::buildColumnCondition('name', 'contains', [], null, $alloc));
        self::assertNull(FilterValueConditions::buildColumnCondition('amount', 'gt', [], null, $alloc));
        self::assertNull(FilterValueConditions::buildColumnCondition('amount', 'gt', ['bad'], null, $alloc));
        self::assertNull(FilterValueConditions::buildColumnCondition('name', 'unknown', ['x'], null, $alloc));
    }

    /** Equal remote ids on different services retain their connection scope. */
    public function testTypedIdsRemainScopedToTheirConnectionsAcrossMultipleGroups(): void
    {
        self::assertTrue($this->db->exec('CREATE TABLE id_samples (id INTEGER PRIMARY KEY, connection_id INTEGER, tags TEXT)'));
        self::assertTrue($this->db->exec("INSERT INTO id_samples VALUES
            (1, 10, '[1]'), (2, 10, '[11]'), (3, 20, '[1,2]'), (4, NULL, '[]'), (5, 30, '[2]'), (6, 20, '[2]')"));
        $rule = ['resolved_lookup' => [
            'ids_by_type' => ['sonarr' => [1, 2], 'radarr' => [2]],
            'connection_ids_by_type' => ['sonarr' => [10], 'radarr' => [20]],
        ]];
        foreach (['eq' => [1, 3, 6], 'neq' => [2, 4, 5], 'is_null' => [4], 'is_not_null' => [1, 2, 3, 5, 6]] as $operator => $expected) {
            $condition = FilterValueConditions::buildTypedIdArrayCondition('mmt.tags', $operator, $rule);
            self::assertNotNull($condition);
            $result = $this->runner->fetchColumnList('SELECT mmt.id FROM id_samples mmt WHERE ' . $condition->sql . ' ORDER BY mmt.id', $condition->bindings, 'typed id fixture');
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame($expected, $result->getValue());
        }
        self::assertNull(FilterValueConditions::buildTypedIdArrayCondition('mmt.tags', 'contains', $rule));
        self::assertSame([['ids' => [1], 'connection_ids' => [10]]], FilterValueConditions::typedLookupIdSets(['resolved_lookup' => [
            'ids_by_type' => ['sonarr' => ['1', 'bad', -1, 0], 'radarr' => [2], 'lidarr' => []],
            'connection_ids_by_type' => ['sonarr' => ['10', 'bad', -1, 0], 'radarr' => [], 'lidarr' => [30]],
        ]]));
        self::assertSame('1 = 0', FilterValueConditions::buildTypedIdArrayCondition('mmt.tags', 'eq', [])?->sql);
        self::assertSame('1 = 1', FilterValueConditions::buildTypedIdArrayCondition('mmt.tags', 'neq', [])?->sql);
    }

    /** JSON element matches preserve literal wildcards, Unicode, and slash encoding. */
    public function testJsonArrayAlternativesEscapeWildcardsAndRetainElementBoundaries(): void
    {
        self::assertTrue($this->db->exec('CREATE TABLE json_samples (id INTEGER PRIMARY KEY, tags TEXT)'));
        $statement = $this->db->prepare('INSERT INTO json_samples VALUES (:id, :tags)');
        self::assertNotFalse($statement);
        foreach ([1 => ['a%_\\z', 'slash/name', 'Ärger'], 2 => ['alpha', 'beta'], 3 => ['a%_\\z', 'beta'], 4 => []] as $id => $tags) {
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->bindValue(':tags', json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), SQLITE3_TEXT);
            $inserted = $statement->execute();
            self::assertNotFalse($inserted);
            $inserted->finalize();
        }
        $statement->close();
        foreach ([
            ['eq', [' a%_\\z ', 'Ärger'], [1, 3]],
            ['eq', ['slash/name'], [1]],
            ['neq', ['alpha', 'beta'], [1, 4]],
            ['contains', ['%_\\', 'alpha'], [1, 2, 3]],
            ['not_contains', ['%_\\', 'alpha'], [4]],
            ['starts_with', [' a% ', ' beta '], [1, 2, 3]],
            ['ends_with', ['\\z', 'pha'], [1, 2, 3]],
            ['is_null', [], [4]],
            ['is_not_null', [], [1, 2, 3]],
        ] as [$operator, $values, $expected]) {
            $condition = FilterValueConditions::buildJsonTextArrayCondition('tags', $operator, $values, new SqlPlaceholderAllocator());
            self::assertNotNull($condition);
            $result = $this->runner->fetchColumnList('SELECT id FROM json_samples WHERE ' . $condition->sql . ' ORDER BY id', $condition->bindings, 'JSON array fixture');
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame($expected, $result->getValue());
        }
        self::assertNull(FilterValueConditions::buildJsonTextArrayCondition('tags', 'contains', [' '], new SqlPlaceholderAllocator()));
        self::assertNull(FilterValueConditions::buildJsonTextArrayCondition('tags', 'eq', ["\u{A0}"], new SqlPlaceholderAllocator()));
        self::assertNull(FilterValueConditions::buildJsonTextArrayCondition('tags', 'unknown', ['x'], new SqlPlaceholderAllocator()));
        self::assertSame('eq', FilterValueConditions::positiveOperator('neq'));
        self::assertSame('contains', FilterValueConditions::positiveOperator('not_contains'));
        self::assertSame('starts_with', FilterValueConditions::positiveOperator('starts_with'));
    }

    /**
     * A media server stores a label such as "Paintball" with a no-break space after it. The cell
     * and the suggestion leave the space out, so the rule on it matches with or without one.
     */
    public function testAListElementEqualsItsValueWithoutTheSpacesAroundIt(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE lists (id INTEGER PRIMARY KEY, names TEXT)'));
        $statement = $db->prepare('INSERT INTO lists VALUES (:id, :names)');
        self::assertNotFalse($statement);
        foreach (["[\"Paintball\u{A0}\",\"x\"]", "[\" paintball \u{A0}\"]", '["Paintball"]', '["Paintball War"]', '["7"]', '[7]', 'not json Paintball', null] as $index => $names) {
            $statement->bindValue(':id', $index + 1, SQLITE3_INTEGER);
            $statement->bindValue(':names', $names, $names === null ? SQLITE3_NULL : SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
        }
        $statement->close();
        foreach ([
            ['eq', ["Paintball\u{A0}"], [1, 2, 3]],
            ['eq', ['Paintball'], [1, 2, 3]],
            ['eq', ['7'], [5, 6]],
            ['eq', ['Paintball', '7'], [1, 2, 3, 5, 6]],
            ['neq', ['Paintball'], [4, 5, 6, 7, 8]],
        ] as [$operator, $values, $expected]) {
            $condition = FilterValueConditions::buildJsonTextArrayCondition('names', $operator, $values, new SqlPlaceholderAllocator());
            self::assertNotNull($condition);
            $query = $db->prepare('SELECT id FROM lists WHERE ' . $condition->sql . ' ORDER BY id');
            self::assertNotFalse($query, $db->lastErrorMsg());
            foreach ($condition->bindings as $name => [$value, $type]) {
                $query->bindValue($name, $value, $type);
            }
            $result = $query->execute();
            self::assertNotFalse($result);
            $ids = [];
            while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
                $ids[] = $row[0];
            }
            $query->close();
            self::assertSame($expected, $ids, $operator . ' ' . implode(', ', $values));
        }
        $db->close();
    }

    /** @return list<int> */
    private function ids(SqlFragment $condition): array
    {
        $result = $this->runner->fetchColumnList('SELECT id FROM samples WHERE ' . $condition->sql . ' ORDER BY id', $condition->bindings, 'filter value fixture');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
