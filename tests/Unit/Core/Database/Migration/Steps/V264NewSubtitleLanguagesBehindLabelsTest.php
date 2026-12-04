<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V253SubtitleChecks;
use App\Core\Database\Migration\Steps\V255NewSubtitleStates;
use App\Core\Database\Migration\Steps\V264NewSubtitleLanguagesBehindLabels;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step gives each subtitle file's row the language its name claims behind any sub-label,
 * writes only the rows whose language changes, and leaves the rows of tracks alone.
 */
final class V264NewSubtitleLanguagesBehindLabelsTest extends TestCase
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
        self::assertSucceeded((new V255NewSubtitleStates())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testOnlyTheRowsWhoseLanguageChangesAreWritten(): void
    {
        $files = [
            1 => 'Movie (2019).en.commentary.srt',
            2 => 'Movie (2019).fr.srt',
            3 => 'Movie (2019).srt',
            4 => 'Movie (2019).mkv',
            5 => 'Show - S01E05.de.commentary.forced.srt',
        ];
        foreach ($files as $id => $name) {
            $this->db->exec(sprintf("INSERT INTO media_files (id, media_item_id, filename) VALUES (%d, 1, '%s')", $id, $name));
        }
        $insert = "INSERT INTO media_new_subtitles (media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, language)
                   VALUES (1, %d, %s, 'h%d', 'library', 'new', '2026-11-28 10:00:00', %s, %s)";
        $this->db->exec(sprintf($insert, 1, 'NULL', 1, "'2026-11-28 11:00:00'", 'NULL'));
        $this->db->exec(sprintf($insert, 2, 'NULL', 2, 'NULL', "'FR'"));
        $this->db->exec(sprintf($insert, 3, 'NULL', 3, 'NULL', 'NULL'));
        $this->db->exec(sprintf($insert, 4, '3', 4, 'NULL', "'KO'"));
        $this->db->exec(sprintf($insert, 5, 'NULL', 5, 'NULL', 'NULL'));
        $this->db->exec('CREATE TABLE written (id INTEGER)');
        $this->db->exec('CREATE TRIGGER count_writes AFTER UPDATE ON media_new_subtitles BEGIN INSERT INTO written (id) VALUES (NEW.id); END');

        $this->apply();
        $this->apply();

        self::assertSame([
            '1:' => ['EN', '2026-11-28 11:00:00'],
            '2:' => ['FR', null],
            '3:' => [null, null],
            '4:3' => ['KO', null],
            '5:' => ['DE', null],
        ], $this->rows());
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM written'), 'Only the two rows behind a commentary label were written, once each.');
    }

    private function apply(): void
    {
        self::assertSucceeded((new V264NewSubtitleLanguagesBehindLabels())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    /** @return array<string, array{0: ?string, 1: ?string}> Each row's file and track, with its language and its check. */
    private function rows(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT media_file_id, track_number, language, checked_at FROM media_new_subtitles ORDER BY media_file_id, track_number');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::int($row['media_file_id'] ?? null) . ':' . RowCast::nullableString($row['track_number'] ?? null)] = [RowCast::nullableString($row['language'] ?? null), RowCast::nullableString($row['checked_at'] ?? null)];
        }

        return $rows;
    }

    private function ddl(): SchemaDdlOperations
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
    }
}
