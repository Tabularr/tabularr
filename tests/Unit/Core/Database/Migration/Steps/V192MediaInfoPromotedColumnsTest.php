<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V192MediaInfoPromotedColumns;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** The promoted MediaInfo columns arrive empty, an existing row keeps its misc, and the step runs twice safely. */
final class V192MediaInfoPromotedColumnsTest extends TestCase
{
    use AssertsResults;

    public function testTheColumnsArriveEmptyAndExistingMiscIsKept(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE mediainfo_video_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, misc_json TEXT)');
        $db->exec('CREATE TABLE mediainfo_audio_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, misc_json TEXT)');
        $db->exec('INSERT INTO mediainfo_video_tracks (id, media_file_id, misc_json) VALUES (1, 1, \'{"Stored_Height":"1088"}\')');
        $db->exec('INSERT INTO mediainfo_audio_tracks (id, media_file_id, misc_json) VALUES (1, 1, \'{"BitRate_Minimum":"32000"}\')');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);
        $step = new V192MediaInfoPromotedColumns();

        self::assertSame(192, $step->targetVersion());
        self::assertSucceeded($step->apply($db, $ddl, $logger));
        self::assertSucceeded($step->apply($db, $ddl, $logger));

        foreach (['bit_rate_mode', 'bit_rate_maximum', 'bit_rate_nominal', 'buffer_size', 'frame_rate_mode_original', 'frame_rate_original', 'stored_width', 'stored_height', 'format_settings_gop'] as $column) {
            self::assertTrue($ddl->columnExists('mediainfo_video_tracks', $column), $column);
        }
        foreach (['bit_rate_minimum', 'encoded_library_settings_id'] as $column) {
            self::assertTrue($ddl->columnExists('mediainfo_audio_tracks', $column), $column);
        }
        self::assertNull($db->querySingle('SELECT stored_height FROM mediainfo_video_tracks WHERE id = 1'));
        self::assertSame('{"Stored_Height":"1088"}', $db->querySingle('SELECT misc_json FROM mediainfo_video_tracks WHERE id = 1'));
        self::assertSame('{"BitRate_Minimum":"32000"}', $db->querySingle('SELECT misc_json FROM mediainfo_audio_tracks WHERE id = 1'));
        $db->close();
    }
}
