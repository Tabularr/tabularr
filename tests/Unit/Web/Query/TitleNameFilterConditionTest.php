<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\RowCast;
use App\Web\Query\TitleRelationFilterConditions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see TitleRelationFilterConditions::buildTitleNameCondition()} run against SQLite.
 *
 * Title 1 has two alternates and a translation on connection 4, and an alternate on
 * connection 14 that the filter must not see. Title 2 has only a translation. Title 3 has no
 * names. Each media manager row is the `mmt` row a file joins.
 */
final class TitleNameFilterConditionTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER)');
        $this->db->exec('CREATE TABLE media_title_names (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER, kind TEXT, language TEXT, name TEXT)');
        $this->db->exec('INSERT INTO mediamanager_titles VALUES (1, 1, 4), (2, 2, 4), (3, 3, 4)');
        $this->db->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, language, name) VALUES
            (1, 4, 'alternate', NULL, 'Suzumiya Haruhi no Yuuutsu'),
            (1, 4, 'alternate', NULL, 'Haruhi'),
            (1, 4, 'translation', 'German', 'Die Melancholie der Haruhi Suzumiya'),
            (1, 14, 'alternate', NULL, 'Other Source Name'),
            (2, 4, 'translation', 'French', 'Firefly en français')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string, list<string>, list<int>}> */
    public static function rules(): iterable
    {
        yield 'eq matches one alternate' => ['alternate', 'eq', ['Haruhi'], [1]];
        yield 'contains matches part of one alternate' => ['alternate', 'contains', ['Yuuutsu'], [1]];
        yield 'neq keeps titles with no such alternate' => ['alternate', 'neq', ['Haruhi'], [2, 3]];
        yield 'not_contains keeps titles with no such alternate' => ['alternate', 'not_contains', ['Yuuutsu'], [2, 3]];
        yield 'is_null is a title with no alternate' => ['alternate', 'is_null', [], [2, 3]];
        yield 'is_not_null is a title with an alternate' => ['alternate', 'is_not_null', [], [1]];
        yield 'a translation is not an alternate' => ['alternate', 'contains', ['Melancholie'], []];
        yield 'another connection is not read' => ['alternate', 'eq', ['Other Source Name'], []];
        yield 'translations are read by kind' => ['translation', 'is_not_null', [], [1, 2]];
        yield 'a translation matches by its title' => ['translation', 'contains', ['français'], [2]];
    }

    /**
     * @param list<string> $values
     * @param list<int> $expected
     */
    #[DataProvider('rules')]
    public function testTheConditionMatchesTheTitlesTheRuleNames(string $kind, string $operator, array $values, array $expected): void
    {
        $condition = TitleRelationFilterConditions::buildTitleNameCondition('mmt', $kind, $operator, $values, new SqlPlaceholderAllocator());

        self::assertInstanceOf(SqlFragment::class, $condition);
        self::assertSame($expected, $this->matchingTitles($condition));
    }

    /** @return list<int> */
    private function matchingTitles(SqlFragment $condition): array
    {
        $statement = $this->db->prepare('SELECT mmt.media_title_id FROM mediamanager_titles mmt WHERE ' . $condition->sql . ' ORDER BY mmt.media_title_id');
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($condition->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result, $this->db->lastErrorMsg());

        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = RowCast::int($row[0] ?? null);
        }
        $result->finalize();
        $statement->close();

        return $ids;
    }
}
