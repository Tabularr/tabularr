<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\RowCast;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Services\FilterRuleText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every comparison of two fields, at and beside its boundary, against what its words say.
 *
 * The words are the ones {@see FilterRuleText} shows, such as "at least 10% above". Each is
 * read here by exact integer arithmetic, so "at least 10% above 100" holds for 110, and
 * "differs by more than 10% from 100" holds for 111 and not for 110. A percent of a reference
 * that is zero or missing matches nothing, and a missing value matches only ≠, as
 * {@see FilterConditionBuilder} documents. The rows put the left value at the boundary, one
 * below it, and one above it, for references from 0 to 48 GB.
 */
final class FieldComparisonEdgesTest extends TestCase
{
    private const array REFERENCES = [0, 1, 3, 7, 10, 100, 110, 1000, 1234, 4096, 2_000_000_000, 7_340_032_000, 48_318_382_080];

    private const array PERCENTS = ['1', '7', '10', '33', '50', '90', '99', '100', '150', '12.5', '33.3', '66.7', '99.9', '0.1'];

    private SqliteConnection $db;

    /** @var array<int, array{?int, ?int}> Each row's left and reference value, by id. */
    private array $rows = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_size INTEGER)');
        $this->db->exec('CREATE TABLE mediainfo_general_tracks (media_file_id INTEGER, file_size INTEGER)');
        $pairs = [[null, 100], [100, null], [null, null], [0, 0], [5, 0]];
        foreach (self::REFERENCES as $reference) {
            $lefts = [0, $reference, $reference - 1, $reference + 1];
            foreach (self::PERCENTS as $percent) {
                [$points, $scale] = self::scaled($percent);
                foreach ([$reference * ($scale + $points), $reference * ($scale - $points)] as $boundary) {
                    if ($boundary < 0) {
                        continue;
                    }
                    $at = intdiv($boundary, $scale);
                    array_push($lefts, $at - 1, $at, $at + 1);
                }
            }
            foreach (array_unique($lefts) as $left) {
                if ($left >= 0) {
                    $pairs[] = [$left, $reference];
                }
            }
        }
        $file = $this->db->prepare('INSERT INTO media_files (id, file_size) VALUES (:id, :left)');
        $general = $this->db->prepare('INSERT INTO mediainfo_general_tracks (media_file_id, file_size) VALUES (:id, :right)');
        self::assertNotFalse($file);
        self::assertNotFalse($general);
        foreach ($pairs as $index => [$left, $reference]) {
            $id = $index + 1;
            $this->rows[$id] = [$left, $reference];
            foreach ([[$file, ':left', $left], [$general, ':right', $reference]] as [$statement, $name, $value]) {
                $statement->bindValue(':id', $id, SQLITE3_INTEGER);
                $statement->bindValue($name, $value, $value === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                self::assertNotFalse($statement->execute());
                $statement->reset();
            }
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function percentComparisons(): iterable
    {
        foreach (self::PERCENTS as $percent) {
            yield "at least {$percent}% above" => ['percent_above_gte', $percent, "at least {$percent}% above"];
            if ((float) $percent <= 100.0) {
                yield "at least {$percent}% below" => ['percent_below_gte', $percent, "at least {$percent}% below"];
            }
            yield "differs by more than {$percent}%" => ['percent_difference_gt', $percent, "differs by more than {$percent}% from"];
        }
    }

    #[DataProvider('percentComparisons')]
    public function testAPercentComparisonMatchesWhatItsWordsSay(string $operator, string $percent, string $words): void
    {
        $rule = self::rule($operator, $percent);
        self::assertSame($words . ' Container · File Size', FilterRuleText::parts($rule, new LibraryVocabulary(true))['operator']);
        [$points, $scale] = self::scaled($percent);

        $expected = [];
        foreach ($this->rows as $id => [$left, $reference]) {
            if ($left === null || $reference === null || $reference === 0) {
                continue;
            }
            $holds = match ($operator) {
                'percent_above_gte' => $left * $scale >= $reference * ($scale + $points),
                'percent_below_gte' => $left * $scale <= $reference * ($scale - $points),
                default => abs($left - $reference) * $scale > $reference * $points,
            };
            if ($holds) {
                $expected[] = $id;
            }
        }

        $this->assertMatches($expected, $this->matchingIds($rule));
    }

    /**
     * A percent with more decimals than whole points carry binds as a float, which one engine
     * sends as text, so the predicate casts it and still compares as a number.
     */
    public function testAPercentWithManyDecimalsStillComparesAsANumber(): void
    {
        $rule = self::rule('percent_above_gte', '9.9999999');
        [$condition] = (new FilterConditionBuilder())->buildFilterConditions([$rule], new SqlPlaceholderAllocator());
        self::assertStringContainsString('AS REAL)', $condition->sql);

        $matched = $this->describe($this->matchingIds($rule));
        self::assertContains('110 against 100', $matched);
        self::assertNotContains('109 against 100', $matched);
    }

    /** @return iterable<string, array{string, string}> */
    public static function ordinaryComparisons(): iterable
    {
        foreach (['eq' => '=', 'neq' => '≠', 'gt' => '>', 'gte' => '≥', 'lt' => '<', 'lte' => '≤'] as $operator => $word) {
            yield $word => [$operator, $word];
        }
    }

    #[DataProvider('ordinaryComparisons')]
    public function testAnOrdinaryComparisonMatchesWhatItsSymbolSays(string $operator, string $word): void
    {
        $rule = self::rule($operator, null);
        self::assertSame($word . ' Container · File Size', FilterRuleText::parts($rule, new LibraryVocabulary(true))['operator']);

        $expected = [];
        foreach ($this->rows as $id => [$left, $reference]) {
            $holds = $left === null || $reference === null
                ? $operator === 'neq'
                : match ($operator) {
                    'eq' => $left === $reference,
                    'neq' => $left !== $reference,
                    'gt' => $left > $reference,
                    'gte' => $left >= $reference,
                    'lt' => $left < $reference,
                    default => $left <= $reference,
                };
            if ($holds) {
                $expected[] = $id;
            }
        }

        $this->assertMatches($expected, $this->matchingIds($rule));
    }

    /**
     * A percent as a whole number of points over a scale, so 33.3 is 333 over 1000.
     *
     * @return array{int, int}
     */
    private static function scaled(string $percent): array
    {
        [$whole, $fraction] = array_pad(explode('.', $percent, 2), 2, '');

        return [(int) ($whole . $fraction), 100 * 10 ** strlen($fraction)];
    }

    /** @return array<string, mixed> */
    private static function rule(string $operator, ?string $percent): array
    {
        $rule = [
            'source' => 'file', 'field' => 'file_size', 'operator' => $operator,
            'values' => [], 'compare_to' => ['source' => 'general', 'field' => 'file_size'],
        ];
        if ($percent !== null) {
            $rule['percent'] = $percent;
        }

        return $rule;
    }

    /**
     * Names the rows the filter missed and the rows it matched beyond its words, apart.
     *
     * @param list<int> $expected
     * @param list<int> $actual
     */
    private function assertMatches(array $expected, array $actual): void
    {
        self::assertSame(
            ['missed' => [], 'extra' => []],
            [
                'missed' => $this->describe(array_values(array_diff($expected, $actual))),
                'extra' => $this->describe(array_values(array_diff($actual, $expected))),
            ],
        );
    }

    /**
     * The rows by their values, so a failure names the left value and the reference.
     *
     * @param list<int> $ids
     * @return list<string>
     */
    private function describe(array $ids): array
    {
        return array_map(function (int $id): string {
            [$left, $reference] = $this->rows[$id];

            return ($left ?? 'none') . ' against ' . ($reference ?? 'none');
        }, $ids);
    }

    /**
     * @param array<string, mixed> $rule
     * @return list<int>
     */
    private function matchingIds(array $rule): array
    {
        $conditions = (new FilterConditionBuilder())->buildFilterConditions([$rule], new SqlPlaceholderAllocator());
        self::assertCount(1, $conditions);
        $statement = $this->db->prepare('SELECT mf.id FROM media_files mf'
            . ' LEFT JOIN mediainfo_general_tracks mg ON mg.media_file_id = mf.id'
            . ' WHERE ' . $conditions[0]->sql . ' ORDER BY mf.id');
        self::assertNotFalse($statement);
        foreach ($conditions[0]->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $ids = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $ids[] = RowCast::int($row['id']);
        }

        return $ids;
    }
}
