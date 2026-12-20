<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V327TitleAddedDatesFromFiles;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\Library\Statistics\LibraryAddedDates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;

/**
 * Pins a title's date from its files: the fill for a database from before, the triggers that
 * keep it as files arrive, leave, and move, the sources that still win, and atomic failure.
 *
 * Title 1 has items 1 and 2, title 2 has item 3, and title 3 has item 4 and a Sonarr date.
 */
final class V327TitleAddedDatesFromFilesTest extends TestCase
{
    private const int JAN_2020 = 1_577_836_800;
    private const int JUN_2021 = 1_622_505_600;
    private const int MAR_2023 = 1_677_628_800;
    private const int NOW_2026 = 1_796_000_000;

    private MigrationFailureConnection $db;
    private SchemaDdlOperations $ddl;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->ddl = new SchemaDdlOperations($main, $this->logger);
        (new CurrentSchema($main, $this->ddl))->create();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex', 'Plex', 'plex'), (2, 'sonarr', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES
            (1, '/m/A', 'now', 'now'), (2, '/m/B', 'now', 'now'), (3, '/m/C', 'now', 'now')");
        $this->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES
            (1, 1, 1, 'media', 'now', 'now'), (2, 1, 2, 'media', 'now', 'now'), (3, 2, 1, 'media', 'now', 'now'), (4, 3, 1, 'media', 'now', 'now')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheListsTheTriggersReadMatchTheirOwners(): void
    {
        self::assertSame(LibraryAddedDates::SENTINEL_BEFORE_EPOCH, CurrentSchema::ADDED_DATE_FILE_SINCE);
        $succeeded = [
            DeleteReason::PROCESSED, DeleteReason::CHANGED, DeleteReason::RENAMED, DeleteReason::MOVED,
            DeleteReason::CONSUMED, DeleteReason::JOINED, DeleteReason::MEDIA_MANAGER_UPGRADED, DeleteReason::UPLOAD_REPLACED,
        ];
        self::assertSame($succeeded, CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS);

        $names = $this->column("SELECT name FROM sqlite_master WHERE type = 'trigger' AND (name LIKE '%titles_added_%' OR name LIKE '%_title_added_%') ORDER BY name");
        // V368 adds the trigger of a line that changes its title.
        $expected = [...CurrentSchema::TITLE_ADDED_DATE_TRIGGERS, 'media_items_title_added_moved'];
        sort($expected);
        self::assertSame($expected, $names);
    }

    public function testFillsTheTitlesNoSourceDatesFromTheirOldestFile(): void
    {
        $this->asBefore();
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES
            (1, 1, '/m/A/a1.mkv', 'a1.mkv', 'mkv', 1, " . self::MAR_2023 . ", 'now', NULL, NULL),
            (2, 2, '/m/A/a2.mkv', 'a2.mkv', 'mkv', 1, " . self::JUN_2021 . ", 'now', NULL, NULL),
            (3, 1, '/m/A/a0.mkv', 'a0.mkv', 'mkv', 1, " . self::JAN_2020 . ", 'now', 'now', 'missing'),
            (4, 1, '/m/A/old.mkv', 'old.mkv', 'mkv', 1, 0, 'now', NULL, NULL),
            (5, 3, '/m/B/b-orig.mkv', 'b-orig.mkv', 'mkv', 1, " . self::JAN_2020 . ", 'now', 'now', 'processed'),
            (6, 3, '/m/B/b.mkv', 'b.mkv', 'mkv', 1, " . self::NOW_2026 . ", 'now', NULL, NULL),
            (7, 4, '/m/C/c.mkv', 'c.mkv', 'mkv', 1, " . self::JAN_2020 . ", 'now', NULL, NULL)");
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_added_at, created_at, updated_at) VALUES
            (1, 3, 2, 'sonarr', '2024-05-01 00:00:00', 'now', 'now')");
        $this->exec("UPDATE media_titles SET added_at = CASE id WHEN 3 THEN " . $this->epoch('2024-05-01 00:00:00') . ' END');

        $step = new V327TitleAddedDatesFromFiles();
        self::assertSame(327, $step->targetVersion());
        foreach ([1, 2] as $run) {
            $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
            self::assertTrue($result->isSuccess(), "Run {$run}: " . $result->getMessage());
            // A missing file and a placeholder never count, a rewritten file's original does,
            // and Sonarr's date still wins over an older file.
            self::assertSame([1 => self::JUN_2021, 2 => self::JAN_2020, 3 => $this->epoch('2024-05-01 00:00:00')], $this->titleDates());
        }

