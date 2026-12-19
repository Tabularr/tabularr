<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\NaturalCollation;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A visible calculated column of a wider grain than the file, in each statement that reads a
 * page of files. Every statement gives the values the whole library's rollup gives, and groups
 * each rollup once for the page rather than once for each file.
 *
 * Show holds seasons 1 and 2 in one folder, Movie two versions of one film, and file 9 no title.
 * File 10 is an episode of season 1 that is gone from the library.
 */
final class PageRollupTest extends TestCase
{
    private const string SHOW_DIR = '/m/Show';

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        $this->exec("INSERT INTO media_titles (id, title_path, kind, title, created_at, updated_at) VALUES
            (1, '/m/Show', 'series', 'Show', '2026-01-01', '2026-01-01'), (2, '/m/Movie', 'movie', 'Movie', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '2026-01-01', '2026-01-01'), (2, 1, 2, '2026-01-01', '2026-01-01')");
        for ($id = 1; $id <= 6; $id++) {
            $volume = $id <= 4 ? 1 : 2;
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, 1, 'media', '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, {$volume}, 1, {$id}, '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, 1, 1, '2026-01-01')");
            $this->file($id, $id, self::SHOW_DIR . "/e{$id}.mkv");
        }
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (7, 2, 'media', '2026-01-01', '2026-01-01')");
        $this->file(7, 7, '/m/Movie/a.mkv');
        $this->file(8, 7, '/m/Movie/b.mp4');
        $this->file(9, null, '/m/loose.mkv');
        $this->file(10, 1, self::SHOW_DIR . '/e0.mkv');
        $this->exec("UPDATE media_files SET deleted_at = '2026-01-02' WHERE id = 10");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string}> */
    public static function statements(): iterable
    {
        foreach (['flat', 'flat second page', 'flat by path, descending', 'flat by title', 'flat of named files', 'flat in a folder', 'folder slice', 'folder slice in natural order', 'folder slice past its start', 'folder slice by a joined column', 'folder slice by the column', 'single row', 'template values'] as $statement) {
            yield $statement => [$statement];
        }
    }

    #[DataProvider('statements')]
    public function testEveryRollupColumnGivesTheLibrarysValue(string $statement): void
    {
        $columns = self::rollupColumns();
        self::assertGreaterThan(25, count($columns));
        foreach ($columns as $column) {
            $expected = [];
            foreach ($this->rows($this->libraryQuery($column)) as $row) {
                $expected[RowCast::int($row['id'] ?? null)] = $row[self::rowKey($column)] ?? null;
            }
            $rows = $this->rows($this->query($statement, $column));
            self::assertNotSame([], $rows, $column);
            foreach ($rows as $row) {
                $id = RowCast::int($row['id'] ?? $row['media_file_id'] ?? null);
                self::assertSame($expected[$id], $row[self::rowKey($column)] ?? null, "{$column} of file {$id}");
            }
        }
    }

    /** A calculated column changes neither the files of the page nor their order. */
    #[DataProvider('statements')]
    public function testARollupColumnKeepsThePagesFilesAndTheirOrder(string $statement): void
    {
        $ids = fn(string $column): array => array_map(
            static fn(array $row): int => RowCast::int($row['id'] ?? $row['media_file_id'] ?? null),
            $this->rows($this->query($statement, $column)),
        );
        $expected = match ($statement) {
            'flat' => [7, 8, 1, 2, 3],
            'flat second page' => [4, 5, 6, 9],
            'flat by path, descending' => [9, 6, 5, 4, 3],
            'flat by title', 'flat of named files' => [9, 7, 2],
            'flat in a folder' => [7, 8],
            'folder slice', 'folder slice in natural order', 'folder slice by a joined column' => [1, 2, 3],
            'folder slice past its start' => [5, 6],
            'folder slice by the column' => null,
            'single row' => [5],
            'template values' => [1, 5, 7, 8, 9],
            default => self::fail($statement),
        };
        foreach (self::rollupColumns() as $column) {
            if ($expected !== null) {
                self::assertSame($expected, $ids($column), $column);
                continue;
            }
            // The library's values decide this order, with the newest file first in a tie.
            $values = [];
            foreach ($this->rows($this->libraryQuery($column)) as $row) {
                if (RowCast::int($row['id'] ?? null) <= 6) {
                    $values[RowCast::int($row['id'] ?? null)] = RowCast::float($row[self::rowKey($column)] ?? null);
                }
            }
            $order = array_keys($values);
            usort($order, static fn(int $a, int $b): int => $values[$a] <=> $values[$b] ?: $b <=> $a);
            self::assertSame(array_slice($order, 0, 3), $ids($column), $column);
        }
    }

    #[DataProvider('statements')]
    public function testEveryRollupIsGroupedOnceForThePage(string $statement): void
    {
        foreach (self::rollupColumns() as $column) {
            [$source, $field] = explode('.', $column);
            $tables = CalculatedFieldCatalog::derivedTablesFor($source, $field);
            $query = $this->query($statement, $column);
            $plan = array_map(static fn(array $row): string => RowCast::string($row['detail'] ?? null), $this->rows(new BuiltQuery('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings)));
            foreach ($tables as $table) {
                self::assertSame(1, count(array_keys($plan, 'MATERIALIZE calc_page_' . $table, true)), $column);
            }
            self::assertSame(1, count(array_keys($plan, 'MATERIALIZE calc_page', true)), $column);
        }
    }

    /** The slice names the files it shows, in order, when its rollup decides the order. */
    public function testASliceSortedByItsRollupKeepsTheOrderAndThePage(): void
    {
        $state = $this->state('folder');
        $state->sort = 'calc_volume.file_count';
        $query = (new MediaTableQueryBuilder())->buildFolderSliceQuery($state, ['file.filename', 'calc_title.file_count'])->forDirectory(self::SHOW_DIR, 1, 3);

        self::assertSame([5, 4, 3], array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $this->rows($query)));
    }

    private function query(string $statement, string $column): BuiltQuery
    {
        $builder = new MediaTableQueryBuilder();
        $columns = ['file.filename', $column];
        if ($statement === 'single row') {
            return $builder->buildSingleRowQuery(5, $columns);
        }
        if ($statement === 'template values') {
            return $builder->buildTemplateFieldValuesQuery([1, 5, 7, 8, 9], [$column]);
        }
        if (str_starts_with($statement, 'flat')) {
            $state = $this->state('flat');
            $state->perPage = 5;
            $state->page = $statement === 'flat second page' ? 2 : 1;
            if ($statement === 'flat by path, descending') {
                $state->dir = 'desc';
            }
            if ($statement === 'flat in a folder') {
                $state->path = '/m/Movie';
            }
            if ($statement === 'flat by title' || $statement === 'flat of named files') {
                $state->sort = 'title';
                $state->sortedPageIds = [7, 2, 9];
                $state->onlyFileIds = $statement === 'flat of named files' ? [7, 2, 9] : null;
                self::assertSame([], $builder->requiredCalculatedRollups($state, $columns));
            }

            return $builder->buildDataQuery($state, $columns);
        }
        $state = $this->state('folder');
        $state->naturalSort = $statement === 'folder slice in natural order';
        $state->sort = match ($statement) {
            'folder slice by a joined column' => 'entry.number',
            'folder slice by the column' => $column,
            default => 'filename',
        };

        return $builder->buildFolderSliceQuery($state, $columns)->forDirectory(self::SHOW_DIR, $statement === 'folder slice past its start' ? 4 : 0, 3);
    }

    /** A page by a title's own field, or of named files, groups no whole library for a visible column. */
    public function testAPageOfKnownFilesNeedsNoLibraryRollup(): void
    {
        $builder = new MediaTableQueryBuilder();
        $state = $this->state('flat');
        $state->sort = 'title.status';
        self::assertSame([], $builder->requiredCalculatedRollups($state, ['calc_title.file_count']));
        $state->sort = 'calc_title.item_count';
        self::assertSame(['title_files', 'title_items'], $builder->requiredCalculatedRollups($state, ['calc_title.file_count']));
        $state->onlyFileIds = [1, 2];
        self::assertSame([], $builder->requiredCalculatedRollups($state, ['calc_title.file_count']));
        $state->filterRules = [['source' => 'calc_title', 'field' => 'file_count', 'operator' => 'gt', 'values' => ['1']]];
        self::assertContains('title_files', $builder->requiredCalculatedRollups($state, ['calc_title.file_count']));
    }

    /** The column over the whole library, which an unpaged table reads. */
    private function libraryQuery(string $column): BuiltQuery
    {
        $state = $this->state('flat');
        $state->perPage = null;
        $query = (new MediaTableQueryBuilder())->buildDataQuery($state, [$column]);
        self::assertStringNotContainsString('calc_page', $query->sql);

        return $query;
    }

    private function state(string $view): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'file.file_path';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 100;
        $state->view = $view;
        $state->path = '';
        $state->mode = 'virtual';
        $state->filterPresetId = null;
        $state->columnPresetId = null;

        return $state;
    }

    /** @return list<string> */
    private static function rollupColumns(): array
    {
        $columns = [];
        foreach (array_keys(CalculatedFieldCatalog::subgroups()) as $source) {
            foreach (array_keys(CalculatedFieldCatalog::fieldsForSource($source)) as $field) {
                if (CalculatedFieldCatalog::derivedTablesFor($source, $field) !== []) {
                    $columns[] = $source . '.' . $field;
                }
            }
        }

        return $columns;
    }

    private static function rowKey(string $column): string
    {
        return 'col_' . str_replace('.', '_', $column);
    }

    /** @return list<array<string, mixed>> */
    private function rows(BuiltQuery $query): array
    {
        $result = (new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'page rollup', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);

        return array_map(Cast::toStringKeyedArray(...), $result->getValue());
    }

    private function file(int $id, ?int $item, string $path): void
    {
        $itemSql = $item ?? 'NULL';
        $name = basename($path);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $size = $id * 100;
        $hash = $id % 2;
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at) VALUES ({$id}, {$itemSql}, '{$path}', '{$name}', '{$extension}', {$size}, 0, 'h{$hash}', '2026-01-0{$id}')");
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, overall_bit_rate, created_at, updated_at) VALUES ({$id}, 0, {$size}, {$id}.5, {$size}, '2026-01-01', '2026-01-01')");
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
