<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Files\LibraryOfPathSql;
use App\Library\Libraries\LibraryPathAffinitySql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Library Folder condition answers what {@see LibraryPathAffinitySql::pathLiesIn()} answers,
 * the rule that decides which library owns a file, for library folders and files made up at
 * random from names that hold `_`, `%`, a space, letters in either case, letters outside ASCII,
 * and trailing slashes, with folders inside folders, files that are a library folder's own path,
 * removed folders, and removed libraries.
 *
 * The plain answer names, for each file, the longest live folder of a live library that holds it,
 * by the same predicate the library affinity uses, and the condition's answer for every folder
 * and for "no folder" must be the same set of files. Two live folders that differ only in the
 * case of their ASCII letters hold the same files, and either may be the one the plain answer names, so
 * the made-up folders never hold such a pair.
 */
final class LibraryFolderConditionPropertyTest extends TestCase
{
    private const array SEGMENTS = ['tv', 'TV', 'tv_a', 'tv-a', 'tvxa', '100%', '100x', 'Kids_HQ', 'kids_hq', 'KidsxHQ', 'été', 'ÉTÉ', 'a b', '_', '%', 'x', 'Show'];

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
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach (range(1, 40) as $seed) {
            yield 'seed ' . $seed => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testTheConditionAnswersTheLibraryAffinityRuleForMadeUpFolders(int $seed): void
    {
        mt_srand($seed);
        $folders = $this->seed();

        $plain = $this->plainFolders();
        foreach (array_keys($folders) as $folder) {
            $expected = array_keys(array_filter($plain, static fn(?int $owner): bool => $owner === $folder));
            self::assertSame($expected, $this->ids(LibraryOfPathSql::rowLiesInFolders('mf', '(' . $folder . ')')), 'seed ' . $seed . ', folder ' . $folders[$folder]);
        }
        $none = array_keys(array_filter($plain, static fn(?int $owner): bool => $owner === null));
        self::assertSame($none, $this->ids(LibraryOfPathSql::rowLiesInNoFolder('mf')), 'seed ' . $seed . ', no folder');
    }

    /**
     * Writes made-up libraries, folders, and files, and answers each folder's path by its id.
     *
     * @return array<int, string>
     */
    private function seed(): array
    {
        $roots = ['/media', 'D:/Media', '/mnt/share'];
        $folders = [];
        $taken = [];
        for ($id = 1; count($folders) < 8; $id++) {
            $base = $folders !== [] && mt_rand(0, 2) === 0
                ? rtrim($folders[array_rand($folders)], '/')
                : $roots[array_rand($roots)];
            $path = $base . '/' . self::segment() . (mt_rand(0, 4) === 0 ? '/' : '');
            // SQLite compares ASCII letters alone without regard to case, so été and ÉTÉ are two
            // folders while tv and TV would be one.
            $key = strtolower(rtrim($path, '/'));
            if (isset($taken[$key])) {
                continue;
            }
            $taken[$key] = true;
            $folders[$id] = $path;
        }

        $libraries = [];
        foreach ($folders as $id => $path) {
            $library = mt_rand(1, 4);
            $libraries[$library] = true;
            $this->exec('INSERT INTO library_paths (id, library_id, path, deleted_at) VALUES (:id, :library, :path, :deleted)', [
                ':id' => [$id, SQLITE3_INTEGER],
                ':library' => [$library, SQLITE3_INTEGER],
                ':path' => [$path, SQLITE3_TEXT],
                ':deleted' => mt_rand(0, 6) === 0 ? ['2026-01-01', SQLITE3_TEXT] : [null, SQLITE3_NULL],
            ]);
        }
        foreach (array_keys($libraries) as $library) {
            $this->exec('INSERT INTO libraries (id, name, deleted_at) VALUES (:id, :name, :deleted)', [
                ':id' => [$library, SQLITE3_INTEGER],
                ':name' => ['Library ' . $library, SQLITE3_TEXT],
                ':deleted' => mt_rand(0, 7) === 0 ? ['2026-01-01', SQLITE3_TEXT] : [null, SQLITE3_NULL],
            ]);
        }

        for ($file = 1; $file <= 160; $file++) {
            $this->exec(
                "INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                 VALUES (:id, 1, :path, :name, 'mkv', 1, 1780000000, '2026-06-01 00:00:00', NULL)",
                [':id' => [$file, SQLITE3_INTEGER], ':path' => [$path = self::filePath($folders, $roots), SQLITE3_TEXT], ':name' => [basename($path), SQLITE3_TEXT]],
            );
        }

        return $folders;
    }

    /**
     * A file under a folder, at the folder's own path, which a file's path never writes with a
     * trailing slash, under a folder whose name only starts with the folder's, under a sibling
     * whose name differs in its last character, or in another case.
     *
     * @param array<int, string> $folders
     * @param list<string> $roots
     */
    private static function filePath(array $folders, array $roots): string
    {
        $folder = $folders[array_rand($folders)];
        $trimmed = rtrim($folder, '/');
        $path = match (mt_rand(0, 6)) {
            0, 1 => $trimmed,
            2 => $trimmed . '/' . self::segment() . '/' . self::segment() . '.mkv',
            3 => $trimmed . self::segment() . '/S01E01.mkv',
            4 => substr($trimmed, 0, -1) . (['_', '%', 'x', 'X'][mt_rand(0, 3)]) . '/S01E01.mkv',
            5 => $roots[array_rand($roots)] . '/' . self::segment() . '/S01E01.mkv',
            default => $trimmed . '/S01E01.mkv',
        };

        return mt_rand(0, 3) === 0 ? (mt_rand(0, 1) === 0 ? strtoupper($path) : strtolower($path)) : $path;
    }

    private static function segment(): string
    {
        return self::SEGMENTS[mt_rand(0, count(self::SEGMENTS) - 1)];
    }

    /**
     * Each file's folder by the library affinity's own predicate: the longest live folder of a
     * live library that holds it, or null.
     *
     * @return array<int, int|null>
     */
    private function plainFolders(): array
    {
        $sql = 'SELECT mf.id, (
                    SELECT lp.id FROM library_paths lp INNER JOIN libraries l ON l.id = lp.library_id
                     WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL AND ' . LibraryPathAffinitySql::pathLiesIn('mf.file_path') . '
                     ORDER BY length(lp.path) DESC LIMIT 1
                ) AS folder
                FROM media_files mf ORDER BY mf.id LIMIT 1000';
        $rows = $this->runner->fetchAll($sql, [], 'plain folders', 'Test');
        self::assertTrue($rows->isSuccess(), $rows->getMessage());
        $folders = [];
        foreach ($rows->getValue() as $row) {
            $folders[RowCast::int($row['id'] ?? null)] = $row['folder'] === null ? null : RowCast::int($row['folder']);
        }

        return $folders;
    }

    /** @return list<int> */
    private function ids(string $condition): array
    {
        $rows = $this->runner->fetchAll('SELECT mf.id FROM media_files mf WHERE ' . $condition . ' ORDER BY mf.id LIMIT 1000', [], 'condition', 'Test');
        self::assertTrue($rows->isSuccess(), $rows->getMessage());

        return array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows->getValue());
    }

    /** @param array<string, array{0: mixed, 1: int}> $bindings */
    private function exec(string $sql, array $bindings): void
    {
        $statement = $this->db->prepare($sql);
        self::assertNotFalse($statement);
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        self::assertNotFalse($statement->execute());
    }
}
