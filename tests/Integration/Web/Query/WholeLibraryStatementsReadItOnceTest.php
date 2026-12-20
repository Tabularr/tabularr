<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Logging\LoggerInterface;
use App\Library\History\LibraryHistoryRepository;
use App\Library\Identity\SameIdentitySql;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TitleColumnValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Database\GrowingLibrary;
use Tests\Support\DeclaredCatalogs;

/**
 * A statement that reads the whole library reads it a fixed number of times, and never searches it
 * again for each row. Files on This Item and Items on This Episode / Track once looked for the other
 * lines of a line's identity once for each line, which took about ten times as long as one pass over
 * the library, and nothing failed, because the values were right and every search used an index.
 *
 * The test counts the rows a statement visits in a small library and in one where one thing is
 * {@see GROWTH} times as many, the titles, the episodes of a season, the copies of an episode, the
 * tracks of a file, or the people credited. A statement that reads the library once visits at most that
 * many times the rows. One that searches the other rows of a title, a folder, or an identity for each
 * row visits more. The count is a count of rows, so it does not move with the machine's load. Every
 * rollup and every calculated field is read from the catalog, so a new one is covered without being
 * named here. A page's read of a rollup is held to more: it visits no more rows in a larger library,
 * and for a value of one file or one episode no more rows in a longer season.
 *
 * A list a statement makes itself is no table, so its rows are not counted. The plan is asked instead
 * whether the statement reads such a list to its end for each row, and the text whether it asks
 * `NOT IN` over two columns, which SQLite answers by reading the list for each row it does not find.
 */
final class WholeLibraryStatementsReadItOnceTest extends TestCase
{
    /** How many times as many of one thing the grown library holds. */
    private const int GROWTH = 4;

    /** What a planner's own choice, such as an index it builds for a join, may add. */
    private const float SLACK = 1.05;

    /**
     * The lists a statement may read again for each row, because they hold the same few rows in
     * every library: the places of a character in a file name, the marks of a first part, and the one
     * row of the saved Metadata Priority.
     */
    private const array LISTS_OF_ONE_SIZE = ['_cpa', '_cpm', '_cpl'];

    /** @var array<string, GrowingLibrary> */
    private static array $libraries = [];

    public static function tearDownAfterClass(): void
    {
        self::$libraries = [];
    }