        // The step replaced the triggers from before, so a source that arrives now dates its title.
        $this->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_id, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 1, 'plex', 't1', '2024-03-08 10:00:00', 'now', 'now')");
        self::assertSame($this->epoch('2024-03-08 10:00:00'), $this->titleDates()[1]);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (8, 3, '/m/B/b0.mkv', 'b0.mkv', 'mkv', 1, " . (self::JAN_2020 - 86400) . ", 'now')");
        self::assertSame(self::JAN_2020 - 86400, $this->titleDates()[2]);
    }

    public function testAScanDatesANewTitleByItsOldestFile(): void
    {
        $this->insertFile(1, 1, self::MAR_2023);
        self::assertSame(self::MAR_2023, $this->titleDates()[1]);

        $this->insertFile(2, 2, self::JUN_2021);
        $this->insertFile(3, 1, self::NOW_2026);
        $this->insertFile(4, 1, 1000);
        self::assertSame([1 => self::JUN_2021, 2 => null, 3 => null], $this->titleDates());
    }

    public function testATitleThatLosesOrGainsFilesIsDatedAgain(): void
    {
        $this->insertFile(1, 1, self::JAN_2020);
        $this->insertFile(2, 2, self::JUN_2021);
        $this->insertFile(3, 1, self::MAR_2023);

        $this->exec("UPDATE media_files SET deleted_at = 'now', deleted_reason = 'missing' WHERE id = 1");
        self::assertSame(self::JUN_2021, $this->titleDates()[1]);

        // A file that comes back counts again.
        $this->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = 1');
        self::assertSame(self::JAN_2020, $this->titleDates()[1]);

        // A file moved to another title dates both again.
        $this->exec('UPDATE media_files SET media_item_id = 3 WHERE id = 1');
        self::assertSame([1 => self::JUN_2021, 2 => self::JAN_2020, 3 => null], $this->titleDates());

        // A purge removes the row, and the title left with no file has no date.
        $this->exec('DELETE FROM media_files WHERE id = 1');
        self::assertSame([1 => self::JUN_2021, 2 => null, 3 => null], $this->titleDates());

        // A newer file leaving changes nothing.
        $this->exec("UPDATE media_files SET deleted_at = 'now', deleted_reason = 'trashed' WHERE id = 3");
        self::assertSame(self::JUN_2021, $this->titleDates()[1]);
    }

    #[DataProvider('succeededReasons')]
    public function testARewriteKeepsTheTitlesDate(string $reason): void
    {
        $this->insertFile(1, 1, self::JAN_2020);

        // As replaceProcessedFile() and recordFileMoved() write it: the original goes, then
        // the new version arrives with the modified time of the rewrite.
        $this->exec("UPDATE media_files SET deleted_at = 'now', deleted_reason = '{$reason}' WHERE id = 1");
        $this->insertFile(2, 1, self::NOW_2026);

        self::assertSame(self::JAN_2020, $this->titleDates()[1]);
    }

    /** @return array<string, array{string}> */
    public static function succeededReasons(): array
    {
        $cases = [];
        foreach (CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS as $reason) {
            $cases[$reason] = [$reason];
        }

        return $cases;
    }

    public function testASourceDateWinsAndTheFilesDateComesBackWithoutIt(): void
    {
        $this->insertFile(1, 1, self::JAN_2020);
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 2, 'sonarr', '2024-05-01 00:00:00', 'now', 'now')");
        self::assertSame($this->epoch('2024-05-01 00:00:00'), $this->titleDates()[1]);

        // A file that arrives later leaves the source's date alone.
        $this->insertFile(2, 2, 1000 + self::ADDED_SINCE);
        self::assertSame($this->epoch('2024-05-01 00:00:00'), $this->titleDates()[1]);

        $this->exec('DELETE FROM mediamanager_titles WHERE id = 1');
        self::assertSame(1000 + self::ADDED_SINCE, $this->titleDates()[1]);

        // A source's placeholder dates nothing, so the files' date stays.
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_added_at, created_at, updated_at) VALUES
            (2, 1, 2, 'sonarr', '0001-01-01 00:00:00', 'now', 'now')");
        self::assertSame(1000 + self::ADDED_SINCE, $this->titleDates()[1]);
    }

    public function testAConnectionThatIsOffDatesNothingUntilItIsOnAgain(): void
    {
        $this->insertFile(1, 1, self::JAN_2020);
        $this->insertFile(2, 3, self::JUN_2021);
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 2, 'sonarr', '2024-05-01 00:00:00', 'now', 'now')");
        $this->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_id, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 1, 'plex', 't1', '2024-08-01 00:00:00', 'now', 'now'), (2, 2, 1, 'plex', 't2', '2025-02-01 00:00:00', 'now', 'now')");
        self::assertSame([1 => $this->epoch('2024-05-01 00:00:00'), 2 => $this->epoch('2025-02-01 00:00:00'), 3 => null], $this->titleDates());

        // Sonarr turned off leaves Plex's date, and Plex turned off too leaves the files' date.
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        self::assertSame([1 => $this->epoch('2024-08-01 00:00:00'), 2 => $this->epoch('2025-02-01 00:00:00'), 3 => null], $this->titleDates());
        $this->exec("UPDATE connections SET deleted_at = 'now' WHERE id = 1");
        self::assertSame([1 => self::JAN_2020, 2 => self::JUN_2021, 3 => null], $this->titleDates());

        // A row a connection that is off writes dates nothing either.
        $this->exec("UPDATE mediamanager_titles SET remote_added_at = '2023-01-01 00:00:00' WHERE id = 1");
        self::assertSame(self::JAN_2020, $this->titleDates()[1]);

        // Turned on again, each gives its date back.
        $this->exec('UPDATE connections SET deleted_at = NULL WHERE id = 1');
        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 2');
        self::assertSame([1 => $this->epoch('2023-01-01 00:00:00'), 2 => $this->epoch('2025-02-01 00:00:00'), 3 => null], $this->titleDates());
    }

    public function testTheStepDatesATitleThatAConnectionThatIsOffDated(): void
    {
        $this->asBefore();
        $this->insertFile(1, 1, self::JAN_2020);
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 2, 'sonarr', '2024-05-01 00:00:00', 'now', 'now')");
        $this->exec('UPDATE media_titles SET added_at = ' . $this->epoch('2024-05-01 00:00:00') . ' WHERE id = 1');
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');

        $result = (new V327TitleAddedDatesFromFiles())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(self::JAN_2020, $this->titleDates()[1]);
    }

    private const int ADDED_SINCE = CurrentSchema::ADDED_DATE_FILE_SINCE;

    #[DataProvider('failures')]
    public function testFailureRollsBackTheWholeStep(string $needle): void
    {
        $this->asBefore();
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, 1, '/m/A/a.mkv', 'a.mkv', 'mkv', 1, " . self::JAN_2020 . ", 'now')");
        $this->db->failNext('exec', $needle);

        $result = (new V327TitleAddedDatesFromFiles())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isFailure());
        self::assertSame([1 => null, 2 => null, 3 => null], $this->titleDates());
        self::assertSame(['mediaserver_titles_added_inserted'], $this->column("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name IN ('"
            . implode("', '", CurrentSchema::TITLE_ADDED_DATE_TRIGGERS) . "')"));
    }

    /** @return array<string, array{string}> */
    public static function failures(): array
    {
        return [
            'begin'   => ['BEGIN IMMEDIATE'],
            'drop'    => ['DROP TRIGGER IF EXISTS mediaserver_titles_added_inserted'],
            'trigger' => ['CREATE TRIGGER IF NOT EXISTS media_files_title_added_updated'],
            'fill'    => ['UPDATE media_titles SET added_at'],
            'commit'  => ['COMMIT'],
        ];
    }

    /**
     * Returns the title triggers to the shape before the step: no file triggers, and one title
     * trigger of the old kind standing for the six, which does nothing here.
     */
    private function asBefore(): void
    {
        foreach (CurrentSchema::TITLE_ADDED_DATE_TRIGGERS as $trigger) {
            $this->exec("DROP TRIGGER {$trigger}");
        }
        $this->exec('CREATE TRIGGER mediaserver_titles_added_inserted AFTER INSERT ON mediaserver_titles BEGIN SELECT 1; END');
    }

    private function insertFile(int $id, int $itemId, int $mtime): void
    {
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES ({$id}, {$itemId}, '/m/f{$id}.mkv', 'f{$id}.mkv', 'mkv', 1, {$mtime}, 'now')");
    }

    /** @return array<int, int|null> */
    private function titleDates(): array
    {
        $result = $this->db->query('SELECT id, added_at FROM media_titles ORDER BY id');
        self::assertNotFalse($result);
        $pairs = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $pairs[RowCast::int($row[0] ?? null)] = RowCast::nullableInt($row[1] ?? null);
        }

        return $pairs;
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $values = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = RowCast::string($row[0] ?? null);
        }

        return $values;
    }

    private function epoch(string $utc): int
    {
        return (int) strtotime($utc . ' UTC');
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
