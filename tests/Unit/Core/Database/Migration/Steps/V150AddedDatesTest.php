<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V150AddedDates;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\BeforeTitleHistory;
use Tests\Support\MigrationFailureConnection;
use Tests\Support\OwedTablesBeforeTheLedger;

/** Pins the added dates fill, the triggers that keep them and atomic failure, on the real schema. */
final class V150AddedDatesTest extends TestCase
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
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex', 'Plex', 'plex'), (2, 'sonarr', 'Sonarr', 'sonarr')"));
        self::assertTrue($this->db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES
            (1, '/m/A', 'now', 'now'), (2, '/m/B', 'now', 'now'), (3, '/m/C', 'now', 'now')"));
        self::assertTrue($this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (1, '/m/A/a.mkv', 'a.mkv', 'mkv', 1, 0, 'now'), (2, '/m/B/b.mkv', 'b.mkv', 'mkv', 1, 0, 'now')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testFillsTheDatesAnEarlierVersionStored(): void
    {
        $this->downgrade();
        $this->seedSources();

        $step = new V150AddedDates();
        self::assertSame(150, $step->targetVersion());
        foreach ([1, 2] as $run) {
            $result = $step->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));
            self::assertTrue($result->isSuccess(), "Run {$run}: " . $result->getMessage());
            self::assertSame([1 => $this->epoch('2024-03-08 10:00:00'), 2 => null, 3 => null], $this->titleDates());
            self::assertSame([1 => $this->epoch('2025-01-15 08:00:00')], $this->fileDates());
        }
    }

    public function testTriggersKeepATitlesDateTheEarliestOfItsSources(): void
    {
        $this->seedSources();
        self::assertSame([1 => $this->epoch('2024-03-08 10:00:00'), 2 => null, 3 => null], $this->titleDates());

        $this->exec("UPDATE mediaserver_titles SET remote_added_at = '2024-09-01 00:00:00' WHERE id = 1");
        self::assertSame($this->epoch('2024-05-01 00:00:00'), $this->titleDates()[1]);

        // A source moved to another title redates both.
        $this->exec('UPDATE mediamanager_titles SET media_title_id = 3 WHERE id = 1');
        self::assertSame([1 => $this->epoch('2024-09-01 00:00:00'), 2 => null, 3 => $this->epoch('2024-05-01 00:00:00')], $this->titleDates());

        $this->exec('DELETE FROM mediaserver_titles WHERE id = 1');
        self::assertNull($this->titleDates()[1]);
    }

    public function testTriggersKeepAFilesDateTheEarliestItsServersReport(): void
    {
        $this->seedSources();
        self::assertSame([1 => $this->epoch('2025-01-15 08:00:00')], $this->fileDates());

        $this->exec("INSERT INTO mediaserver_files (id, media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at)
            VALUES (4, 1, 1, 'plex', 'f4', '2024-12-01 00:00:00', 'now', 'now')");
        self::assertSame([1 => $this->epoch('2024-12-01 00:00:00')], $this->fileDates());

        $this->exec('DELETE FROM mediaserver_files WHERE id = 4');
        self::assertSame([1 => $this->epoch('2025-01-15 08:00:00')], $this->fileDates());

        // A server row moved to another file redates both, and a file left with no date has no row.
        $this->exec('UPDATE mediaserver_files SET media_file_id = 2 WHERE id IN (1, 2)');
        self::assertSame([2 => $this->epoch('2025-01-15 08:00:00')], $this->fileDates());

        // An unchanged sync writes the same values and leaves the date alone.
        $this->exec("UPDATE mediaserver_files SET remote_added_at = remote_added_at, updated_at = 'later'");
        self::assertSame([2 => $this->epoch('2025-01-15 08:00:00')], $this->fileDates());
    }

    #[DataProvider('failures')]
    public function testFailureRollsBackTheWholeStep(string $needle): void
    {
        $this->downgrade();
        $this->seedSources();
        // The objects of later steps whose names hold the word, as the trigger of a side file's line
        // that follows a link added to its video's, stay; the step's own must be gone.
        $before = $this->db->querySingle("SELECT group_concat(name) FROM (SELECT name FROM sqlite_master WHERE name LIKE '%added%' ORDER BY name)");
        $this->db->failNext('exec', $needle);

        $result = (new V150AddedDates())->apply($this->db, $this->ddl, $this->logger)->log(new ResultHandler($this->logger));

        self::assertTrue($result->isFailure());
        self::assertFalse($this->ddl->columnExists('media_titles', 'added_at'));
        self::assertSame($before, $this->db->querySingle("SELECT group_concat(name) FROM (SELECT name FROM sqlite_master WHERE name LIKE '%added%' ORDER BY name)"));
    }

    /** @return array<string, array{string}> */
    public static function failures(): array
    {
        return [
            'begin'   => ['BEGIN IMMEDIATE'],
            'column'  => ['ADD COLUMN'],
            'trigger' => ['CREATE TRIGGER IF NOT EXISTS mediaserver_titles_added_deleted'],
            'titles'  => ['media_title_id = media_titles.id'],
            'files'   => ["WHERE remote_added_at >= '1990-01-01'"],
            'commit'  => ['COMMIT'],
        ];
    }

    /** Returns the database to its v149 shape, with no column, side table or trigger. */
    private function downgrade(): void
    {
        $names = [];
        $result = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name LIKE '%_added_%' AND name NOT LIKE 'app_table_changes_%'");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $names[] = RowCast::string($row['name'] ?? null);
        }
        // Nine keep the dates from the sources, three keep a title's date from its files, one
        // dates a connection's titles again when it is turned off or on, one owes its files a new
        // date then, and one dates both titles of a line that went to another title.
        self::assertCount(15, $names);
        foreach ($names as $name) {
            $this->exec("DROP TRIGGER {$name}");
        }
        // The change journal arrives with v292, and SQLite refuses to drop a column a trigger names.
        foreach (array_keys(MediaChangeJournal::TABLES) as $table) {
            foreach (['updated', 'deleted', 'inserted'] as $event) {
                $this->exec("DROP TRIGGER IF EXISTS media_changes_{$table}_{$event}");
            }
        }
        BeforeTitleHistory::main($this->db);
        $this->exec('DROP TABLE media_file_server_added_dates');
        $this->exec('DROP TABLE connection_owed_file_dates');
        $this->exec('DROP INDEX idx_media_titles_added_at');
        // V290 indexes the dates a media server or a Servarr app added a row, which v149 did not have either.
        foreach (['idx_mediaserver_titles_added', 'idx_mediaserver_volumes_added', 'idx_mediaserver_entries_added', 'idx_mediamanager_titles_added', 'idx_mediamanager_files_added'] as $index) {
            $this->exec("DROP INDEX {$index}");
        }
        $this->exec('ALTER TABLE media_titles DROP COLUMN added_at');
    }

    /**
     * Title 1 has a media manager and a media server date, title 2 only a placeholder.
     * File 1 has two servers' dates, and file 2 only a placeholder.
     */
    private function seedSources(): void
    {
        $this->exec("INSERT INTO mediamanager_titles (id, media_title_id, connection_id, service, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 2, 'sonarr', '2024-05-01 00:00:00', 'now', 'now'),
            (2, 2, 2, 'sonarr', '0001-01-01 00:00:00', 'now', 'now')");
        $this->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_id, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 1, 'plex', 't1', '2024-03-08 10:00:00', 'now', 'now')");
        $this->exec("INSERT INTO mediaserver_files (id, media_file_id, connection_id, service, remote_file_id, remote_added_at, created_at, updated_at) VALUES
            (1, 1, 1, 'plex', 'f1', '2025-02-01 00:00:00', 'now', 'now'),
            (2, 1, 1, 'plex', 'f2', '2025-01-15 08:00:00', 'now', 'now'),
            (3, 2, 1, 'plex', 'f3', '1900-01-01 00:00:00', 'now', 'now')");
    }

    /** @return array<int, int|null> */
    private function titleDates(): array
    {
        return $this->pairs('SELECT id, added_at FROM media_titles ORDER BY id');
    }

    /** @return array<int, int|null> */
    private function fileDates(): array
    {
        return $this->pairs('SELECT media_file_id, added_at FROM media_file_server_added_dates ORDER BY media_file_id');
    }

    /** @return array<int, int|null> */
    private function pairs(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $pairs = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $pairs[RowCast::int($row[0] ?? null)] = RowCast::nullableInt($row[1] ?? null);
        }

        return $pairs;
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
