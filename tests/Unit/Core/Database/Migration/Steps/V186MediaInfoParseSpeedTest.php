<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V186MediaInfoParseSpeed;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\MediaInfo\MediaInfoParseSpeed;
use PHPUnit\Framework\TestCase;

/**
 * V186 adds `mediainfo_general_tracks.parse_speed` and stamps every row mediainfo wrote with
 * mediainfo's default. An ffprobe row and a row with no version stay null, and applying it
 * twice keeps a speed a later read wrote.
 */
final class V186MediaInfoParseSpeedTest extends TestCase
{
    public function testItTargetsOneHundredEightySix(): void
    {
        self::assertSame(186, (new V186MediaInfoParseSpeed())->targetVersion());
    }

    public function testEveryMediaInfoRowIsStampedWithTheDefaultAndOtherRowsStayNull(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $ddl = new SchemaDdlOperations($main, $logger);
        self::assertTrue($db->exec(
            'CREATE TABLE mediainfo_general_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, mediainfo_version TEXT);
             INSERT INTO mediainfo_general_tracks (id, media_file_id, mediainfo_version) VALUES
                 (1, 10, \'26.01\'), (2, 11, \'ffprobe N-123391-g50\'), (3, 12, NULL), (4, 13, \'23.11\');',
        ));
        $step = new V186MediaInfoParseSpeed();

        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());
        $db->exec("UPDATE mediainfo_general_tracks SET parse_speed = '0' WHERE id = 4");
        self::assertTrue($step->apply($db, $ddl, $logger)->isSuccess());

        $speeds = [];
        $rows = $db->query('SELECT id, parse_speed FROM mediainfo_general_tracks ORDER BY id');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $speeds[Cast::toInt($row['id'])] = $row['parse_speed'];
        }
        self::assertSame([1 => MediaInfoParseSpeed::Standard->value, 2 => null, 3 => null, 4 => '0'], $speeds);
        $db->close();
    }
}
