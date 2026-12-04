<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V248LibraryPathFirstScanStarts;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * V248 adds `library_paths.first_scan_started_at` and records as started every path that holds
 * a stamp or a file row under it, removed or not and on a removed path too, so no library that
 * was already scanned waits again. A path with neither stays not started, a path that only
 * shares a name prefix with a file's folder stays so too, and applying the step twice keeps the
 * first record.
 */
final class V248LibraryPathFirstScanStartsTest extends TestCase
{
    public function testItTargetsTwoHundredFortyEight(): void
    {
        self::assertSame(248, (new V248LibraryPathFirstScanStarts())->targetVersion());
    }

    public function testEveryPathWithAStampOrAFileRowCountsAsStarted(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec(
            "CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, first_scanned_at TEXT, deleted_at TEXT);
             CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL, deleted_at TEXT);
             INSERT INTO library_paths (id, library_id, path, first_scanned_at, deleted_at) VALUES
                 (1, 10, '/media/Movies', '2026-11-01 10:00:00', NULL),
                 (2, 20, '/media/Series', NULL, NULL),
                 (3, 30, '/media/Anime', NULL, NULL),
                 (4, 40, '/media/New', NULL, NULL),
                 (5, 50, '/media/Old', NULL, '2026-11-02 00:00:00'),
                 (6, 60, '/media/Movie', NULL, NULL);
             INSERT INTO media_files (file_path, deleted_at) VALUES
                 ('/media/Series/Show/episode.mkv', NULL),
                 ('/media/Anime/Show/episode.mkv', '2026-11-03 00:00:00'),
                 ('/media/Old/Film/film.mkv', '2026-11-02 00:00:00'),
                 ('/media/Movies Extra/film.mkv', NULL);",
        ));
        $step = new V248LibraryPathFirstScanStarts();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        $db->exec("UPDATE library_paths SET first_scan_started_at = '2026-11-15 00:00:00' WHERE id IN (2, 3, 5)");
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        $started = [];
        $rows = $db->query('SELECT id, first_scan_started_at FROM library_paths ORDER BY id');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $started[Cast::toInt($row['id'])] = $row['first_scan_started_at'];
        }
        self::assertSame([
            1 => '2026-11-01 10:00:00',
            2 => '2026-11-15 00:00:00',
            3 => '2026-11-15 00:00:00',
            4 => null,
            5 => '2026-11-15 00:00:00',
            6 => null,
        ], $started);
        $db->close();
    }
}
