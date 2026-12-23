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
use App\Library\Files\LibraryOfPathSql;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Library Folder condition of the Media Table finds a folder's files by ranges of their
 * folder paths, which an index seeks, and answers what the plain answer answers: the longest live
 * folder of a live library that is the path or holds it, with ASCII letters compared without
 * regard to case.
 *
 * The plain answer, a subquery that names each file's folder, read every file of the library on
 * every request, about a minute for the empty Media Table of a library of more than 500,000 files, so
 * the plan is held here as well as the answers. The folders hold `_` and `%`, which a `LIKE`
 * pattern reads as wildcards, beside folders that differ only there, a folder inside another,
 * a removed folder, a folder of a removed library, and spellings that differ in case.
 */
final class LibraryFolderConditionTest extends TestCase
{
    /** @var array<int, array{library: int, path: string, deleted: bool}> each library folder by its id */
    private const array FOLDERS = [
        1 => ['library' => 1, 'path' => '/media/tv_a', 'deleted' => false],
        2 => ['library' => 2, 'path' => '/media/tv-a', 'deleted' => false],
        3 => ['library' => 3, 'path' => '/media/100%', 'deleted' => false],
        4 => ['library' => 4, 'path' => '/media/movies', 'deleted' => false],
        5 => ['library' => 4, 'path' => '/media/movies/Kids_HQ/', 'deleted' => false],
        6 => ['library' => 5, 'path' => '/media/Kids', 'deleted' => false],
        7 => ['library' => 1, 'path' => '/media/gone_', 'deleted' => true],
        8 => ['library' => 6, 'path' => '/media/deleted-library', 'deleted' => false],
        9 => ['library' => 7, 'path' => 'D:/Media/TV_Shows', 'deleted' => false],
        10 => ['library' => 8, 'path' => 'D:/Media/TV Shows', 'deleted' => false],
    ];

    /** @var list<int> the libraries that were removed, whose folders hold nothing */
    private const array DELETED_LIBRARIES = [6];

    private const array PATHS = [
        '/media/tv_a/Show/S01E01.mkv',
        '/media/tv_a/S01E02.mkv',
        '/media/tv-a/Show/S01E01.mkv',
        '/media/tv-ab/Show/S01E01.mkv',
        '/media/tvxa/Show/S01E01.mkv',
        '/media/TV-A/Show/S01E01.mkv',
        '/media/TV_A/Show/S01E03.mkv',
        '/media/tv_a',
        '/media/100%/Film.mkv',
        '/media/100x/Film.mkv',
        '/media/100/Film.mkv',
        '/media/movies/Film.mkv',
        '/media/movies/Kids_HQ/Film.mkv',
        '/media/movies/KidsxHQ/Film.mkv',
        '/media/movies/kids_hq/Film.mkv',
        '/media/movies/kids_hq/Deeper/Film.mkv',
        '/media/MOVIES/Other.mkv',
        '/media/Kids/Film.mkv',
        '/media/gone_/Film.mkv',
        '/media/gonex/Film.mkv',
        '/media/deleted-library/Film.mkv',
        'D:/Media/TV_Shows/Show/S01E01.mkv',
        'D:/Media/TV Shows/Show/S01E01.mkv',
        'D:/Media/TV-Shows/Show/S01E01.mkv',
        'd:/media/tv shows/Show/S01E02.mkv',
        '/elsewhere/Film.mkv',
    ];

    private SqliteConnection $db;
    private SqliteStatementRunner $runner;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->runner = new SqliteStatementRunner($this->db, $logger);

