<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V253SubtitleChecks;
use App\Core\Database\Migration\Steps\V255NewSubtitleStates;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The step adds `ignored_at` and `language` to the rows of the New Subtitles page, and every
 * existing row keeps its state and names no language, because nobody could ignore a row before.
 */
final class V255NewSubtitleStatesTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER, filename TEXT)');
        $this->db->exec('INSERT INTO media_items DEFAULT VALUES');
        self::assertSucceeded((new V253SubtitleChecks())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachRowKeepsItsStateAndNamesNoLanguage(): void
    {
        $files = [
            1 => 'Show - S01E01.en.srt',
            2 => 'Show - S01E02.pt.forced.srt',
            3 => 'Show - S01E03.srt',
            4 => 'Part.II.srt',
            5 => 'Show - S01E05.mkv',
        ];
        foreach ($files as $id => $name) {
            $this->db->exec(sprintf("INSERT INTO media_files (id, media_item_id, filename) VALUES (%d, 1, '%s')", $id, $name));
        }
        $insert = "INSERT INTO media_new_subtitles (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at)
                   VALUES (1, %d, %s, 'h', 'scan', 'new', '2026-11-28 10:00:00', %s)";
        $this->db->exec(sprintf($insert, 1, 'NULL', "'2026-11-28 11:00:00'"));
        $this->db->exec(sprintf($insert, 2, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 3, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 4, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 5, '3', 'NULL'));

        $this->apply();
        $this->apply();

        $rows = [];
        $result = $this->db->query('SELECT media_file_id, language, ignored_at, checked_at FROM media_new_subtitles ORDER BY media_file_id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        self::assertSame([
            ['media_file_id' => 1, 'language' => null, 'ignored_at' => null, 'checked_at' => '2026-11-28 11:00:00'],
            ['media_file_id' => 2, 'language' => null, 'ignored_at' => null, 'checked_at' => null],
            ['media_file_id' => 3, 'language' => null, 'ignored_at' => null, 'checked_at' => null],
            ['media_file_id' => 4, 'language' => null, 'ignored_at' => null, 'checked_at' => null],
            ['media_file_id' => 5, 'language' => null, 'ignored_at' => null, 'checked_at' => null],
        ], $rows);
    }

    private function apply(): void
    {
        self::assertSucceeded((new V255NewSubtitleStates())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    private function ddl(): SchemaDdlOperations
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
    }
}
