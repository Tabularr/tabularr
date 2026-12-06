<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\Cast;
use App\Library\Files\LibraryOfPathSql;
use App\Library\Libraries\LibraryPathAffinitySql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds every SQL answer to "which library folder holds this path" against a plain PHP answer:
 * the longest live folder of a live library that is the path itself or a folder above it, with
 * ASCII letters compared without regard to case, as SQLite's NOCASE compares them.
 *
 * The library paths hold the characters a `LIKE` pattern reads as wildcards, `_` and `%`, beside
 * folders of the same length that differ only there, because a folder named `tv_a` is a name and
 * never a pattern that also takes in `tv-a`, and a library whose files resolve to another library
 * shows them under that library and loses them when that library is purged.
 */
final class LibraryOfPathSqlTest extends TestCase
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

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $this->db->exec('CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT)');
        foreach (array_unique(array_column(self::FOLDERS, 'library')) as $library) {
            $this->db->exec(sprintf('INSERT INTO libraries (id, deleted_at) VALUES (%d, %s)', $library, in_array($library, self::DELETED_LIBRARIES, true) ? "'2026-01-01'" : 'NULL'));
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
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string}> */
    public static function paths(): iterable
    {
        foreach ([
            '/media/tv_a/Show/S01E01.mkv',
            '/media/tv-a/Show/S01E01.mkv',
            '/media/tvxa/Show/S01E01.mkv',
            '/media/TV-A/Show/S01E01.mkv',
            '/media/tv_a',
            '/media/tv-a/',
            '/media/100%/Film.mkv',
            '/media/100x/Film.mkv',
            '/media/100/Film.mkv',
            '/media/movies/Film.mkv',
            '/media/movies/Kids_HQ/Film.mkv',
            '/media/movies/KidsxHQ/Film.mkv',
            '/media/movies/kids_hq/Film.mkv',
            '/media/Kids/Film.mkv',
            '/media/gone_/Film.mkv',
            '/media/gonex/Film.mkv',
            '/media/deleted-library/Film.mkv',
            'D:/Media/TV_Shows/Show/S01E01.mkv',
            'D:/Media/TV Shows/Show/S01E01.mkv',
            'D:/Media/TV-Shows/Show/S01E01.mkv',
            '/elsewhere/Film.mkv',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('paths')]
    public function testEveryAnswerNamesTheFolderThePathLiesIn(string $path): void
    {
        $folder = self::expectedFolder($path);
        $library = $folder === null ? null : self::FOLDERS[$folder]['library'];

        self::assertSame($library, $this->answer(LibraryOfPathSql::libraryIdOf(':path'), $path), 'libraryIdOf');
        self::assertSame($folder === null ? null : (string) $folder, $this->answer(LibraryOfPathSql::libraryFolderIdOf(':path'), $path), 'libraryFolderIdOf');
        self::assertSame($folder === null ? null : self::FOLDERS[$folder]['path'], $this->answer(LibraryOfPathSql::libraryFolderPathOf(':path'), $path), 'libraryFolderPathOf');
        self::assertSame($library, $this->answer(LibraryPathAffinitySql::resolvedLibraryIdSubquery(':path'), $path), 'resolvedLibraryIdSubquery');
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
            $holds = $lower === strtolower($folder['path']) || $lower === $base . '/' || str_starts_with($lower, $base . '/');
            if ($holds && ($best === null || strlen($folder['path']) > strlen(self::FOLDERS[$best]['path']))) {
                $best = $id;
            }
        }

        return $best;
    }

    private function answer(string $subquery, string $path): int|string|null
    {
        $select = $this->db->prepare('SELECT ' . $subquery . ' AS answer');
        self::assertNotFalse($select);
        $select->bindValue(':path', $path, SQLITE3_TEXT);
        $result = $select->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);
        $answer = $row['answer'] ?? null;

        return is_int($answer) || $answer === null ? $answer : Cast::toString($answer);
    }
}
