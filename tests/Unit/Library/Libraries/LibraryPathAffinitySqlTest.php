<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;
use App\Core\Utils\Cast;
use App\Library\Libraries\LibraryPathAffinitySql;
use PHPUnit\Framework\TestCase;
use SQLite3;

/**
 * Covers {@see LibraryPathAffinitySql::resolvedLibraryIdSubquery}. The single source of
 * truth for "which library owns this path?". The fragment is a correlated scalar subquery,
 * so it is tested by *executing* it against a real (minimal) SQLite schema rather than
 * snapshotting its text: that pins the load-bearing behavior. Longest active path wins,
 * soft-deleted paths and libraries are excluded, all three path-match forms resolve, and a
 * sibling directory sharing a name prefix is never a false match.
 */
final class LibraryPathAffinitySqlTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("CREATE TABLE libraries (id INTEGER PRIMARY KEY, kind TEXT NOT NULL DEFAULT 'library', deleted_at TEXT)");
        $this->db->exec('CREATE TABLE library_paths (
            id INTEGER PRIMARY KEY,
            library_id INTEGER NOT NULL,
            path TEXT NOT NULL,
            deleted_at TEXT
        )');

        $this->library(1, deleted: false);
        $this->library(2, deleted: false);
        $this->library(3, deleted: true);   // whole library soft-deleted

        $this->libraryPath(1, '/media/movies');
        $this->libraryPath(2, '/media/movies/action');       // longer, nested under library 1's path
        $this->libraryPath(3, '/media/tv');                  // active path, but its library is deleted
        $this->libraryPath(1, '/media/gone', deleted: true); // soft-deleted path row
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    // longest-match resolution

    public function testResolvesToTheLongestMatchingActivePath(): void
    {
        // The file lives under both '/media/movies' and '/media/movies/action';
        // ORDER BY length(path) DESC must pick the more specific library (2).
        self::assertSame(2, $this->resolve('/media/movies/action/Film/Film.mkv'));
    }

    public function testAFileOnlyUnderTheParentPathResolvesToTheParentLibrary(): void
    {
        self::assertSame(1, $this->resolve('/media/movies/Comedy/Film.mkv'));
    }

    // the three match forms

    public function testExactPathEqualityMatches(): void
    {
        self::assertSame(1, $this->resolve('/media/movies'));
    }

    public function testTrailingSlashFormMatches(): void
    {
        // fileColumn = rtrim(path,'/') || '/'. The "path itself, with a trailing slash".
        self::assertSame(1, $this->resolve('/media/movies/'));
    }

    public function testDescendantLikeFormMatches(): void
    {
        self::assertSame(1, $this->resolve('/media/movies/anything/deep.mkv'));
    }

    // exclusions

    public function testPathsOfASoftDeletedLibraryAreExcluded(): void
    {
        // '/media/tv' is an active library_paths row, but library 3 is deleted.
        self::assertNull($this->resolve('/media/tv/Show/ep.mkv'));
    }

    public function testSoftDeletedPathRowsAreExcluded(): void
    {
        self::assertNull($this->resolve('/media/gone/orphan.mkv'));
    }

    public function testNoMatchResolvesToNull(): void
    {
        self::assertNull($this->resolve('/somewhere/else/x.mkv'));
    }

    public function testASiblingSharingANamePrefixIsNotAMatch(): void
    {
        // '/media/movies2' must not be captured by '/media/movies'. The LIKE form
        // appends a trailing slash ('/media/movies/%'), so the segment boundary holds.
        self::assertNull($this->resolve('/media/movies2/Film.mkv'));
    }

    // unclaimed files: the gap prefilter plus the subquery

    /**
     * The gaps between library paths are a byte-wise prefilter, so they must never drop a row
     * the subquery leaves unresolved. `/media/movies-hq/` sorts before `/media/movies/`,
     * because `-` is below `/`, so a gap list ordered by path rather than by range start
     * swallows a whole library. The upper-case row is claimed only by the subquery's
     * case-insensitive match.
     */
    public function testUnclaimedFilesAreExactlyTheRowsTheSubqueryLeavesUnresolved(): void
    {
        $this->library(4, deleted: false);
        $this->libraryPath(4, '/media/movies-hq/');
        $paths = [
            '/a/before-every-library.mkv',
            '/media/gone/orphan.mkv',
            '/media/movies',
            '/media/movies-hq/Film/Film.mkv',
            '/media/movies/Comedy/Film.mkv',
            '/media/movies/action/Film/Film.mkv',
            '/media/movies2/Film.mkv',
            '/MEDIA/MOVIES/Upper.mkv',
            '/media/tv/Show/ep.mkv',
            'C:/after-every-library.mkv',
        ];
        $this->createMediaFiles();
        foreach ($paths as $path) {
            $this->mediaFile($path);
        }

        $expected = array_values(array_filter($paths, fn(string $path): bool => $this->resolve($path) === null));
        sort($expected);

        self::assertSame(
            ['/a/before-every-library.mkv', '/media/gone/orphan.mkv', '/media/movies2/Film.mkv', '/media/tv/Show/ep.mkv', 'C:/after-every-library.mkv'],
            $expected,
        );
        self::assertSame($expected, $this->unclaimedPaths(false));
    }

    /**
     * A work folder's files belong to it. The affinity gives them its id, which is what
     * `purgeByLibrary()` reads when the work folder is removed, and the orphan count and
     * "Purge orphaned files" leave them alone. Neither query reads `kind`, and this is what
     * breaks if one starts to.
     */
    public function testAWorkFoldersFilesAreClaimedByIt(): void
    {
        $this->library(4, deleted: false);
        $this->db->exec("UPDATE libraries SET kind = 'work_folder' WHERE id = 4");
        $this->libraryPath(4, '/downloads');
        $this->createMediaFiles();
        $this->mediaFile('/downloads/Release/clip.en.srt');
        $this->mediaFile('/elsewhere/orphan.mkv');

        self::assertSame(4, $this->resolve('/downloads/Release/clip.en.srt'));
        self::assertSame(['/elsewhere/orphan.mkv'], $this->unclaimedPaths(true));
    }

    public function testTheLiveReadLeavesSoftDeletedRowsOut(): void
    {
        $this->createMediaFiles();
        $this->mediaFile('/media/movies2/Live.mkv');
        $this->mediaFile('/media/movies2/Deleted.mkv', deleted: true);

        self::assertSame(['/media/movies2/Deleted.mkv', '/media/movies2/Live.mkv'], $this->unclaimedPaths(false));
        self::assertSame(['/media/movies2/Live.mkv'], $this->unclaimedPaths(true));
    }

    /** No active library path means no gap to join, so nothing reads as unclaimed. */
    public function testWithNoActiveLibraryPathNothingIsUnclaimed(): void
    {
        $this->db->exec('UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP');
        $this->createMediaFiles();
        $this->mediaFile('/media/movies2/Film.mkv');

        self::assertSame([], $this->unclaimedPaths(false));
    }

    // a library's rows: its ranges, the gaps, and the subquery as the check

    /**
     * The read of a library's rows takes exactly the rows the subquery resolves to it, in each
     * case where a byte-wise range and the case-insensitive subquery could part: a path nested in
     * another library's path, a parent path another library holds, a spelling of a library path
     * in another case, two libraries whose paths differ only in case, rows in the gaps, and the
     * paths of a deleted library or a deleted path.
     */
    public function testALibrarysRowsAreExactlyTheRowsTheSubqueryGivesIt(): void
    {
        $this->library(4, deleted: false);
        $this->library(5, deleted: false);
        $this->library(6, deleted: false);
        $this->libraryPath(4, '/media/movies-hq/');
        $this->libraryPath(5, '/Media/Shows');
        $this->libraryPath(6, '/media/shows/Kids');
        $this->libraryPath(4, '/media/Music');
        $this->libraryPath(6, '/media/MUSIC');
        $paths = [
            '/a/before-every-library.mkv',
            '/media/gone/orphan.mkv',
            '/media/movies',
            '/media/movies/',
            '/media/movies-hq/Film/Film.mkv',
            '/media/movies/Comedy/Film.mkv',
            '/media/movies/action/Film/Film.mkv',
            '/media/movies/ACTION/Film/Upper.mkv',
            '/media/movies2/Film.mkv',
            '/MEDIA/MOVIES/Upper.mkv',
            '/MEDIA/MOVIES/action/Nested.mkv',
            '/media/tv/Show/ep.mkv',
            '/Media/Shows/A/1.mkv',
            '/media/shows/A/lower.mkv',
            '/Media/Shows/Kids/B/2.mkv',
            '/media/shows/kids/B/3.mkv',
            '/media/shows/Kids/B/4.mkv',
            '/media/Music/Artist/1.flac',
            '/media/MUSIC/Artist/2.flac',
            '/media/music/Artist/3.flac',
            'C:/after-every-library.mkv',
        ];
        $this->createMediaFiles();
        foreach ($paths as $path) {
            $this->mediaFile($path, deleted: str_contains($path, 'Upper'));
        }

        foreach ([1, 2, 3, 4, 5, 6, 7] as $libraryId) {
            self::assertSame($this->resolvedRows($libraryId), $this->libraryRows($libraryId), 'Library ' . $libraryId);
        }
        self::assertContains('/MEDIA/MOVIES/Upper.mkv', $this->libraryRows(1), 'A row in a gap is claimed in another case.');
        self::assertContains('/media/movies/ACTION/Film/Upper.mkv', $this->libraryRows(2), 'A row under a parent path is claimed by the nested library in another case.');
        self::assertSame([], $this->libraryRows(3), 'A deleted library holds no row.');
    }

    /**
     * Random paths and random library paths, with segments in either case, nested and not,
     * give each library the rows the subquery gives it.
     */
    public function testRandomLibrariesGetTheRowsTheSubqueryGivesThem(): void
    {
        $segments = ['a', 'A', 'ab', 'AB', 'b', 'B', 'a-b', 'a_b', 'a b'];
        mt_srand(20261207);
        for ($round = 0; $round < 30; $round++) {
            $this->db->exec('DELETE FROM library_paths');
            $this->db->exec('DELETE FROM libraries');
            $this->db->exec('DROP TABLE IF EXISTS media_files');
            $this->createMediaFiles();
            $randomPath = static function (int $depth) use ($segments): string {
                $path = '';
                for ($i = 0; $i < $depth; $i++) {
                    $path .= '/' . $segments[mt_rand(0, count($segments) - 1)];
                }

                return $path;
            };
            for ($libraryId = 1; $libraryId <= 4; $libraryId++) {
                $this->library($libraryId, deleted: mt_rand(0, 9) === 0);
                for ($p = mt_rand(1, 3); $p > 0; $p--) {
                    $this->libraryPath($libraryId, $randomPath(mt_rand(1, 3)), deleted: mt_rand(0, 9) === 0);
                }
            }
            for ($file = 0; $file < 60; $file++) {
                $this->mediaFile($randomPath(mt_rand(1, 4)) . '/f' . $file . '.mkv', deleted: mt_rand(0, 3) === 0);
            }

            for ($libraryId = 1; $libraryId <= 4; $libraryId++) {
                self::assertSame($this->resolvedRows($libraryId), $this->libraryRows($libraryId), 'Round ' . $round . ', library ' . $libraryId);
            }
        }
    }

    /**
     * The read seeks the path index for the library's ranges and the gaps, and resolves no row
     * of the table outside them, which is what made the staging of a purge read every file of
     * the database.
     */
    public function testALibrarysRowsAreReadFromThePathIndex(): void
    {
        $this->createMediaFiles();
        $plan = $this->db->query('EXPLAIN QUERY PLAN ' . LibraryPathAffinitySql::libraryRowIdsSql('media_files', 'file_path', 'idx_media_files_path_range'));
        self::assertNotFalse($plan);
        $details = [];
        while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = Cast::toString($row['detail']);
        }
        $text = implode("\n", $details);

        self::assertSame(2, substr_count($text, 'SEARCH r USING COVERING INDEX idx_media_files_path_range'), $text);
        self::assertStringNotContainsString('SCAN r', $text, $text);
    }

    // helpers

    private function createMediaFiles(): void
    {
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL, deleted_at TEXT)');
        $this->db->exec('CREATE INDEX idx_media_files_path_range ON media_files(file_path)');
    }

    private function mediaFile(string $path, bool $deleted = false): void
    {
        $stmt = $this->db->prepare('INSERT INTO media_files (file_path, deleted_at) VALUES (:path, :del)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':del', $deleted ? '2026-01-01 00:00:00' : null, $deleted ? SQLITE3_TEXT : SQLITE3_NULL);
        $stmt->execute();
    }

    /** @return list<string> The unclaimed paths, sorted. */
    private function unclaimedPaths(bool $liveOnly): array
    {
        $result = $this->db->query(
            LibraryPathAffinitySql::unclaimedFilesCte()
            . ' SELECT mf.file_path AS p '
            . LibraryPathAffinitySql::unclaimedFilesSource($liveOnly),
        );
        self::assertNotFalse($result);
        $paths = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = Cast::toString($row['p']);
        }
        sort($paths);

        return $paths;
    }

    /** @return list<string> The paths of the rows the library's read takes, sorted. */
    private function libraryRows(int $libraryId): array
    {
        $statement = $this->db->prepare(
            'SELECT mf.file_path AS p FROM media_files mf WHERE mf.id IN ('
            . LibraryPathAffinitySql::libraryRowIdsSql('media_files', 'file_path', 'idx_media_files_path_range') . ')',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':library_id', $libraryId, SQLITE3_INTEGER);

        return $this->sortedPaths($statement);
    }

    /** @return list<string> The paths of the rows the subquery resolves to the library, sorted. */
    private function resolvedRows(int $libraryId): array
    {
        $statement = $this->db->prepare(
            'SELECT mf.file_path AS p FROM media_files mf WHERE '
            . LibraryPathAffinitySql::resolvedLibraryIdSubquery('mf.file_path') . ' = :library_id',
        );
        self::assertNotFalse($statement);
        $statement->bindValue(':library_id', $libraryId, SQLITE3_INTEGER);

        return $this->sortedPaths($statement);
    }

    /** @return list<string> */
    private function sortedPaths(SqliteStatement $statement): array
    {
        $result = $statement->execute();
        self::assertNotFalse($result);
        $paths = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = Cast::toString($row['p']);
        }
        sort($paths);

        return $paths;
    }

    private function library(int $id, bool $deleted): void
    {
        $this->db->exec(sprintf(
            'INSERT INTO libraries (id, deleted_at) VALUES (%d, %s)',
            $id,
            $deleted ? 'CURRENT_TIMESTAMP' : 'NULL',
        ));
    }

    private function libraryPath(int $libraryId, string $path, bool $deleted = false): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO library_paths (library_id, path, deleted_at) VALUES (:lib, :path, :del)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':lib', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':del', $deleted ? '2026-01-01 00:00:00' : null, $deleted ? SQLITE3_TEXT : SQLITE3_NULL);
        $stmt->execute();
    }

    /**
     * Runs the affinity subquery with $filePath standing in for the correlated file column,
     * returning the resolved library id (or null when nothing matches).
     */
    private function resolve(string $filePath): ?int
    {
        $literal = "'" . SQLite3::escapeString($filePath) . "'";
        $sql = 'SELECT ' . LibraryPathAffinitySql::resolvedLibraryIdSubquery($literal) . ' AS lib';

        $result = $this->db->querySingle($sql);
        if ($result === null) {
            return null;
        }
        self::assertIsInt($result);

        return $result;
    }
}
