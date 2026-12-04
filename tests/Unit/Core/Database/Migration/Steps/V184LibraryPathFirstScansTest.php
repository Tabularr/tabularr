<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V184LibraryPathFirstScans;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * V184 adds `library_paths.first_scanned_at` and stamps every path of a library that already
 * holds an indexed file, its empty paths included. A library with no file stays unstamped, and
 * applying it twice keeps the first stamp.
 */
final class V184LibraryPathFirstScansTest extends TestCase
{
    public function testItTargetsOneHundredEightyThree(): void
    {
        self::assertSame(184, (new V184LibraryPathFirstScans())->targetVersion());
    }

    public function testALibraryWithAnIndexedFileCountsAsScannedOnEveryPath(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec(
            'CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL);
             CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL);
             INSERT INTO library_paths (id, library_id, path) VALUES
                 (1, 10, \'/media/Movies\'), (2, 10, \'/archive/Movies\'),
                 (3, 20, \'/media/New\'), (4, 30, \'/media/Movies2\');
             INSERT INTO media_files (file_path) VALUES (\'/media/Movies/Film (2020)/film.mkv\'), (\'/media/Movies2\');',
        ));
        $step = new V184LibraryPathFirstScans();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        $db->exec("UPDATE library_paths SET first_scanned_at = '2026-11-15 00:00:00' WHERE first_scanned_at IS NOT NULL");
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        $stamps = [];
        $rows = $db->query('SELECT id, first_scanned_at FROM library_paths ORDER BY id');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $stamps[Cast::toInt($row['id'])] = $row['first_scanned_at'];
        }
        self::assertSame([1 => '2026-11-15 00:00:00', 2 => '2026-11-15 00:00:00', 3 => null, 4 => null], $stamps);
        $db->close();
    }
}
