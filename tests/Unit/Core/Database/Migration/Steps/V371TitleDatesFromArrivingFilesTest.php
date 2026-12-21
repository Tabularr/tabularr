<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V371TitleDatesFromArrivingFiles;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V371TitleDatesFromArrivingFiles.php
 *
 * A file that arrives at a title earlier than its date gives the title its own time, without the
 * title's other files being read, every date stays the one the title's sources and files give, and
 * the step gives a database of v370 the triggers a fresh one has.
 */
final class V371TitleDatesFromArrivingFilesTest extends TestCase
{
    private const int SINCE = CurrentSchema::ADDED_DATE_FILE_SINCE;

    private SqliteConnection $db;

    private SchemaDdlOperations $ddl;

    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
        (new CurrentSchema($main, $this->ddl))->create();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'sonarr', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/m/A', 'now', 'now'), (2, '/m/B', 'now', 'now'), (3, '/m/C', 'now', 'now')");
        $this->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES
            (1, 1, 1, 'media', 'now', 'now'), (2, 1, 2, 'media', 'now', 'now'), (3, 2, 1, 'media', 'now', 'now'), (4, 3, 1, 'media', 'now', 'now')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A title that many titles merge into, or a long series a scan adds to, is not read whole for each
     * file that arrives, which made each merge of a library scan slower than the one before.
     */
    public function testAFileThatArrivesDatesItsTitleWithoutItsOtherFilesBeingRead(): void
    {
        $inserted = $this->triggerSql('media_files_title_added_inserted');
        self::assertStringNotContainsString('MIN(mf.file_mtime)', $inserted, 'A file that is added reads every file of its title.');
        self::assertStringContainsString('SET added_at = NEW.file_mtime', $inserted);
        $updated = $this->triggerSql('media_files_title_added_updated');
        self::assertStringContainsString('SET added_at = NEW.file_mtime', $updated, 'A file that moves to a title reads every file of the title.');
        self::assertSame(1, substr_count($updated, 'SET added_at = ' . CurrentSchema::titleAddedDateSql()), 'Only the title a file leaves is dated again from its files.');
    }

    /**
     * Every date is the one {@see CurrentSchema::titleAddedDateSql()} gives after each change: files
     * that arrive, leave, move between titles, come back, change their time, and a source that dates a
     * title and goes again.
     */
    public function testEveryDateIsTheOneTheSourcesAndFilesOfItsTitleGive(): void
    {
        mt_srand(371);
        $next = 1;
        for ($step = 0; $step < 400; $step++) {
            $file = mt_rand(1, max(1, $next - 1));
            $time = self::SINCE + mt_rand(-5, 40) * 86400;
            match (mt_rand(0, 6)) {
                0, 1 => $this->exec(sprintf("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (%d, %d, '/m/f%d.mkv', 'f%d.mkv', 'mkv', 1, %d, 'now')", $next, mt_rand(1, 4), $next, $next++, $time)),
                2 => $this->exec(sprintf('UPDATE media_files SET media_item_id = %d WHERE id = %d', mt_rand(1, 4), $file)),
                3 => $this->exec(sprintf("UPDATE media_files SET deleted_at = 'now', deleted_reason = '%s' WHERE id = %d", ['missing', 'moved', 'trashed', 'renamed'][mt_rand(0, 3)], $file)),
                4 => $this->exec(sprintf('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = %d', $file)),
                5 => $this->exec(sprintf('UPDATE media_files SET file_mtime = %d WHERE id = %d', $time, $file)),
                // A source that dates a title comes and goes. A replaced row deletes without its trigger, so it is deleted first.
                default => $this->exec('DELETE FROM mediamanager_titles') && (mt_rand(0, 1) === 0
                    || $this->exec(sprintf("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_added_at, created_at, updated_at) VALUES (1, %d, 2, 'sonarr', '2001-0%d-01 00:00:00', 'now', 'now')", mt_rand(1, 3), mt_rand(1, 9)))),
            };
            self::assertSame($this->datesFromTheirSources(), $this->storedDates(), 'The dates differ after step ' . $step . '.');
        }
    }

    public function testTheStepGivesADatabaseOfV370TheTriggersAFreshOneHas(): void
    {
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, 1, '/m/f1.mkv', 'f1.mkv', 'mkv', 1, " . (self::SINCE + 86400) . ", 'now')");
        $fresh = [$this->triggerSql('media_files_title_added_inserted'), $this->triggerSql('media_files_title_added_updated')];
        $dates = $this->storedDates();
        $this->exec('DROP TRIGGER media_files_title_added_inserted');
        $this->exec('DROP TRIGGER media_files_title_added_updated');
        $this->exec('CREATE TRIGGER media_files_title_added_updated AFTER UPDATE OF file_mtime ON media_files BEGIN SELECT 1; END');

        $step = new V371TitleDatesFromArrivingFiles();
        self::assertSame(371, $step->targetVersion());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, [$this->triggerSql('media_files_title_added_inserted'), $this->triggerSql('media_files_title_added_updated')]);
        self::assertSame($dates, $this->storedDates());
        self::assertTrue($step->apply($this->db, $this->ddl, $this->logger)->isSuccess());
        self::assertSame($fresh, [$this->triggerSql('media_files_title_added_inserted'), $this->triggerSql('media_files_title_added_updated')]);
    }

    private function triggerSql(string $name): string
    {
        return RowCast::string($this->db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name = '{$name}'"));
    }

    /** @return array<int, int|null> */
    private function storedDates(): array
    {
        return $this->dates('added_at');
    }

    /** @return array<int, int|null> */
    private function datesFromTheirSources(): array
    {
        return $this->dates(CurrentSchema::titleAddedDateSql());
    }

    /** @return array<int, int|null> */
    private function dates(string $expression): array
    {
        $result = $this->db->query('SELECT id, ' . $expression . ' FROM media_titles ORDER BY id');
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $dates = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $dates[RowCast::int($row[0] ?? null)] = RowCast::nullableInt($row[1] ?? null);
        }

        return $dates;
    }

    private function exec(string $sql): bool
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . ' in ' . $sql);

        return true;
    }
}
