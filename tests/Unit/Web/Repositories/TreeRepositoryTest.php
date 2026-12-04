<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Repositories\TreeRepository;
use PHPUnit\Framework\TestCase;

final class TreeRepositoryTest extends TestCase
{
    private function createInMemoryDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                filename TEXT NOT NULL,
                file_path TEXT NOT NULL,
                file_extension TEXT NOT NULL DEFAULT \'\',
                file_size INTEGER NOT NULL DEFAULT 0,
                file_mtime INTEGER NOT NULL DEFAULT 0,
                library_id INTEGER NOT NULL DEFAULT 1,
                media_item_id INTEGER,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                deleted_at TEXT,
                directory TEXT GENERATED ALWAYS AS (COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), \'\') COLLATE NOCASE) VIRTUAL
            )',
        );
        // Mirrors the production index (see SchemaMigrator::createMediaFilesIndexes()) that
        // buildSubfolderStructureQuery forces via INDEXED BY. Without it, prepare() fails
        // with "no such index" and every fetchSubfolders() call returns a databaseFailure.
        $db->exec(
            'CREATE INDEX idx_media_files_sort_group_file_extension
             ON media_files(directory, file_extension COLLATE NOCASE, id DESC)
             WHERE deleted_at IS NULL',
        );
        return $db;
    }

    private function makeRepo(SqliteConnection $db): TreeRepository
    {
        $logger = self::createStub(LoggerInterface::class);

        $libraryDb = self::createStub(\App\Core\Database\MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($db);

        return new TreeRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $libraryDb,
            new \App\Core\Database\SqliteRunnerFactory(),
            new FolderGroupQueryBuilder(),
            $logger,
        );
    }

    private function insertFile(SqliteConnection $db, string $path, string $filename, string $ext = 'mkv', int $libraryId = 1): void
    {
        $stmt = $db->prepare(
            'INSERT INTO media_files (filename, file_path, file_extension, file_size, file_mtime, library_id)
             VALUES (:fn, :fp, :fe, 1000, 0, :lid)',
        );
        self::assertNotFalse($stmt, 'Failed to prepare insertFile statement');
        $stmt->bindValue(':fn', $filename, SQLITE3_TEXT);
        $stmt->bindValue(':fp', $path, SQLITE3_TEXT);
        $stmt->bindValue(':fe', $ext, SQLITE3_TEXT);
        $stmt->bindValue(':lid', $libraryId, SQLITE3_INTEGER);
        $stmt->execute();
    }

    // -------------------------------------------------------------------------
    // Subfolder listing
    // -------------------------------------------------------------------------

    public function testFetchSubfoldersReturnsImmediateSubfoldersOnly(): void
    {
        $db = $this->createInMemoryDb();

        // /movies/Action/Movie.mkv to Action is a subfolder of /movies
        // /movies/Action/Sub/Movie2.mkv to Sub is a sub-subfolder (should be grouped under Action)
        // /movies/Comedy/Movie3.mkv to Comedy is a subfolder of /movies
        // /movies/Movie4.mkv to direct file, not a folder
        $this->insertFile($db, '/movies/Action/Movie.mkv', 'Movie.mkv');
        $this->insertFile($db, '/movies/Action/Movie2.mkv', 'Movie2.mkv');
        $this->insertFile($db, '/movies/Action/Sub/Movie3.mkv', 'Movie3.mkv');
        $this->insertFile($db, '/movies/Comedy/Movie4.mkv', 'Movie4.mkv');
        $this->insertFile($db, '/movies/Movie5.mkv', 'Movie5.mkv');

        $repo = $this->makeRepo($db);
        $result = $repo->fetchSubfolders('/movies', null, 2, []);

        self::assertTrue($result->isSuccess());
        $rows = $result->getValue();
        self::assertIsArray($rows);

        // Only folders: Action and Comedy
        $folders = array_filter($rows, fn(array $r) => $r['type'] === 'folder');
        self::assertCount(2, $folders);

        $folderNames = array_map(fn(array $r) => $r['item_name'], $folders);
        sort($folderNames);
        self::assertSame(['Action', 'Comedy'], $folderNames);
    }

    /** Natural sorting orders the folders by the numbers in their names, as it orders the files. */
    public function testNaturalSortingOrdersSubfoldersByTheNumbersInTheirNames(): void
    {
        $db = $this->createInMemoryDb();
        foreach (['Season 10', 'Season 2', 'season 1', 'Season 9'] as $season) {
            $this->insertFile($db, '/tv/Show/' . $season . '/e.mkv', 'e.mkv');
        }
        $names = fn(bool $naturalSort): array => array_column(
            $this->makeRepo($db)->fetchSubfolders('/tv/Show', null, 2, [], $naturalSort)->getValue(),
            'item_name',
        );

        self::assertSame(['season 1', 'Season 10', 'Season 2', 'Season 9'], $names(false));
        self::assertSame(['season 1', 'Season 2', 'Season 9', 'Season 10'], $names(true));
    }

    public function testFetchSubfoldersEmptyWhenNoChildren(): void
    {
        $db = $this->createInMemoryDb();

        // Only direct files, no subfolders
        $this->insertFile($db, '/empty/file1.mkv', 'file1.mkv');
        $this->insertFile($db, '/empty/file2.mkv', 'file2.mkv');

        $repo = $this->makeRepo($db);
        $result = $repo->fetchSubfolders('/empty', null, 2, []);

        self::assertTrue($result->isSuccess());
        $rows = $result->getValue();
        self::assertCount(0, $rows);
    }

    public function testFetchSubfoldersKeepsParentsOfMatchingNestedFiles(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertFile($db, '/anime/Show/Season 01/Episode 01.mkv', 'Episode 01.mkv');
        $this->insertFile($db, '/anime/Show/Season 02/Episode 02.mkv', 'Episode 02.mkv');
        $this->insertFile($db, '/anime/Show/Trailer.mp4', 'Trailer.mp4', 'mp4');
        $this->insertFile($db, '/anime/Other/Season 01/Episode 01.mp4', 'Episode 01.mp4', 'mp4');

        $rules = [[
            'source' => 'file',
            'field' => 'file_extension',
            'operator' => 'eq',
            'values' => ['mkv'],
            'enabled' => true,
        ]];
        $result = $this->makeRepo($db)->fetchSubfolders('/anime', [1], 2, $rules);

        self::assertTrue($result->isSuccess());
        $rows = $result->getValue();
        self::assertCount(1, $rows);
        self::assertSame('Show', $rows[0]['item_name']);
        self::assertSame('/anime/Show', $rows[0]['full_path']);
        self::assertSame('/anime', $rows[0]['parent_path']);
        self::assertSame(2, $rows[0]['depth']);
    }

    public function testFetchSubfoldersRespectsLibraryFilter(): void
    {
        $db = $this->createInMemoryDb();

        // Library 1: /lib1/FolderA/file.mkv
        $this->insertFile($db, '/lib1/FolderA/file.mkv', 'file.mkv', 'mkv', 1);
        // Library 2: /lib1/FolderB/file.mkv
        $this->insertFile($db, '/lib1/FolderB/file.mkv', 'file.mkv', 'mkv', 2);

        $repo = $this->makeRepo($db);

        // Only library 1
        $result = $repo->fetchSubfolders('/lib1', [1], 2, []);
        self::assertTrue($result->isSuccess());
        $rows = $result->getValue();
        self::assertCount(1, $rows);
        self::assertSame('FolderA', $rows[0]['item_name']);

        // Only library 2
        $result = $repo->fetchSubfolders('/lib1', [2], 2, []);
        self::assertTrue($result->isSuccess());
        $rows = $result->getValue();
        self::assertCount(1, $rows);
        self::assertSame('FolderB', $rows[0]['item_name']);

        // Both libraries
        $result = $repo->fetchSubfolders('/lib1', [1, 2], 2, []);
        self::assertTrue($result->isSuccess());
        self::assertCount(2, $result->getValue());
    }

    public function testFetchSubfoldersDepthIsEmbedded(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertFile($db, '/root/Child/file.mkv', 'file.mkv');

        $repo = $this->makeRepo($db);
        $result = $repo->fetchSubfolders('/root', null, 5, []);

        self::assertTrue($result->isSuccess());
        $rows = $result->getValue();
        self::assertCount(1, $rows);
        self::assertSame(5, $rows[0]['depth']);
    }

    public function testFetchSubfoldersFailureOnInvalidSQL(): void
    {
        $db = $this->createInMemoryDb();
        // Drop the table to cause SQL error
        $db->exec('DROP TABLE media_files');

        $repo = $this->makeRepo($db);
        $result = $repo->fetchSubfolders('/anything', null, 2, []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('prepare failed', $result->getMessage());
    }

    /** A trailing separator preserves parent paths, immediate children, and the default depth. */
    public function testTrailingSeparatorPreservesImmediateChildren(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $this->insertFile($db, '/movies/Season 10/a.mkv', 'a.mkv');
            $this->insertFile($db, '/movies/Season 2/Nested/b.mkv', 'b.mkv');
            $result = $this->makeRepo($db)->fetchSubfolders('/movies/');
            self::assertTrue($result->isSuccess());
            self::assertSame(['Season 10', 'Season 2'], array_column($result->getValue(), 'item_name'));
            self::assertSame(['/movies/Season 10', '/movies/Season 2'], array_column($result->getValue(), 'full_path'));
            self::assertSame(['/movies', '/movies'], array_column($result->getValue(), 'parent_path'));
            self::assertSame([2, 2], array_column($result->getValue(), 'depth'));
        } finally {
            $db->close();
        }
    }

    // -------------------------------------------------------------------------
    // Folder lookup
    // -------------------------------------------------------------------------

    /**
     * A folder whose files sit only in a season folder is indexed. The generated column
     * compares case sensitively, as the tree's own folder query does, so a case-different
     * path finds what the tree finds. A retired file and a file path are not folders.
     */
    public function testIsIndexedFolderMatchesTheFolderAndEverythingBelowIt(): void
    {
        $db = $this->createInMemoryDb();
        try {
            $this->insertFile($db, '/tv/Show.Name (2026)/Season 01/e.mkv', 'e.mkv');
            $this->insertFile($db, '/tv/Gone.Show (2020)/Season 01/g.mkv', 'g.mkv');
            $db->exec("UPDATE media_files SET deleted_at = '2026-11-03 00:00:00' WHERE filename = 'g.mkv'");
            $repo = $this->makeRepo($db);

            $answers = [];
            foreach (['/tv/Show.Name (2026)', '/tv/show.name (2026)', '/tv/Show.Name (2026)/Season 01', '/tv/Show.Name', '/tv/Gone.Show (2020)', '/tv/Show.Name (2026)/Season 01/e.mkv'] as $path) {
                $result = $repo->isIndexedFolder($path);
                self::assertTrue($result->isSuccess(), $path);
                $answers[$path] = $result->getValue();
            }
            self::assertSame([
                '/tv/Show.Name (2026)' => true,
                '/tv/show.name (2026)' => false,
                '/tv/Show.Name (2026)/Season 01' => true,
                '/tv/Show.Name' => false,
                '/tv/Gone.Show (2020)' => false,
                '/tv/Show.Name (2026)/Season 01/e.mkv' => false,
            ], $answers);
        } finally {
            $db->close();
        }
    }

    public function testIsIndexedFolderFailureOnInvalidSQL(): void
    {
        $db = $this->createInMemoryDb();
        $db->exec('DROP TABLE media_files');

        $result = $this->makeRepo($db)->isIndexedFolder('/anything');

        self::assertTrue($result->isFailure());
    }
}
