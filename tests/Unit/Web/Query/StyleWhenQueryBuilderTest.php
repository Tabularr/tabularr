<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\StyleWhenQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An Only When query reads the rows its page reaches. A library's titles, its people, and what
 * a metadata provider holds are never read whole, and a title's rollup is grouped once for the
 * page rather than once for each of its files.
 */
final class StyleWhenQueryBuilderTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function pageRules(): array
    {
        return [
            'a title column'             => ['title', 'kind', 'eq', 'movie'],
            'a title details column'     => ['title', 'original_language', 'eq', 'English'],
            'a title id'                 => ['title', 'musicbrainz_artist_id', 'eq', 'x'],
            'a title person'             => ['title', 'person', 'contains', 'a'],
            'a person left out'          => ['people', 'person', 'neq', 'Alpha'],
            'a title without a credit'   => ['people', 'actor', 'is_null', ''],
            'a person in any credit'     => ['people', 'person', 'is_not_null', ''],
            'a provider list'            => ['themoviedb_title', 'genres', 'eq', 'Drama'],
            'a provider field'           => ['thetvdb_title', 'status', 'neq', 'Ended'],
            'a provider list left out'   => ['themoviedb_title', 'genres', 'neq', 'Drama'],
            'a provider field with none' => ['themoviedb_title', 'studio', 'is_null', ''],
        ];
    }

    #[DataProvider('pageRules')]
    public function testARuleReadsNoTableWhole(string $source, string $field, string $operator, string $value): void
    {
        // A list element is read through json_each, which is the one row's own list, and the
        // constant row is the one row a SELECT without a FROM gives, such as the one that reads the
        // saved Metadata Priority once for a person rule, so neither reads a table.
        $scans = array_filter(
            $this->plan([self::rule($source, $field, $operator, $value)]),
            static fn(string $step): bool => str_starts_with($step, 'SCAN ') && !str_starts_with($step, 'SCAN _jl ') && $step !== 'SCAN CONSTANT ROW',
        );

        self::assertSame([], array_values($scans));
    }

    public function testACalculatedRuleGroupsItsRollupOnceForThePage(): void
    {
        $plan = $this->plan([self::rule('calc_title', 'file_count', 'gt', '1')]);

        self::assertContains('MATERIALIZE calc_page_title_files', $plan);
        self::assertSame([], array_filter($plan, static fn(string $step): bool => str_starts_with($step, 'CORRELATED')));
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function comparisons(): array
    {
        return ['a plain comparison' => ['gt', []], 'a percentage' => ['percent_difference_gt', ['percent' => '50']]];
    }

    /** @param array<string, string> $percent */
    #[DataProvider('comparisons')]
    public function testAComparisonOfTwoRollupsGroupsEachOnce(string $operator, array $percent): void
    {
        $rules = [['values' => [], 'compare_to' => ['source' => 'calc_title', 'field' => 'item_count']] + $percent + self::rule('calc_title', 'file_count', $operator, '')];
        $plan = $this->plan($rules);
        $groups = array_values(array_filter($plan, static fn(string $step): bool => str_starts_with($step, 'MATERIALIZE') && !str_ends_with($step, ' calc_page')));
        sort($groups);

        self::assertSame(['MATERIALIZE calc_page_title_files', 'MATERIALIZE calc_page_title_items'], $groups);
        self::assertSame([], $this->repeatedForEachFile($rules));
        // The lines of the page's titles and their episodes are searched by key, not read for the whole library.
        self::assertSame([], array_values(array_filter($plan, static fn(string $step): bool => str_starts_with($step, 'SCAN _sk_'))));
    }

    public function testARollupCountsEveryFileOfATitleThePageHoldsOneFileOf(): void
    {
        $this->library();

        self::assertSame([1], $this->matching([1, 3], [self::rule('calc_title', 'file_count', 'eq', '2')]));
        self::assertSame([3], $this->matching([1, 3], [self::rule('calc_title', 'file_count', 'eq', '1')]));
        self::assertSame([1, 2], $this->matching([1, 2, 3], [
            ['values' => [], 'compare_to' => ['source' => 'calc_title', 'field' => 'item_count']] + self::rule('calc_title', 'file_count', 'gt', ''),
        ]));
    }

    public function testATitleAndAProviderRuleMatchTheFilesOfTheirTitle(): void
    {
        $this->library();

        self::assertSame([1, 2], $this->matching([1, 2, 3, 4], [self::rule('title', 'kind', 'eq', 'series')]));
        self::assertSame([3], $this->matching([1, 2, 3, 4], [self::rule('title', 'kind', 'eq', 'movie')]));
        self::assertSame([1, 2], $this->matching([1, 2, 3, 4], [self::rule('themoviedb_title', 'genres', 'eq', 'Drama')]));
        self::assertSame([3, 4], $this->matching([1, 2, 3, 4], [self::rule('themoviedb_title', 'genres', 'is_null', '')]));
        self::assertSame([], $this->matching([3, 4], [self::rule('themoviedb_title', 'genres', 'eq', 'Drama')]));
    }

    /** A series with two files, a movie with one, and a file no title owns. */
    private function library(): void
    {
        $now = "'2026-01-01 00:00:00', '2026-01-01 00:00:00'";
        foreach ([
            "INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb', 'TMDB', 'themoviedb')",
            "INSERT INTO media_titles (id, title_path, kind, title, created_at, updated_at) VALUES (1, '/one', 'series', 'One', {$now}), (2, '/two', 'movie', 'Two', {$now})",
            "INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', {$now}), (2, 2, 'media', {$now})",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
                (1, 1, '/a', 'a', 'mkv', 1, 0, '2026-01-01'), (2, 1, '/b', 'b', 'mkv', 1, 0, '2026-01-01'),
                (3, 2, '/c', 'c', 'mkv', 1, 0, '2026-01-01'), (4, NULL, '/d', 'd', 'mkv', 1, 0, '2026-01-01')",
            "INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, genres_json, created_at, updated_at)
                VALUES (1, 3, 'themoviedb', '7', 'search', '[\"Drama\"]', {$now})",
        ] as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @return list<string>
     */
    private function plan(array $rules): array
    {
        return array_map(
            static fn(array $row): string => RowCast::string($row['detail'] ?? null),
            $this->rows('EXPLAIN QUERY PLAN ', $rules, [1, 2, 3]),
        );
    }

    /**
     * The correlated steps outside a rollup, which SQLite runs again for each file of the page. One
     * inside a rollup runs while the rollup is built once, such as the search of a line's own episodes
     * that tells its identity.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<string>
     */
    private function repeatedForEachFile(array $rules): array
    {
        $inRollup = [];
        $repeated = [];
        foreach ($this->rows('EXPLAIN QUERY PLAN ', $rules, [1, 2, 3]) as $row) {
            $step = RowCast::string($row['detail'] ?? null);
            $inside = str_starts_with($step, 'MATERIALIZE calc_page_') || ($inRollup[RowCast::int($row['parent'] ?? null)] ?? false);
            $inRollup[RowCast::int($row['id'] ?? null)] = $inside;
            if (!$inside && str_starts_with($step, 'CORRELATED')) {
                $repeated[] = $step;
            }
        }

        return $repeated;
    }

    /**
     * @param list<int> $files
     * @param list<array<string, mixed>> $rules
     * @return list<int>
     */
    private function matching(array $files, array $rules): array
    {
        $ids = array_map(static fn(array $row): int => RowCast::int($row['media_file_id'] ?? null), $this->rows('', $rules, $files));
        sort($ids);

        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param list<int> $files
     * @return list<array<string, mixed>>
     */
    private function rows(string $prefix, array $rules, array $files): array
    {
        $query = (new StyleWhenQueryBuilder(new FilterConditionBuilder()))->build($rules, null, $files);
        self::assertNotNull($query);
        $statement = $this->db->prepare($prefix . $query->sql);
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = Cast::toStringKeyedArray($row);
        }
        $statement->close();

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function rule(string $source, string $field, string $operator, string $value): array
    {
        return ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => [$value], 'enabled' => true, 'connector' => 'and'];
    }
}
