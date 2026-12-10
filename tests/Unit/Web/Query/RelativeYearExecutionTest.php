<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Query\FilterValueConditions;
use App\Web\Query\FilterValueMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A year counted back from this one, such as `5 years ago`, finds the same years in the SQL a filter
 * compiles to as in the comparison a style and a tag rule make in PHP, and both find the years its
 * words say: this year less the number.
 *
 * Each case seeds one row for each year from twelve years before this one to the next, and a row
 * with no year, into an in-memory table, and compares the rows the compiled condition keeps with
 * the rows {@see FilterValueMatch} keeps.
 */
final class RelativeYearExecutionTest extends TestCase
{
    private \SQLite3 $db;

    protected function setUp(): void
    {
        $this->db = new \SQLite3(':memory:');
        $this->db->exec('CREATE TABLE titles (id INTEGER PRIMARY KEY, release_year INTEGER)');
        $this->db->exec('INSERT INTO titles (id, release_year) VALUES (0, NULL)');
        foreach (self::years() as $year) {
            $this->db->exec('INSERT INTO titles (id, release_year) VALUES (' . $year . ', ' . $year . ')');
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string, \Closure(int): bool}> */
    public static function cases(): iterable
    {
        $thisYear = (int) date('Y');
        foreach (['this year' => 0, 'last year' => 1, '1 year ago' => 1, '5 years ago' => 5, '10 years ago' => 10] as $value => $back) {
            $named = $thisYear - $back;
            yield $value . ' gte' => ['gte', $value, static fn(int $year): bool => $year >= $named];
            yield $value . ' gt' => ['gt', $value, static fn(int $year): bool => $year > $named];
            yield $value . ' lte' => ['lte', $value, static fn(int $year): bool => $year <= $named];
            yield $value . ' lt' => ['lt', $value, static fn(int $year): bool => $year < $named];
            yield $value . ' eq' => ['eq', $value, static fn(int $year): bool => $year === $named];
            yield $value . ' neq' => ['neq', $value, static fn(int $year): bool => $year !== $named];
        }
    }

    /** @param \Closure(int): bool $expected */
    #[DataProvider('cases')]
    public function testTheSqlAndThePhpFindTheYearsTheWordsSay(string $operator, string $value, \Closure $expected): void
    {
        $meta = MediaTableMetadata::filterFields()['title.release_year'];
        $values = [$value . '[' . date_default_timezone_get() . ']'];

        $condition = FilterValueConditions::buildColumnCondition('release_year', $operator, $values, $meta, new SqlPlaceholderAllocator());
        self::assertNotNull($condition);
        $statement = $this->db->prepare('SELECT id FROM titles WHERE ' . $condition->sql . ' ORDER BY id');
        self::assertNotFalse($statement);
        foreach ($condition->bindings as $name => [$bound, $type]) {
            $statement->bindValue($name, $bound, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $bySql = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $bySql[] = Cast::toInt($row[0]);
        }

        $byPhp = [];
        foreach ([0, ...self::years()] as $id) {
            if (FilterValueMatch::matches($operator, $values, $id === 0 ? null : $id, $meta)) {
                $byPhp[] = $id;
            }
        }
        $byWords = array_values(array_filter(self::years(), $expected));
        if ($operator === 'neq') {
            array_unshift($byWords, 0);
        }

        self::assertSame($byWords, $bySql, 'the SQL');
        self::assertSame($byWords, $byPhp, 'the PHP');
    }

    /** A year field and a year compared with it name the same year whichever form reads it. */
    public function testTheYearIsTheParsersYear(): void
    {
        self::assertSame((int) date('Y') - 5, FilterValueParser::relativeYear('5 years ago'));
    }

    /** @return list<int> */
    private static function years(): array
    {
        $thisYear = (int) date('Y');

        return range($thisYear - 12, $thisYear + 1);
    }
}
