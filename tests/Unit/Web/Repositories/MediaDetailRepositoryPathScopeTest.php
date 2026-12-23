<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\MediaDetailRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Behavior of `pathExistsInDatabase()`, which decides whether the folder page
 * shows a library folder at all.
 *
 * It used to be one statement: `media_files LEFT JOIN media_items LEFT JOIN
 * media_titles` filtered by four ORs across `mf.file_path` and `mt.title_path`.
 * None of the four could use an index (LIKE is case-insensitive by default and
 * both path b-trees are BINARY), so it walked every live file row and resolved
 * both joins for each. 226 ms per folder-page load on the live library. It is
 * now two short-circuiting probes, each driving from its own table's path index.
 *
 * The split has to preserve one thing that is easy to lose. Both halves still require a live
 * file. `path_exists = false` is what makes the detail panel auto-queue a scoped scan, so a
 * folder whose rows are all soft-deleted must keep reading as absent. The title probe therefore
 * joins down to `media_files` rather than asking `media_titles` alone, even though a title row
 * is durable identity that outlives its files (docs/MEDIA_IDENTITY.md). Verified against the
 * live library: 329 real scopes, old form against new, zero divergence.
 *
 * These tests pin that requirement from both sides, plus the case the join was
 * there for (a title whose live file sits somewhere else entirely) and the prefix
 * boundary the half-open range replaced LIKE with.
 *
 * The query plan itself is pinned separately by
 * {@see \Tests\Unit\Core\Database\MediaFilesScopeQueryPlanTest}.
 */
final class MediaDetailRepositoryPathScopeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('mtr-pathscope');

        $this->db = $this->createMainDatabase()->getDb();
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY AUTOINCREMENT, title_path TEXT)');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER, part_number INTEGER NOT NULL DEFAULT 1)');
        $this->db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER, file_path TEXT, filename TEXT,
            file_extension TEXT, file_size INTEGER DEFAULT 0, file_mtime INTEGER DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP, deleted_at TEXT, deleted_reason TEXT
        )');
        // Both statements name an index with INDEXED BY, so both must exist here
        // or they will not even prepare.
        $this->db->exec('CREATE INDEX idx_media_files_path_range ON media_files(file_path)');
        $this->db->exec('CREATE INDEX idx_media_titles_title_path ON media_titles(title_path)');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testAFolderHoldingLiveFilesExists(): void
    {
        $this->givenFile(1, '/media/Movies/Heat (1995)/heat.mkv');

        $this->assertSame(true, $this->exists('/media/Movies/Heat (1995)'));
        $this->assertSame(true, $this->exists('/media/Movies'), 'an ancestor folder must match too');
    }

    public function testTheFilePathItselfExists(): void
    {
        $this->givenFile(1, '/media/Movies/Heat (1995)/heat.mkv');

        $this->assertSame(true, $this->exists('/media/Movies/Heat (1995)/heat.mkv'));
    }

    /**
     * The reason the statement joins at all: the title's path can differ from
     * where its files sit, and the title's path is the one the folder page asks
     * about. A "seek media_files, done" rewrite silently loses this.
     */
    public function testATitleWhoseLiveFileSitsElsewhereStillExists(): void
    {
        $this->givenTitleWithFile(1, '/media/Series/Dark (2017)', 1, '/elsewhere/pool/ep.mkv');

        $this->assertSame(true, $this->exists('/media/Series/Dark (2017)'));
        $this->assertSame(true, $this->exists('/media/Series'), 'the title path is matched as a prefix as well');
    }

    /**
     * A title row is durable identity and outlives its files, but this probe is
     * not asking about identity. `path_exists = false` is what makes the detail
     * panel auto-queue a scoped scan. A folder whose rows are all soft-deleted
     * has to keep reading as absent, or a folder refilled on disk outside the app
     * would never be rescanned. So both halves require a live file.
     */
    public function testATitleWhoseFilesAreAllSoftDeletedDoesNotExist(): void
    {
        $this->givenTitleWithFile(1, '/media/Movies/Gone (2001)', 1, '/media/Movies/Gone (2001)/gone.mkv');
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00' WHERE id = 1");

        $this->assertSame(false, $this->exists('/media/Movies/Gone (2001)'));
    }

    public function testATitleWithNoFileRowsAtAllDoesNotExist(): void
    {
        $this->db->exec("INSERT INTO media_titles (id, title_path) VALUES (1, '/media/Series/Orphan (2019)')");

        $this->assertSame(false, $this->exists('/media/Series/Orphan (2019)'));
    }

    /**
     * The half-open range is `>= 'dir/'` and `< 'dir0'` ('0' being '/' + 1), so a
     * sibling folder whose name merely starts with the same characters is outside
     * it. `LIKE 'dir%'` would have swept it in; `LIKE 'dir/%'` would not, and this
     * pins that the range kept the stricter meaning.
     */
    public function testASiblingSharingAPrefixDoesNotCount(): void
    {
        $this->givenTitleWithFile(1, '/media/Movies/Heat (1995) Extras', 1, '/media/Movies/Heat (1995) Extras/bonus.mkv');

        $this->assertSame(false, $this->exists('/media/Movies/Heat (1995)'));
    }

    public function testAnUnknownPathDoesNotExist(): void
    {
        $this->givenFile(1, '/media/Movies/Heat (1995)/heat.mkv');

        $this->assertSame(false, $this->exists('/media/Music'));
    }

    public function testAnEmptyPathDoesNotExist(): void
    {
        $this->givenFile(1, '/media/Movies/Heat (1995)/heat.mkv');

        $this->assertSame(false, $this->exists('   '));
    }

    /**
     * A trailing slash and Windows separators both reach the same normalized
     * scope. The folder page's path comes from a URL, not from the database.
     */
    public function testThePathIsNormalizedBeforeItIsMatched(): void
    {
        $this->givenFile(1, '/media/Movies/Heat (1995)/heat.mkv');

        $this->assertSame(true, $this->exists('/media/Movies/Heat (1995)/'));
        // On Linux and macOS a backslash is part of a name, so this path is another one there.
        $this->assertSame(DIRECTORY_SEPARATOR === '\\', $this->exists('\\media\\Movies\\Heat (1995)'));
    }

    /**
     * A `_` is a LIKE wildcard, and the old statement carried an ESCAPE clause to
     * neutralize it. Range bounds are compared byte-wise, so there is nothing to
     * escape. But the corner still has to come out right.
     */
    public function testAnUnderscoreInThePathIsNotAWildcard(): void
    {
        $this->givenFile(1, '/media/Movies/A_B/film.mkv');

        $this->assertSame(true, $this->exists('/media/Movies/A_B'));
        $this->assertSame(false, $this->exists('/media/Movies/AxB'));
    }

    private function exists(string $path): bool
    {
        $result = $this->makeRepo()->pathExistsInDatabase($path);
        $this->assertTrue($result->isSuccess(), $result->getMessage());

        return ($result->getValue()['exists'] ?? null) === true;
    }

    /**
     * A title at `$titlePath` whose one live file sits at `$filePath`. The two
     * are independent on purpose, because that is what the title probe exists for.
     */
    private function givenTitleWithFile(int $titleId, string $titlePath, int $fileId, string $filePath): void
    {
        $stmt = $this->db->prepare('INSERT INTO media_titles (id, title_path) VALUES (:id, :path)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $titleId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $titlePath, SQLITE3_TEXT);
        $stmt->execute();

        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES ({$titleId}, {$titleId})");
        $this->givenFile($fileId, $filePath, mediaItemId: $titleId);
    }

    private function givenFile(int $id, string $path, ?string $deletedAt = null, ?int $mediaItemId = null): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, deleted_at)
             VALUES (:id, :item, :path, :name, :ext, :deleted)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':item', $mediaItemId, $mediaItemId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':deleted', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->execute();
    }

    private function makeRepo(): MediaDetailRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new MediaDetailRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $libraryDb,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
