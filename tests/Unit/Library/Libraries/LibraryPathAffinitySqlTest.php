<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Core\Database\SqliteConnection;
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
