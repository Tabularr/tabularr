<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\MediaServer\MediaServerService;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The per-service groups, executed rather than pattern-matched.
 *
 * The property that matters is which ROW each group's winning-row subquery selects, and
 * a string assertion on the generated SQL cannot show that. So these run the real query
 * against a real database: `plex_title.year` and `jellyfin_title.year` must report their
 * own server and nothing else, whatever rows the other services hold.
 */
final class MediaServerGroupExecutionTest extends TestCase
{
    private function createDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY, filename TEXT, file_path TEXT, file_extension TEXT,
                file_size INTEGER, file_mtime INTEGER, created_at TEXT, directory TEXT,
                media_item_id INTEGER, deleted_at TEXT
            )',
        );
        // The builder emits INDEXED BY for the created_at sort, so the index must exist.
        $db->exec('CREATE INDEX idx_media_files_sort_created_at ON media_files (created_at, id)');
        $db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $db->exec('CREATE TABLE media_entry_items (media_item_id INTEGER, media_entry_id INTEGER, position INTEGER)');
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, kind TEXT)');
        $db->exec(
            'CREATE TABLE mediaserver_titles (
                id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER,
                service TEXT, remote_library_id TEXT, library_type TEXT, year INTEGER, remote_id TEXT,
                matched_another_work INTEGER NOT NULL DEFAULT 0
            )',
        );
        $db->exec('CREATE TABLE mediaserver_libraries (connection_id INTEGER, service TEXT, remote_library_id TEXT, title TEXT)');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 1, deleted_at TEXT)');

        $db->exec("INSERT INTO media_titles (id, kind) VALUES (1, 'movie')");
        $db->exec('INSERT INTO media_items (id, media_title_id) VALUES (1, 1)');
        $db->exec("INSERT INTO media_files (id, filename, file_path, created_at, directory, media_item_id) VALUES (1, 'a.mkv', '/m/a.mkv', '2026-01-01', '/m', 1)");

        return $db;
    }

    private function addSatelliteRow(SqliteConnection $db, int $id, MediaServerService $service, int $year): void
    {
        $db->exec(sprintf(
            "INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_library_id, library_type, year, remote_id)
             VALUES (%d, 1, %d, '%s', '1', 'movie', %d, 'r%d')",
            $id,
            $id,
            $service->value,
            $year,
            $id,
        ));
        $db->exec('INSERT OR IGNORE INTO connections (id) VALUES (' . $id . ')');
    }

    /** @param list<string> $columnKeys
     * @return array<string, mixed>
     */
    private function runQuery(SqliteConnection $db, array $columnKeys): array
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [];

        $query = (new MediaTableQueryBuilder())->buildDataQuery($state, $columnKeys);
        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));
        $result = $runner->fetchAll($query->sql, $query->bindings, 'media-server group', 'test');

        self::assertTrue($result->isSuccess(), 'query must execute: ' . $result->getMessage());
        $rows = $result->getValue();
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /** The baseline: one service's row reaches that service's column. */
    public function testAServiceColumnReportsThatServicesRow(): void
    {
        $db = $this->createDb();
        $this->addSatelliteRow($db, 1, MediaServerService::from('plex'), 1999);

        $row = $this->runQuery($db, ['plex_title.year']);

        self::assertSame(1999, $row['col_plex_title_year']);
    }

    /**
     * With two services holding the same title, each column keeps reporting its own
     * server. This is the behavior that makes "Plex Title to year beside Jellyfin
     * Title to year" meaningful. And the failure it rules out (both columns showing the
     * same number) surfaces no error of its own.
     */
    public function testEachServiceColumnStaysSeparateWhenBothHoldTheTitle(): void
    {
        $db = $this->createDb();
        $this->addSatelliteRow($db, 1, MediaServerService::from('plex'), 1999);
        $this->addSatelliteRow($db, 2, MediaServerService::from('jellyfin'), 2005);

        $row = $this->runQuery($db, ['plex_title.year', 'jellyfin_title.year', 'emby_title.year']);

        self::assertSame(1999, $row['col_plex_title_year']);
        self::assertSame(2005, $row['col_jellyfin_title_year']);
        self::assertNull($row['col_emby_title_year'], 'Emby holds nothing for this title');
    }

    /**
     * A per-service column must be NULL when only another service has a row. The
     * failure this would otherwise produce is a Jellyfin value displayed under a Plex
     * heading, which no error surfaces.
     */
    public function testAGroupIsNullWhenOnlyAnotherServiceHasARow(): void
    {
        $db = $this->createDb();
        $this->addSatelliteRow($db, 1, MediaServerService::from('jellyfin'), 2005);

        $row = $this->runQuery($db, ['plex_title.year', 'jellyfin_title.year']);

        self::assertNull($row['col_plex_title_year'], 'Plex has no row for this title');
        self::assertSame(2005, $row['col_jellyfin_title_year']);
    }

    /**
     * Within one service the tiebreak of the lowest connection_id decides.
     */
    public function testWithinOneServiceTheConnectionTiebreakStillDecides(): void
    {
        $db = $this->createDb();
        // Same service, two connections. Id 2 has the lower connection_id.
        $db->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_library_id, library_type, year, remote_id)
                   VALUES (1, 1, 9, 'plex', '1', 'movie', 1999, 'r1')");
        $db->exec("INSERT INTO mediaserver_titles (id, media_title_id, connection_id, service, remote_library_id, library_type, year, remote_id)
                   VALUES (2, 1, 2, 'plex', '1', 'movie', 1977, 'r2')");
        $db->exec('INSERT INTO connections (id) VALUES (2), (9)');

        $row = $this->runQuery($db, ['plex_title.year']);

        self::assertSame(1977, $row['col_plex_title_year'], 'lowest connection_id wins');

        $db->exec('UPDATE connections SET enabled = 0 WHERE id = 2');

        self::assertSame(1999, $this->runQuery($db, ['plex_title.year'])['col_plex_title_year'], 'the lowest connection in use wins');
    }
}
