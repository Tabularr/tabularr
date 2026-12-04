<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeName;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The File Type column is worked out from `file_extension` when a row is read, so a sort or an
 * equality filter on it reads the extension's own index rather than working the name out for
 * every file of the library. On a library of about 138,000 files the worked-out sort took about
 * 250 ms and the filter about 180 ms, against 1 ms and about 7 ms through the index.
 *
 * Each test runs the statement on the real schema and compares its answer with a slow, simple
 * one written in PHP over {@see FileTypeName::of()}, so the index never changes what a person
 * sees, and reads its plan, so a later change that drops the index is seen.
 */
final class FileTypeIndexTest extends TestCase
{
    /** Each live file's extension, by id. Upper and lower case name the same type. */
    private const array EXTENSIONS = [
        1 => 'mkv', 2 => 'MKV', 3 => 'srt', 4 => 'nfo', 5 => 'mp4', 6 => 'flac',
        7 => 'mkv2', 8 => 'a_b', 9 => 'ab', 10 => 'jpg', 11 => 'mkv', 12 => 'xyz', 13 => 'Srt',
    ];

    /** A file whose extension is empty, which File Type names "File". */
    private const int NO_EXTENSION_ID = 20;

    /** A removed mkv file, which no answer may hold. */
    private const int REMOVED_ID = 30;

    private SqliteConnection $db;
    private SqliteStatementRunner $runner;
    private MediaTableQueryBuilder $builder;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->runner = new SqliteStatementRunner($this->db, $logger);
        $this->builder = new MediaTableQueryBuilder();

        $now = '2026-08-01 00:00:00';
        $this->db->exec("INSERT INTO libraries (id, name, created_at, updated_at) VALUES (1, 'Movies', '{$now}', '{$now}')");
        $rows = self::EXTENSIONS + [self::NO_EXTENSION_ID => '', self::REMOVED_ID => 'mkv'];
        foreach ($rows as $id => $extension) {
            $name = 'file' . $id . ($extension === '' ? '' : '.' . $extension);
            $deleted = $id === self::REMOVED_ID ? "'{$now}'" : 'NULL';
            $this->db->exec(
                "INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                 VALUES ({$id}, 1, '/Movies/{$name}', '{$name}', '{$extension}', {$id}, 1700000000, '{$now}', {$deleted})",
            );
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, string}> */
    public static function viewAndDirectionProvider(): iterable
    {
        yield 'flat ascending' => ['flat', 'asc'];
        yield 'flat descending' => ['flat', 'desc'];
        yield 'folder ascending' => ['folder', 'asc'];
        yield 'folder descending' => ['folder', 'desc'];
    }

    /**
     * The order is the one the names give, compared without case as every text sort is, and the
     * statement is planned as the extension's sort is: in the flat view it walks the extension's
     * index with no sort of its own, and the folder view sorts each page of folders as it does
     * for the extension.
     */
    #[DataProvider('viewAndDirectionProvider')]
    public function testASortByFileTypeReadsAsTheExtensionSortInTheOrderOfTheNames(string $view, string $dir): void
    {
        $columns = ['file.filename', 'file.file_type'];
        $query = $this->builder->buildDataQuery($this->state($view, 'file.file_type', $dir), $columns);
        $byExtension = $this->builder->buildDataQuery($this->state($view, 'file.file_extension', $dir), $columns);

        self::assertSame($this->plan($byExtension), $this->plan($query));
        if ($view === 'flat') {
            self::assertStringContainsString('INDEXED BY idx_media_files_sort_file_extension', $query->sql);
            self::assertStringNotContainsString('TEMP B-TREE FOR ORDER BY', $this->plan($query));
        }

        $names = array_map(
            static fn(int $id): string => strtolower(FileTypeName::of(self::EXTENSIONS[$id] ?? '')),
            array_values(array_filter($this->ids($query), static fn(int $id): bool => $id !== self::NO_EXTENSION_ID)),
        );
        $expected = $names;
        $dir === 'asc' ? sort($expected, SORT_STRING) : rsort($expected, SORT_STRING);
        self::assertSame($expected, $names);
        self::assertCount(count(self::EXTENSIONS), $names);
    }

