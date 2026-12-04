<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V253SubtitleChecks;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step creates the two subtitle check tables empty, so an existing library starts with no
 * row on the New Subtitles page, and a second run changes nothing.
 */
final class V253SubtitleChecksTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER)');
        $this->db->exec('INSERT INTO media_items DEFAULT VALUES');
        $this->db->exec('INSERT INTO media_files (media_item_id) VALUES (1)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheTablesStartEmptyAndASecondRunChangesNothing(): void
    {
        $this->apply();
        $this->apply();

        foreach (['media_subtitle_checks', 'media_new_subtitles'] as $table) {
            self::assertSame(0, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM ' . $table)), $table);
        }
    }

    public function testASubtitleFileHasOneRowAndEachTrackOfAVideoItsOwn(): void
    {
        $this->apply();
        $insert = "INSERT INTO media_new_subtitles (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at)
                   VALUES (1, 1, %s, 'h', 'scan', 'new', '2026-11-28 10:00:00')";

        self::assertTrue($this->db->exec(sprintf($insert, 'NULL')));
        self::assertTrue($this->db->exec(sprintf($insert, '2')));
        self::assertTrue($this->db->exec(sprintf($insert, '3')));
        self::assertFalse(@$this->db->exec(sprintf($insert, 'NULL')), 'A file has one row, whatever NULL means to a plain unique key.');
        self::assertFalse(@$this->db->exec(sprintf($insert, '2')));
    }

    private function apply(): void
    {
        self::assertSucceeded((new V253SubtitleChecks())->apply(
            $this->db,
            new SchemaDdlOperations(self::createStub(MainDatabase::class), self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
        ));
    }
}
