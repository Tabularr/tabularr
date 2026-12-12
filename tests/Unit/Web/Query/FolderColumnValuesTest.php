<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\PresetPreview\PreviewLibrary;
use App\Web\Query\FolderColumnValues;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TitleColumnValues;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Pins the shape of a folder value's statement. The files a folder lists are a filter's whole
 * statement, and a MediaInfo column reads the tracks of only those files when they are a small part
 * of the library. A statement that held the files' SELECT a second time, nested in the tracks it
 * reads, was deeper than SQLite 3.45 parses under a person filter, which refused it with "parser
 * stack overflow", and SQLite then worked the filter out twice.
 */
final class FolderColumnValuesTest extends TestCase
{
    /** @var array<string, list<array<string, mixed>>> */
    private const array FILTERS = [
        'no filter'          => [],
        'a filter on a person' => [['source' => 'people', 'field' => 'actor', 'operator' => 'is_not_null', 'values' => [], 'enabled' => true]],
        'a filter on a title'  => [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series'], 'enabled' => true]],
    ];

    public function testEveryMediaInfoFolderValueHoldsTheListedFilesOnce(): void
    {
        $state = self::folderView(self::FILTERS['a filter on a person']);

        $twice = [];
        foreach (self::mediaInfoColumns() as $key) {
            $files = (new MediaTableQueryBuilder())->buildFolderFilesQuery($state, [$key], null, ['/media/Movies/A']);
            foreach (['value' => FolderColumnValues::sql($key, $files->sql, true), 'partial' => FolderColumnValues::partialSql($key, $files->sql, true)] as $form => $sql) {
                if (substr_count($sql, $files->sql) !== 1) {
                    $twice[] = $key . ' ' . $form;
                }
            }
        }

        self::assertSame([], $twice);
    }

    /**
     * The gate's check that a page's folder values stay fast: the listed files are worked out once
     * into a table that the rows and the tracks both read, so the plan reads `media_files` once. A
     * plan that worked them out for the tracks too took twice as long under a filter on a person on
     * a library of 695,855 files, 428 ms against 212 ms for one page of Video Codec.
     */
    public function testAPageOfMediaInfoFolderValuesWorksItsFilesOutOnce(): void
    {
        $library = new PreviewLibrary(new SqliteConnection(':memory:'));
        (new CurrentSchema($library, new SchemaDdlOperations($library, new SpyLogger())))->create();
        $db = $library->getDb();

        $slower = [];
        foreach (self::FILTERS as $filter => $rules) {
            $state = self::folderView($rules);
            foreach (self::mediaInfoColumns() as $key) {
                $files = (new MediaTableQueryBuilder())->buildFolderFilesQuery($state, [$key], null, ['/media/Movies/A']);
                $statement = $db->prepare('EXPLAIN QUERY PLAN ' . FolderColumnValues::sql($key, $files->sql, true));
                self::assertNotFalse($statement, $key);
                foreach ($files->bindings as $name => [$value, $type]) {
                    $statement->bindValue($name, $value, $type);
                }
                $result = $statement->execute();
                self::assertNotFalse($result, $key);
                $steps = [];
                while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                    $steps[] = RowCast::string($row['detail']);
                }
                $readsFiles = count(array_filter($steps, static fn(string $step): bool => preg_match('/^(SCAN|SEARCH) mf\b/', $step) === 1));
                if ($readsFiles !== 1 || !in_array('MATERIALIZE folder_files', $steps, true)) {
                    $slower[] = $filter . ' ' . $key . ': media_files read ' . $readsFiles . ' times';
                }
            }
        }

        self::assertSame([], $slower);
    }

    /** @param list<array<string, mixed>> $rules */
    private static function folderView(array $rules): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules($rules);
        $state->view = 'folder';

        return $state;
    }

    /** @return list<string> */
    private static function mediaInfoColumns(): array
    {
        $columns = array_values(array_filter(
            array_keys(MediaColumnReferenceCatalog::columns()),
            static fn(string $key): bool => FolderColumnValues::canSort($key) && TitleColumnValues::isTrackColumn($key),
        ));
        self::assertNotEmpty($columns);

        return $columns;
    }
}
