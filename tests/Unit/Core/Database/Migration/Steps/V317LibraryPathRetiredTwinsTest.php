<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V317LibraryPathRetiredTwins;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * V317 folds each retired row that shares its library and its path, in any letter case, with a
 * live row into that live row. The live row keeps its id, its media servers, and its first scan,
 * and takes a twin's first scan when it has none and a file row lies under the path. A retired
 * row with no live twin, a twin in another library, and a path that only starts like another stay
 * as they were, and applying the step twice changes nothing more.
 */
final class V317LibraryPathRetiredTwinsTest extends TestCase
{
    public function testItTargetsThreeHundredSeventeen(): void
    {
        self::assertSame(317, (new V317LibraryPathRetiredTwins())->targetVersion());
    }

    public function testEachRetiredTwinOfALivePathIsFoldedIntoTheLiveRow(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec(
            "CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT, first_scan_started_at TEXT);
             CREATE UNIQUE INDEX idx_library_paths_unique_active ON library_paths(library_id, path) WHERE deleted_at IS NULL;
             CREATE TABLE library_path_media_servers (library_path_id INTEGER NOT NULL, connection_id INTEGER NOT NULL);
             CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL);
             INSERT INTO library_paths (id, library_id, path, deleted_at, first_scan_started_at) VALUES
                 (3, 3, '/media/Series/Shows', '2026-12-06 13:54:41', NULL),
                 (61, 3, '/media/Series/Shows', NULL, '2026-12-06 16:27:15'),
                 (4, 4, '/media/Movies', '2026-11-01 00:00:00', '2026-10-01 00:00:00'),
                 (62, 4, '/media/movies', NULL, NULL),
                 (5, 5, '/media/Kids', '2026-11-01 00:00:00', '2026-10-01 00:00:00'),
                 (63, 5, '/media/Kids', NULL, NULL),
                 (6, 6, '/media/Old', '2026-11-01 00:00:00', '2026-10-01 00:00:00'),
                 (7, 7, '/media/Series/Shows', '2026-11-01 00:00:00', NULL),
                 (8, 3, '/media/Series/Shows-Extra', '2026-11-01 00:00:00', NULL);
             INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES (3, 1), (61, 1), (4, 1);
             INSERT INTO media_files (file_path) VALUES ('/media/movies/Film (2001)/Film (2001).mkv'), ('/media/Kids More/film.mkv');",
        ));
        $step = new V317LibraryPathRetiredTwins();

        $first = $step->apply($db, $ddl, $logger);
        self::assertTrue($first->isSuccess());
        self::assertSame('Folded 3 retired library path rows into the live rows of their paths.', $first->getMessage());
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        $rows = [];
        $read = $db->query('SELECT id, library_id, path, deleted_at, first_scan_started_at FROM library_paths ORDER BY id');
        self::assertNotFalse($read);
        while (($row = $read->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[Cast::toInt($row['id'])] = [$row['library_id'], $row['path'], $row['deleted_at'], $row['first_scan_started_at']];
        }
        self::assertSame([
            6  => [6, '/media/Old', '2026-11-01 00:00:00', '2026-10-01 00:00:00'],
            7  => [7, '/media/Series/Shows', '2026-11-01 00:00:00', null],
            8  => [3, '/media/Series/Shows-Extra', '2026-11-01 00:00:00', null],
            61 => [3, '/media/Series/Shows', null, '2026-12-06 16:27:15'],
            62 => [4, '/media/movies', null, '2026-10-01 00:00:00'],
            63 => [5, '/media/Kids', null, null],
        ], $rows, 'The live rows stay, a live row with files under it takes its twin\'s first scan, and the twins are gone.');

        $servers = $db->query('SELECT library_path_id FROM library_path_media_servers ORDER BY library_path_id');
        self::assertNotFalse($servers);
        $ids = [];
        while (($row = $servers->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = $row['library_path_id'];
        }
        self::assertSame([61], $ids, 'The media servers of the live row stay, and those of the twins go.');
        $db->close();
    }

    /** One folded row is counted with the noun of one, as the log line of the owner's copy needs. */
    public function testOneFoldedRowIsCountedAsOne(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        self::assertTrue($db->exec(
            "CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT, first_scan_started_at TEXT);
             CREATE TABLE library_path_media_servers (library_path_id INTEGER NOT NULL, connection_id INTEGER NOT NULL);
             CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL);
             INSERT INTO library_paths (id, library_id, path, deleted_at, first_scan_started_at) VALUES
                 (3, 3, '/media/Series/ANIME-DUAL', '2026-12-06 13:54:41', NULL),
                 (61, 3, '/media/Series/ANIME-DUAL', NULL, '2026-12-06 16:27:15');",
        ));

        $result = (new V317LibraryPathRetiredTwins())->apply($db, new SchemaDdlOperations($main, $logger), $logger);

        self::assertTrue($result->isSuccess());
        self::assertSame('Folded 1 retired library path row into the live row of its path.', $result->getMessage());
        $db->close();
    }
}
