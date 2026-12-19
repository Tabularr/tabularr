<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V330FileAddedDatesFromServersInUse;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\OwedTablesBeforeTheLedger;

/**
 * Pins a file's File Added date to the media servers in use: the triggers that leave out a
 * server that is off, the record a server turned off or on leaves for the background run, and
 * the step that records every server already off on a database from before and makes the table
 * where a save records a connection whose titles owe a merge, atomically.
 *
 * Plex (1) and Jellyfin (2) both hold file 1, Plex alone holds file 2, and Sonarr (3) holds none.
 */
final class V330FileAddedDatesFromServersInUseTest extends TestCase
{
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
        // The step was written against the owed tables V363 later moved into the owed work ledger.
        OwedTablesBeforeTheLedger::create($this->db);
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'plex', 'Plex', 'plex'), (2, 'jellyfin', 'Jellyfin', 'jellyfin'), (3, 'sonarr', 'Sonarr', 'sonarr')");
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/m/a.mkv', 'a.mkv', 'mkv', 1, 0, 'now'), (2, '/m/b.mkv', 'b.mkv', 'mkv', 1, 0, 'now')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testASyncOfAServerThatIsOffDatesNoFile(): void
    {
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        $this->seedFiles();
        self::assertSame([1 => $this->epoch('2024-12-01 00:00:00'), 2 => $this->epoch('2025-03-01 00:00:00')], $this->fileDates(), 'Jellyfin is off, so its earlier date counts for nothing.');

        // A changed date of a server that is off leaves the date alone, and one of a server in use moves it.
        $this->exec("UPDATE mediaserver_files SET remote_added_at = '2020-01-01 00:00:00' WHERE id = 3");
        self::assertSame($this->epoch('2024-12-01 00:00:00'), $this->fileDates()[1]);
        $this->exec("UPDATE mediaserver_files SET remote_added_at = '2024-06-01 00:00:00' WHERE id = 1");
        self::assertSame($this->epoch('2024-06-01 00:00:00'), $this->fileDates()[1]);

        // Plex deleted, the file keeps no date from Plex's next sync either.
        $this->exec("UPDATE connections SET deleted_at = 'now' WHERE id = 1");
        $this->exec("INSERT INTO mediaserver_files (id, media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at)
            VALUES (9, 2, 1, 'plex', 'p9', '2019-01-01 00:00:00', 'now', 'now')");
        self::assertSame($this->epoch('2025-03-01 00:00:00'), $this->fileDates()[2], 'The earlier date of a deleted Plex counts for nothing.');
    }

    public function testAServerTurnedOffOrOnOwesItsFilesANewDateFromTheFirstFile(): void
    {
        $this->seedFiles();
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 3');
        self::assertSame([2 => 0], $this->owed(), 'Sonarr holds no file row, so it owes nothing.');

        // The run reached file 1, and the server is turned on again, so it starts from the first file.
        $this->exec('UPDATE connection_owed_file_dates SET after_file_id = 1');
        $this->exec("UPDATE connections SET name = 'Renamed' WHERE id = 2");
        self::assertSame([2 => 1], $this->owed(), 'A save that keeps the server on or off owes nothing new.');
        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 2');
        self::assertSame([2 => 0], $this->owed());

        $this->exec("UPDATE connections SET deleted_at = 'now' WHERE id = 1");
        self::assertSame([1 => 0, 2 => 0], $this->owed());
        // The trigger dates no file itself, so file 1 keeps Jellyfin's date until the background run.
        self::assertSame($this->epoch('2023-07-01 00:00:00'), $this->fileDates()[1]);
    }

    public function testTheStepRecordsEveryServerAlreadyOffAndMakesTheNewTriggers(): void
    {
        $this->seedFiles();
        $this->asBefore();
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 3');
        $this->exec("INSERT INTO connections (id, config_key, name, type, deleted_at) VALUES (4, 'emby', 'Emby', 'emby', 'now')");
        $this->exec("INSERT INTO mediaserver_files (id, media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at)
            VALUES (5, 2, 4, 'emby', 'e5', '2018-01-01 00:00:00', 'now', 'now')");
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_server_added_dates WHERE media_file_id = 2 AND added_at = ' . $this->epoch('2018-01-01 00:00:00')), 'The old trigger counts a deleted Emby.');

        $step = new V330FileAddedDatesFromServersInUse();
        self::assertSame(330, $step->targetVersion());
        self::assertNotSame('', $step->describe());
        foreach ([1, 2] as $run) {
            $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
            self::assertTrue($result->isSuccess(), "Run {$run}: " . $result->getMessage());
            self::assertSame([2 => 0, 4 => 0], $this->owed(), "Run {$run}: Jellyfin is off and Emby deleted, and Sonarr holds no file.");
        }

        // The new triggers are in place: a later row of a server that is off dates nothing.
        $this->exec("INSERT INTO mediaserver_files (id, media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at)
            VALUES (6, 2, 2, 'jellyfin', 'j6', '2017-01-01 00:00:00', 'now', 'now')");
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_server_added_dates WHERE added_at = ' . $this->epoch('2017-01-01 00:00:00')));
        foreach (CurrentSchema::FILE_ADDED_DATE_TRIGGERS as $trigger) {
            self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = '{$trigger}'"), $trigger);
        }
        self::assertSame(
            'id,connection_id',
            $this->db->querySingle("SELECT group_concat(name) FROM (SELECT name FROM pragma_table_info('connection_owed_title_merges') ORDER BY cid)"),
            'The step makes the table where a save records a connection whose titles owe a merge, which V363 later moves into the owed work ledger.',
        );
    }

    #[DataProvider('failures')]
    public function testFailureRollsBackTheWholeStep(string $needle): void
    {
        $this->seedFiles();
        $this->asBefore();
        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 2');
        $this->db->failNext('exec', $needle);

        $result = (new V330FileAddedDatesFromServersInUse())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isFailure());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('connection_owed_file_dates', 'connections_file_added_in_use', 'connection_owed_title_merges')"));
        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'mediaserver_files_added_inserted'"), 'The trigger from before stays.');
    }

    /** @return array<string, array{string}> */
    public static function failures(): array
    {
        return [
            'begin'   => ['BEGIN IMMEDIATE'],
            'drop'    => ['DROP TRIGGER IF EXISTS mediaserver_files_added_deleted'],
            'table'   => ['CREATE TABLE IF NOT EXISTS connection_owed_file_dates'],
            'record'  => ['INSERT INTO connection_owed_file_dates (connection_id, after_file_id)'],
            'titles'  => ['CREATE TABLE IF NOT EXISTS connection_owed_title_merges'],
            'commit'  => ['COMMIT'],
        ];
    }

    /** Returns the file date triggers to their V150 shape and drops what this step adds. */
    private function asBefore(): void
    {
        foreach (CurrentSchema::FILE_ADDED_DATE_TRIGGERS as $trigger) {
            $this->exec("DROP TRIGGER {$trigger}");
        }
        $this->exec('DROP TABLE connection_owed_file_dates');
        $this->exec('DROP TABLE connection_owed_title_merges');
        foreach (CurrentSchema::addedDateStatements() as $sql) {
            if (str_contains($sql, 'ON mediaserver_files')) {
                $this->exec($sql);
            }
        }
    }

    /** Plex dates file 1 2024-12-01 and 2025-01-15 and file 2 2025-03-01, Jellyfin file 1 2023-07-01. */
    private function seedFiles(): void
    {
        $this->exec("INSERT INTO mediaserver_files (id, media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 1, 'plex', 'p1', '2025-01-15 08:00:00', 'now', 'now'),
            (2, 2, 1, 'plex', 'p2', '2025-03-01 00:00:00', 'now', 'now'),
            (3, 1, 2, 'jellyfin', 'j3', '2023-07-01 00:00:00', 'now', 'now'),
            (4, 1, 1, 'plex', 'p4', '2024-12-01 00:00:00', 'now', 'now')");
    }

    /** @return array<int, int> */
    private function fileDates(): array
    {
        return $this->pairs('SELECT media_file_id, added_at FROM media_file_server_added_dates ORDER BY media_file_id');
    }

    /** @return array<int, int> */
    private function owed(): array
    {
        return $this->pairs('SELECT connection_id, after_file_id FROM connection_owed_file_dates ORDER BY connection_id');
    }

    /** @return array<int, int> */
    private function pairs(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $pairs = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $pairs[RowCast::int($row[0])] = RowCast::int($row[1]);
        }

        return $pairs;
    }

    private function epoch(string $date): int
    {
        return RowCast::int($this->db->querySingle("SELECT CAST(strftime('%s', '{$date}') AS INTEGER)"));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