    /** @return iterable<string, array{string}> */
    public static function rollups(): iterable
    {
        foreach (array_keys(DeclaredCatalogs::derivedTables()) as $key) {
            yield $key => [$key];
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function fields(): iterable
    {
        foreach (array_keys(CalculatedFieldCatalog::subgroups()) as $source) {
            foreach (array_keys(CalculatedFieldCatalog::fieldsForSource($source)) as $field) {
                yield $source . '.' . $field => [$source, $field];
            }
        }
    }

    /** The statement that fills a rollup, which every filter and sort on one of its fields waits for. */
    #[DataProvider('rollups')]
    public function testARollupReadsTheLibraryOnce(string $key): void
    {
        $statements = CalculatedFieldCatalog::materializationStatements($key);
        self::assertNotNull($statements);

        $this->assertReadsTheLibraryOnce('The rollup ' . $key, new BuiltQuery($statements['select'], []));
    }

    /** A page reads a rollup for its own files, so a library of more titles adds no row to the read. */
    #[DataProvider('rollups')]
    public function testAPageReadsARollupOfItsOwnFilesAlone(string $key): void
    {
        $page = CalculatedFieldCatalog::pageJoins([$key], 'SELECT id FROM main.media_files WHERE id < 10');
        $sql = 'WITH ' . implode(', ', $page['with']) . ' SELECT * FROM calc_page_' . $key;
        $small = self::library([])->visits($sql);
        $grown = self::library(['titles' => GrowingLibrary::AXES['titles'] * self::GROWTH])->visits($sql);

        self::assertGreaterThan(0, $small);
        self::assertLessThanOrEqual($small * self::SLACK, $grown, 'A page reads ' . $key . ' for files it does not show: ' . $sql);
    }

    /**
     * A page reads what one file or one episode holds without reading the other episodes of its title.
     * A condition on the file itself, asked beside each row of its title, once made every file of a
     * long series read the whole series.
     */
    #[DataProvider('rollupsOfAFileOrAnEpisode')]
    public function testAPageReadsAFilesOwnRollupWithoutItsTitle(string $key): void
    {
        $page = CalculatedFieldCatalog::pageJoins([$key], 'SELECT id FROM main.media_files ORDER BY id LIMIT 2');
        $sql = 'WITH ' . implode(', ', $page['with']) . ' SELECT * FROM calc_page_' . $key;
        $small = self::library([])->visits($sql);
        $grown = self::library(['episodes' => GrowingLibrary::AXES['episodes'] * self::GROWTH])->visits($sql);

        self::assertGreaterThan(0, $small);
        self::assertLessThanOrEqual($small * self::SLACK, $grown, 'A page reads ' . $key . ' for episodes it does not show: ' . $sql);
    }

    /** @return iterable<string, array{string}> */
    public static function rollupsOfAFileOrAnEpisode(): iterable
    {
        foreach (DeclaredCatalogs::derivedTables() as $key => $table) {
            if (preg_match('/ = (mf\.media_item_id|mei_primary\.media_entry_id)\b/', $table['scope']) === 1) {
                yield $key => [$key];
            }
        }
    }

    /** The field with its rollup written into the statement, which a request reads when the rollup could not be stored. */
    #[DataProvider('fields')]
    public function testAFieldReadsTheLibraryOnceAsAFilterASortAndAColumn(string $source, string $field): void
    {
        $key = $source . '.' . $field;
        $meta = CalculatedFieldCatalog::field($source, $field);
        self::assertNotNull($meta);
        $range = !isset($meta['value_type']);
        $rule = ['source' => $source, 'field' => $field, 'operator' => $range ? 'gt' : 'eq', 'values' => [$range ? '1' : 'Unparsed'], 'connector' => 'and'];
        $builder = new MediaTableQueryBuilder();
        $sorted = MediaQueryState::forFilterRules([]);
        $sorted->sort = $key;
        $sorted->dir = 'desc';

        $this->assertReadsTheLibraryOnce('A filter on ' . $key, $builder->buildCountQuery(MediaQueryState::forFilterRules([$rule])));
        $this->assertReadsTheLibraryOnce('A sort by ' . $key, $builder->buildDataQuery($sorted, ['file.filename']));
        $this->assertReadsTheLibraryOnce('A column of ' . $key, $builder->buildDataQuery(MediaQueryState::forFilterRules([]), ['file.filename', $key]));
    }

    /** The value of each title in every column the Posters view sorts by. */
    public function testEachTitlesValueOfAColumnReadsTheLibraryOnce(): void
    {
        $read = 0;
        $faster = [];
        foreach (array_keys(MediaColumnReferenceCatalog::columns()) as $key) {
            $sql = TitleColumnValues::sql($key, '(' . TitleColumnValues::countedFilesSql() . ')');
            if ($sql !== null) {
                $read++;
                $grows = $this->growsFaster(new BuiltQuery($sql, []));
                if ($grows !== []) {
                    $faster[$key] = $grows;
                }
            }
        }
        self::assertSame([], $faster, 'These columns\' values search the library again for each row.');
        self::assertGreaterThan(100, $read);
    }

    /** Library History's removed files, each of which is compared with the other files of its identity. */
    public function testTheRemovedFilesOfLibraryHistoryReadTheLibraryOnce(): void
    {
        $removed = new ReflectionMethod(LibraryHistoryRepository::class, 'removedItemsCte')->invoke(null);
        self::assertInstanceOf(SqlFragment::class, $removed);

        $this->assertReadsTheLibraryOnce('The removed files', new BuiltQuery('WITH ' . $removed->sql . ' SELECT * FROM removed_items', []));
    }

    /**
     * The measure sees what it is for: the search {@see SameIdentitySql::itemIds()} writes, which is
     * right for one line, fails it where a statement runs it for every line.
     */
    public function testTheMeasureSeesASearchForEachLine(): void
    {
        $searched = new BuiltQuery('SELECT i.id, (SELECT COUNT(*) FROM media_files f WHERE f.media_item_id IN (' . SameIdentitySql::itemIds('i')->sql . ')) FROM media_items i', []);

        self::assertSame(['copies'], array_keys($this->growsFaster($searched)));
    }

    /**
     * The measure sees a list a statement made itself and reads again for each row, whose rows no
     * count of a table's rows holds.
     */
    #[DataProvider('listsReadAgain')]
    public function testTheMeasureSeesAListReadForEachRow(string $sql, bool $again): void
    {
        $query = new BuiltQuery($sql, []);

        self::assertSame([], $this->growsFaster($query));
        self::assertSame($again, self::library([])->listsReadForEachRow($sql) !== []);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function listsReadAgain(): iterable
    {
        $lines = 'WITH l AS MATERIALIZED (SELECT id, media_title_id AS title_id FROM media_items) SELECT i.id, ';
        yield 'a list joined on an expression' => [$lines . '(SELECT COUNT(*) FROM l WHERE l.title_id + 0 = i.media_title_id) FROM media_items i', true];
        yield 'a list joined under another name' => [$lines . 'COUNT(*) FROM media_items i CROSS JOIN l AS other ON other.title_id + 0 = i.media_title_id GROUP BY i.id', true];
        yield 'a NOT IN over two columns' => ['SELECT i.id FROM media_items i WHERE (i.media_title_id, i.id) NOT IN (SELECT o.media_title_id, o.part_number FROM media_items o)', true];
        yield 'the values of a JSON text' => ['SELECT i.id, (SELECT COUNT(*) FROM json_each(x.ids)) FROM media_items i JOIN (SELECT media_title_id AS title_id, json_group_array(id) AS ids FROM media_items GROUP BY 1) x ON x.title_id = i.media_title_id', true];
        yield 'a list joined on an equal column' => [$lines . '(SELECT COUNT(*) FROM l WHERE l.title_id = i.media_title_id) FROM media_items i', false];
        yield 'a NOT IN over one column' => ['SELECT i.id FROM media_items i WHERE i.id NOT IN (SELECT o.part_number FROM media_items o)', false];
    }

    private function assertReadsTheLibraryOnce(string $what, BuiltQuery $query): void
    {
        $lists = array_values(array_diff(self::library([])->listsReadForEachRow($query->sql), self::LISTS_OF_ONE_SIZE));
        self::assertSame([], $lists, $what . ' reads a list it made itself again for each row: ' . implode(', ', $lists)
            . '. Join the list on equal columns instead, which SQLite finds through an index it builds once. ' . $query->sql);
        $faster = $this->growsFaster($query);
        self::assertSame([], $faster, $what . ' searches the library again for each row: with ' . self::GROWTH . ' times as many '
            . implode(', ', array_map(static fn(string $axis, float $times): string => "{$axis} it visits " . round($times, 1) . ' times the rows', array_keys($faster), $faster))
            . '. Work the value out for every row in one grouped pass instead. ' . $query->sql);
    }

    /** @return array<string, float> How many times the rows `$query` visits, for each thing whose growth it passes. */
    private function growsFaster(BuiltQuery $query): array
    {
        $small = max(1, self::library([])->visits($query->sql, $query->bindings));
        $faster = [];
        foreach (GrowingLibrary::AXES as $axis => $size) {
            $times = self::library([$axis => $size * self::GROWTH])->visits($query->sql, $query->bindings) / $small;
            if ($times > self::GROWTH * self::SLACK) {
                $faster[$axis] = $times;
            }
        }

        return $faster;
    }

    /** @param array<string, int> $sizes */
    private static function library(array $sizes): GrowingLibrary
    {
        return self::$libraries[(string) json_encode($sizes)] ??= GrowingLibrary::of($sizes, self::createStub(LoggerInterface::class));
    }
}