        foreach (array_unique(array_column(self::FOLDERS, 'library')) as $library) {
            $deleted = in_array($library, self::DELETED_LIBRARIES, true) ? "'2026-01-01'" : 'NULL';
            self::assertTrue($this->db->exec("INSERT INTO libraries (id, name, deleted_at) VALUES ({$library}, 'Library {$library}', {$deleted})"));
        }
        foreach (self::FOLDERS as $id => $folder) {
            $insert = $this->db->prepare('INSERT INTO library_paths (id, library_id, path, deleted_at) VALUES (:id, :library, :path, :deleted)');
            self::assertNotFalse($insert);
            $insert->bindValue(':id', $id, SQLITE3_INTEGER);
            $insert->bindValue(':library', $folder['library'], SQLITE3_INTEGER);
            $insert->bindValue(':path', $folder['path'], SQLITE3_TEXT);
            $insert->bindValue(':deleted', $folder['deleted'] ? '2026-01-01' : null, $folder['deleted'] ? SQLITE3_TEXT : SQLITE3_NULL);
            $insert->execute();
        }
        // Each path once as a live file and once as a file a scan found gone.
        foreach (self::allFiles() as $id => [$path, $deleted]) {
            $insert = $this->db->prepare(
                "INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                 VALUES (:id, 1, :path, :name, 'mkv', 1, 1780000000, '2026-06-01 00:00:00', :deleted)",
            );
            self::assertNotFalse($insert);
            $insert->bindValue(':id', $id, SQLITE3_INTEGER);
            $insert->bindValue(':path', $path, SQLITE3_TEXT);
            $insert->bindValue(':name', basename($path), SQLITE3_TEXT);
            $insert->bindValue(':deleted', $deleted ? '2026-07-01 00:00:00' : null, $deleted ? SQLITE3_TEXT : SQLITE3_NULL);
            self::assertNotFalse($insert->execute());
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function rules(): iterable
    {
        foreach (array_keys(self::FOLDERS) as $folder) {
            yield 'is folder ' . $folder => ['eq', [(string) $folder]];
            yield 'is not folder ' . $folder => ['neq', [(string) $folder]];
        }
        yield 'is one of two folders' => ['eq', ['1', '5']];
        yield 'is one of a folder and the folder inside it' => ['eq', ['4', '5']];
        yield 'is none of two folders' => ['neq', ['2', '9']];
        yield 'is no folder that is there' => ['eq', ['99']];
        yield 'is empty' => ['is_null', []];
        yield 'is not empty' => ['is_not_null', []];
    }

    /**
     * The Media Table's count and its rows hold the live files the plain answer names.
     *
     * @param list<string> $values
     */
    #[DataProvider('rules')]
    public function testTheMediaTableShowsTheFilesThePlainAnswerNames(string $operator, array $values): void
    {
        $expected = self::expectedIds($operator, $values, liveOnly: true);
        $state = self::state([['source' => 'file', 'field' => 'library_folder', 'operator' => $operator, 'values' => $values, 'connector' => 'and']]);
        $builder = new MediaTableQueryBuilder();

        self::assertSame(count($expected), $this->rowCount($builder->buildCountQuery($state)));
        self::assertSame($expected, $this->sortedIds($builder->buildDataQuery($state, ['file.filename'])));
    }

    /**
     * The condition answers the plain answer for a file a scan found gone too, which the Media
     * Table never shows but a caller may ask about.
     *
     * @param list<string> $values
     */
    #[DataProvider('rules')]
    public function testTheConditionAnswersThePlainAnswerForEveryFile(string $operator, array $values): void
    {
        $marks = [];
        $bindings = [];
        foreach ($values as $index => $value) {
            $marks[] = ':f' . $index;
            $bindings[':f' . $index] = [$value, SQLITE3_TEXT];
        }
        $sql = match ($operator) {
            'eq' => LibraryOfPathSql::rowLiesInFolders('mf', '(' . implode(', ', $marks) . ')'),
            'neq' => 'NOT ' . LibraryOfPathSql::rowLiesInFolders('mf', '(' . implode(', ', $marks) . ')'),
            'is_null' => LibraryOfPathSql::rowLiesInNoFolder('mf'),
            default => 'NOT ' . LibraryOfPathSql::rowLiesInNoFolder('mf'),
        };

        self::assertSame(
            self::expectedIds($operator, $values, liveOnly: false),
            $this->sortedIds(new BuiltQuery('SELECT mf.id FROM media_files mf WHERE ' . $sql, $bindings)),
        );
    }

    /**
     * The count seeks the folder path index for a folder, and the path index between the
     * folders for no folder, rather than naming the folder of every file in turn.
     */
    public function testTheCountSeeksAnIndexRatherThanReadingEveryFile(): void
    {
        $builder = new MediaTableQueryBuilder();
        $folder = $builder->buildCountQuery(self::state([['source' => 'file', 'field' => 'library_folder', 'operator' => 'eq', 'values' => ['4'], 'connector' => 'and']]));
        $none = $builder->buildCountQuery(self::state([['source' => 'file', 'field' => 'library_folder', 'operator' => 'is_null', 'values' => [], 'connector' => 'and']]));

        self::assertMatchesRegularExpression('/SEARCH media_files USING INDEX idx_media_files_group_dir_sorted \(<expr>>\? AND <expr><\?\)/', $this->plan($folder));
        self::assertMatchesRegularExpression('/SEARCH mf USING (COVERING )?INDEX idx_media_files_path_range \(file_path>\? AND file_path<\?\)/', $this->plan($none));
    }

    /** @return array<int, array{string, bool}> each file by its id: its path, and whether a scan found it gone */
    private static function allFiles(): array
    {
        $files = [];
        foreach (self::PATHS as $index => $path) {
            $files[$index + 1] = [$path, false];
            $files[$index + 101] = [$path, true];
        }

        return $files;
    }

    /**
     * @param list<string> $values
     * @return list<int>
     */
    private static function expectedIds(string $operator, array $values, bool $liveOnly): array
    {
        $ids = [];
        foreach (self::allFiles() as $id => [$path, $deleted]) {
            if ($liveOnly && $deleted) {
                continue;
            }
            $folder = self::expectedFolder($path);
            $in = $folder !== null && in_array((string) $folder, $values, true);
            $keep = match ($operator) {
                'eq' => $in,
                'neq' => !$in,
                'is_null' => $folder === null,
                default => $folder !== null,
            };
            if ($keep) {
                $ids[] = $id;
            }
        }
        sort($ids);

        return $ids;
    }

    /** The plain answer: the longest live folder of a live library that is the path or holds it. */
    private static function expectedFolder(string $path): ?int
    {
        $best = null;
        foreach (self::FOLDERS as $id => $folder) {
            if ($folder['deleted'] || in_array($folder['library'], self::DELETED_LIBRARIES, true)) {
                continue;
            }
            $base = strtolower(rtrim($folder['path'], '/'));
            $lower = strtolower($path);
            $holds = $lower === strtolower($folder['path']) || str_starts_with($lower, $base . '/');
            if ($holds && ($best === null || strlen($folder['path']) > strlen(self::FOLDERS[$best]['path']))) {
                $best = $id;
            }
        }

        return $best;
    }

    /** @param list<array<string, mixed>> $rules */
    private static function state(array $rules): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 500;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $rules;
        $state->directChildrenOnly = false;

        return $state;
    }

    private function rowCount(BuiltQuery $query): int
    {
        $result = $this->runner->fetchScalarInt($query->sql, $query->bindings, 'library folder count', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);

        return $result->getValue();
    }

    /** @return list<int> */
    private function sortedIds(BuiltQuery $query): array
    {
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'library folder rows', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $result->getValue());
        sort($ids);

        return $ids;
    }

    private function plan(BuiltQuery $query): string
    {
        $result = $this->runner->fetchAll('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings, 'library folder plan', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return implode("\n", array_map(static fn(array $row): string => RowCast::string($row['detail'] ?? null), $result->getValue()));
    }
}