    /** A file with no extension sorts as the empty extension does, ahead of every named type. */
    public function testAFileWithNoExtensionSortsFirst(): void
    {
        $ids = $this->ids($this->builder->buildDataQuery($this->state('flat', 'file.file_type', 'asc'), ['file.filename']));

        self::assertSame(self::NO_EXTENSION_ID, $ids[0]);
        self::assertNotContains(self::REMOVED_ID, $ids);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function namedTypesProvider(): iterable
    {
        yield 'one type in two cases of its extension' => [['MKV Video']];
        yield 'two types' => [['SRT Subtitle', 'NFO File']];
        yield 'a file with no extension' => [['File']];
        yield 'a type and a file with no extension' => [['File', 'JPG Image']];
        yield 'an extension Tabularr does not know' => [['MKV2 File']];
        yield 'a name no file has' => [['MKV Audio']];
        yield 'a name with no kind' => [['MKV']];
    }

    /**
     * An "is" filter finds the files whose cells show one of its names, and seeks them in the
     * extension's index.
     *
     * @param list<string> $values
     */
    #[DataProvider('namedTypesProvider')]
    public function testAnIsFilterFindsTheFilesOfItsNamesThroughTheExtensionIndex(array $values): void
    {
        $state = $this->state('flat', 'created_at', 'asc');
        $state->filterRules = [['source' => 'file', 'field' => 'file_type', 'operator' => 'eq', 'values' => $values]];
        $query = $this->builder->buildCountQuery($state);

        $expected = [];
        foreach (self::EXTENSIONS + [self::NO_EXTENSION_ID => ''] as $id => $extension) {
            if (in_array(FileTypeName::of($extension), $values, true)) {
                $expected[] = $id;
            }
        }
        $all = $this->builder->buildAllIdsQuery($state);
        $ids = $this->ids($all);
        sort($ids);
        self::assertSame($expected, $ids);

        if ($expected !== []) {
            self::assertMatchesRegularExpression('/USING (COVERING )?INDEX \w*file_extension/', $this->plan($query));
        }
    }

    /**
     * An "is" filter compares the extension alone and works out no name for the files it
     * finds, because an extension is chosen only when its name is the one asked for, so every
     * file with that extension shows that name. Working the name out cost about 5 µs a file,
     * about 20 ms of a page of 4,000 JPG files. The answer is compared with
     * the slow one over {@see FileTypeName::of()} for extensions in every odd form a file can
     * carry, and names in every form a rule can hold.
     */
    public function testAnIsFilterWorksOutNoNameAndFindsWhatTheNamesFind(): void
    {
        $odd = ['', ' ', '.', 'mkv', 'MKV', 'MkV', ' mkv', 'mkv ', '.mkv', 'mkv.', '..srt', 'a b', 'A B', 'é', 'É', 'tar.gz', 'TAR.GZ', 'mp3', 'Mp3', 'jpg ', 'x'];
        $this->db->exec('DELETE FROM media_files');
        foreach ($odd as $i => $extension) {
            $id = $i + 1;
            $quoted = "'" . str_replace("'", "''", $extension) . "'";
            $this->db->exec(
                "INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                 VALUES ({$id}, 1, '/Movies/odd{$id}', 'odd{$id}', {$quoted}, {$id}, 1700000000, '2026-08-01 00:00:00', NULL)",
            );
        }
        $names = array_values(array_unique([...array_map(FileTypeName::of(...), $odd), 'MKV Audio', 'MKV', 'mkv video', ' MKV Video', 'MKV  Video', '.MKV Video', 'A B File', 'É File', 'TAR.GZ File', 'File', ' File ']));

        foreach ($names as $name) {
            $state = $this->state('flat', 'filename', 'asc');
            $state->filterRules = [['source' => 'file', 'field' => 'file_type', 'operator' => 'eq', 'values' => [$name]]];
            $count = $this->builder->buildCountQuery($state);
            self::assertStringNotContainsString('CASE WHEN', $count->sql, $name);

            $expected = [];
            foreach ($odd as $i => $extension) {
                // A rule's value is read without the spaces around it.
                if (FileTypeName::of($extension) === trim($name) && $this->extensionIsFound($extension, trim($name))) {
                    $expected[] = $i + 1;
                }
            }
            $ids = $this->ids($this->builder->buildAllIdsQuery($state));
            sort($ids);
            self::assertSame($expected, $ids, var_export($name, true));
        }
    }

    /**
     * Whether a file of `$extension` is one an "is" filter on `$name` finds: its extension is
     * the one {@see FileTypeName::extensionOf()} reads from the name, compared without case as
     * SQLite compares text, which folds ASCII letters alone.
     */
    private function extensionIsFound(string $extension, string $name): bool
    {
        $wanted = FileTypeName::extensionOf($name);

        return $wanted !== null && strtolower($extension) === strtolower($wanted);
    }

    /** An "is not" filter keeps every other file, a file with no extension among them. */
    public function testAnIsNotFilterKeepsEveryOtherFile(): void
    {
        $state = $this->state('flat', 'created_at', 'asc');
        $state->filterRules = [['source' => 'file', 'field' => 'file_type', 'operator' => 'neq', 'values' => ['MKV Video']]];
        $ids = $this->ids($this->builder->buildAllIdsQuery($state));
        sort($ids);

        self::assertSame([3, 4, 5, 6, 7, 8, 9, 10, 12, 13, self::NO_EXTENSION_ID], $ids);
    }

    private function state(string $view, string $sort, string $dir): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = $sort;
        $state->dir = $dir;
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = $view;
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [];
        $state->directChildrenOnly = false;

        return $state;
    }

    /** @return list<int> */
    private function ids(BuiltQuery $query): array
    {
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'file type', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);

        $ids = [];
        foreach ($result->getValue() as $row) {
            if (isset($row['id']) && is_numeric($row['id'])) {
                $ids[] = RowCast::int($row['id']);
            }
        }

        return $ids;
    }

    private function plan(BuiltQuery $query): string
    {
        $result = $this->runner->fetchAll('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings, 'file type plan', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return implode("\n", array_map(static fn(array $row): string => RowCast::string($row['detail'] ?? null), $result->getValue()));
    }
}
