<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R86OwedReadCountsWithoutOldPlexRequests;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/RuntimeSteps/R86OwedReadCountsWithoutOldPlexRequests.php
 *
 * The step drops the `plex_provider_requests` table and its three indexes that a runtime.db of
 * 0.1.0.19278~beta kept beside `mediaserver_provider_requests`, leaves the table Recent Requests
 * reads, and counts every write to the owed title reads, and a second run changes nothing.
 */
final class R86OwedReadCountsWithoutOldPlexRequestsTest extends TestCase
{
    private SqliteConnection $main;

    protected function setUp(): void
    {
        $this->main = new SqliteConnection(':memory:');
        self::assertTrue($this->main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($this->main);
        // What R67 made on 0.1.0.19278~beta, before the table took the name of its family.
        foreach ([
            'CREATE TABLE runtime.plex_provider_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT, asked_at INTEGER NOT NULL, server_id TEXT NOT NULL, server TEXT NOT NULL,
                kind TEXT NOT NULL, title_id INTEGER, season INTEGER, episode INTEGER, asked_name TEXT, outcome TEXT NOT NULL,
                items INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX runtime.idx_plex_provider_requests_asked ON plex_provider_requests(asked_at)',
            'CREATE INDEX runtime.idx_plex_provider_requests_server ON plex_provider_requests(server_id, id)',
            'CREATE INDEX runtime.idx_plex_provider_requests_outcome ON plex_provider_requests(outcome, id)',
            "INSERT INTO runtime.plex_provider_requests (asked_at, server_id, server, kind, outcome) VALUES (1, 'a', 'Attic', 'match', 'answered')",
        ] as $sql) {
            self::assertTrue($this->main->exec($sql), $sql);
        }
        foreach (['DROP TRIGGER runtime.app_table_changes_mediamanager_owed_reads_inserted', 'DROP TRIGGER runtime.app_table_changes_mediamanager_owed_reads_updated', 'DROP TRIGGER runtime.app_table_changes_mediamanager_owed_reads_deleted', "DELETE FROM runtime.app_table_changes WHERE name = 'mediamanager_owed_reads'"] as $sql) {
            self::assertTrue($this->main->exec($sql), $sql);
        }
    }

    protected function tearDown(): void
    {
        $this->main->close();
    }

    public function testTheOldPlexRequestTableAndItsIndexesAreDropped(): void
    {
        $this->apply();

        self::assertSame([], $this->objectsNamed('%plex_provider_requests%'));
        self::assertSame(
            ['idx_mediaserver_provider_requests_asked', 'idx_mediaserver_provider_requests_connection', 'idx_mediaserver_provider_requests_outcome', 'idx_mediaserver_provider_requests_server', 'mediaserver_provider_requests'],
            $this->objectsNamed('%mediaserver_provider_requests%'),
            'The table Recent Requests reads stays.',
        );
    }

    public function testEveryWriteToTheOwedReadsMovesTheirCountAndASecondRunKeepsIt(): void
    {
        $this->apply();
        $start = $this->changes();

        self::assertTrue($this->main->exec("INSERT INTO runtime.mediamanager_owed_reads (title_path, owed_at) VALUES ('/music/A/B', 'now')"));
        self::assertTrue($this->main->exec("UPDATE runtime.mediamanager_owed_reads SET read_at = 'later', next_read_at = 'later'"));
        self::assertSame($start + 1, $this->changes(), 'A read that changed no count of reads moved nothing.');
        self::assertTrue($this->main->exec('UPDATE runtime.mediamanager_owed_reads SET reads = 1'));
        self::assertTrue($this->main->exec('DELETE FROM runtime.mediamanager_owed_reads'));
        $this->apply();

        self::assertSame($start + 3, $this->changes());
    }

    private function apply(): void
    {
        $step = new R86OwedReadCountsWithoutOldPlexRequests();
        self::assertSame(86, $step->targetVersion());
        self::assertTrue($step->apply($this->main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
    }

    private function changes(): int
    {
        return RowCast::int($this->main->querySingle("SELECT changes FROM runtime.app_table_changes WHERE name = 'mediamanager_owed_reads'"));
    }

    /** @return list<string> */
    private function objectsNamed(string $pattern): array
    {
        $rows = $this->main->query("SELECT name FROM runtime.sqlite_master WHERE name LIKE '" . $pattern . "' ORDER BY name");
        self::assertNotFalse($rows);
        $names = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $names[] = RowCast::string($row['name']);
        }
        $rows->finalize();

        return $names;
    }
}
