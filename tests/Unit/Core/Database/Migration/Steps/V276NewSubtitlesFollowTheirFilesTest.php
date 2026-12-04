<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V253SubtitleChecks;
use App\Core\Database\Migration\Steps\V255NewSubtitleStates;
use App\Core\Database\Migration\Steps\V276NewSubtitlesFollowTheirFiles;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step moves each row of the New Subtitles page that an earlier version left on another
 * media item than its file's to the file's item, with the check a person made on it, and adds
 * the trigger that moves a row whenever its file gets another item afterwards.
 */
final class V276NewSubtitlesFollowTheirFilesTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    /** The item of the series, where an earlier version listed a subtitle whose video no scan had found. */
    private const int SERIES = 1;

    /** The item of the episode, where the scan put the subtitle's file. */
    private const int EPISODE = 2;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY AUTOINCREMENT)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER, filename TEXT)');
        foreach ([self::SERIES, self::EPISODE, 3, 9] as $item) {
            $this->db->exec('INSERT INTO media_items (id) VALUES (' . $item . ')');
        }
        self::assertSucceeded((new V253SubtitleChecks())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
        self::assertSucceeded((new V255NewSubtitleStates())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testARowLeftOnTheSeriesMovesToTheEpisodeOfItsFileWithItsCheck(): void
    {
        $this->file(1, self::EPISODE);
        $this->file(2, self::SERIES);
        $this->file(3, null);
        $this->check(11, self::SERIES, 'moved');
        $this->row(1, self::SERIES, 11);
        $this->row(2, self::SERIES, null);
        $this->row(3, self::SERIES, null);
        $this->countWrites();

        $this->apply();
        $this->apply();

        self::assertSame([1 => [self::EPISODE, 11], 2 => [self::SERIES, null], 3 => [self::SERIES, null]], $this->rows());
        self::assertSame(self::EPISODE, $this->itemOfCheck(11), 'The check made on the row\'s earlier item moves with the row.');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM written'), 'Only the strayed row was written, once.');
    }

    public function testARowWhoseCheckTheEpisodeAlreadyHoldsNamesThatCheck(): void
    {
        $this->file(4, self::EPISODE);
        $this->check(21, self::SERIES, 'same');
        $this->check(22, self::EPISODE, 'same');
        $this->row(4, self::SERIES, 21);

        $this->apply();

        self::assertSame([4 => [self::EPISODE, 22]], $this->rows());
        self::assertSame(self::SERIES, $this->itemOfCheck(21), 'The earlier check stays, because the episode holds the same one.');
    }

    public function testACheckMadeOnAnotherItemThanTheRowsStaysThere(): void
    {
        $this->file(5, self::EPISODE);
        $this->check(31, 9, 'elsewhere');
        $this->row(5, self::SERIES, 31);

        $this->apply();

        self::assertSame([5 => [self::EPISODE, 31]], $this->rows());
        self::assertSame(9, $this->itemOfCheck(31));
    }

    public function testAfterTheStepARowFollowsItsFileToAnyItemItGets(): void
    {
        $this->file(6, self::SERIES);
        $this->file(7, self::SERIES);
        $this->check(41, self::SERIES, 'follows');
        $this->row(6, self::SERIES, 41);
        $this->row(7, self::SERIES, null);
        $this->apply();

        $this->db->exec('UPDATE media_files SET media_item_id = 3 WHERE id = 6');
        $this->db->exec('UPDATE media_files SET media_item_id = NULL WHERE id = 7');

        self::assertSame([6 => [3, 41], 7 => [self::SERIES, null]], $this->rows(), 'A file that loses its item keeps its row where it was.');
        self::assertSame(3, $this->itemOfCheck(41));

        $this->db->exec('UPDATE media_files SET media_item_id = ' . self::EPISODE . ' WHERE id = 7');
        self::assertSame(self::EPISODE, $this->rows()[7][0], 'A file that gets an item again takes its row along.');
    }

    private function apply(): void
    {
        self::assertSucceeded((new V276NewSubtitlesFollowTheirFiles())->apply($this->db, $this->ddl(), self::createStub(LoggerInterface::class)));
    }

    private function file(int $id, ?int $item): void
    {
        $this->db->exec(sprintf("INSERT INTO media_files (id, media_item_id, filename) VALUES (%d, %s, 'Show - S01E0%d.en.srt')", $id, $item ?? 'NULL', $id));
    }

    private function check(int $id, int $item, string $hash): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO media_subtitle_checks (id, media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
             VALUES (%d, %d, 'file', '%s', x'0102', 700, 'checked', '2026-11-28 11:00:00')",
            $id,
            $item,
            $hash,
        ));
    }

    private function row(int $file, int $item, ?int $check): void
    {
        $this->db->exec(sprintf(
            "INSERT INTO media_new_subtitles (media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, media_subtitle_check_id)
             VALUES (%d, %d, 'h%d', 'bazarr', 'new', '2026-11-28 10:00:00', %s, %s)",
            $item,
            $file,
            $file,
            $check === null ? 'NULL' : "'2026-11-28 11:00:00'",
            $check ?? 'NULL',
        ));
    }

    private function countWrites(): void
    {
        $this->db->exec('CREATE TABLE written (id INTEGER)');
        $this->db->exec('CREATE TRIGGER count_writes AFTER UPDATE ON media_new_subtitles BEGIN INSERT INTO written (id) VALUES (NEW.id); END');
    }

    private function itemOfCheck(int $id): int
    {
        return RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_subtitle_checks WHERE id = ' . $id));
    }

    /** @return array<int, array{0: int, 1: ?int}> Each row's media item and check, by its file. */
    private function rows(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT media_file_id, media_item_id, media_subtitle_check_id FROM media_new_subtitles ORDER BY media_file_id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::int($row['media_file_id'] ?? null)] = [RowCast::int($row['media_item_id'] ?? null), RowCast::nullableInt($row['media_subtitle_check_id'] ?? null)];
        }
        $result->finalize();

        return $rows;
    }

    private function ddl(): SchemaDdlOperations
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
    }
}
