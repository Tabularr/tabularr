<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V202MediaServerEpisodeIds;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V202 adds the media servers' episode ids and orders, and rebuilds the provider episodes so one
 * number may hold several. Every row, id, statistic and sequence stays, and a title numbered from
 * a TMDB group is asked again.
 */
final class V202MediaServerEpisodeIdsTest extends TestCase
{
    private SqliteConnection $db;
    private SchemaDdlOperations $ddl;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->ddl = new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY)');
        $this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY)');
        $this->db->exec('INSERT INTO media_titles VALUES (1), (2), (3), (4)');
        $this->db->exec('INSERT INTO connections VALUES (3)');
        $this->db->exec('CREATE TABLE mediaserver_titles (id INTEGER PRIMARY KEY, episode_order TEXT)');
        $this->db->exec('CREATE TABLE mediaserver_entries (id INTEGER PRIMARY KEY, guid TEXT)');
        $this->db->exec("INSERT INTO mediaserver_titles VALUES (1, 'dvd')");
        $this->db->exec('CREATE TABLE metadataprovider_titles (id INTEGER PRIMARY KEY, service TEXT, episode_order TEXT, episode_order_request TEXT, episodes_fetched_at TEXT)');
        // The V201 shape.
        $this->db->exec('CREATE TABLE metadataprovider_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, media_title_id INTEGER NOT NULL, connection_id INTEGER NOT NULL, service TEXT NOT NULL,
            season_number INTEGER NOT NULL, episode_number INTEGER NOT NULL, absolute_number INTEGER, provider_id TEXT, name TEXT, air_date TEXT, duration REAL, fetched_at TEXT NOT NULL,
            created_at TEXT NOT NULL, updated_at TEXT NOT NULL, still_path TEXT, UNIQUE (media_title_id, connection_id, season_number, episode_number),
            FOREIGN KEY (media_title_id) REFERENCES media_titles(id), FOREIGN KEY (connection_id) REFERENCES connections(id))');
        foreach (CurrentSchema::METADATA_PROVIDER_ENTRIES_INDEXES as $sql) {
            $this->db->exec($sql);
        }
        foreach ([[5, 1], [6, 2]] as [$id, $number]) {
            $this->db->exec("INSERT INTO metadataprovider_entries (id, media_title_id, connection_id, service, season_number, episode_number, absolute_number, provider_id, name, air_date, duration, still_path, fetched_at, created_at, updated_at)
                VALUES ({$id}, 1, 3, 'themoviedb', 1, {$number}, {$number}, 'p{$number}', 'Name {$number}', '2026-01-01', 60.0, '/s{$number}.jpg', 'f', 'c', 'u')");
        }
        $this->db->exec("INSERT INTO metadataprovider_entries (id, media_title_id, connection_id, service, season_number, episode_number, fetched_at, created_at, updated_at) VALUES (40, 1, 3, 'x', 9, 9, 'f', 'c', 'u')");
        $this->db->exec('DELETE FROM metadataprovider_entries WHERE id = 40');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryProviderEpisodeStaysAndOneNumberMayHoldSeveral(): void
    {
        $this->db->exec('ANALYZE');
        $before = $this->rows('SELECT id, season_number, episode_number, absolute_number, provider_id, name, air_date, duration, still_path, fetched_at, created_at, updated_at FROM metadataprovider_entries ORDER BY id');
        $statistics = $this->rows("SELECT idx, stat FROM sqlite_stat1 WHERE tbl = 'metadataprovider_entries' AND idx NOT LIKE 'sqlite_autoindex%' ORDER BY idx");

        $this->apply();
        $this->apply();

        self::assertSame($before, $this->rows('SELECT id, season_number, episode_number, absolute_number, provider_id, name, air_date, duration, still_path, fetched_at, created_at, updated_at FROM metadataprovider_entries ORDER BY id'));
        self::assertSame([['position' => 1], ['position' => 1]], $this->rows('SELECT position FROM metadataprovider_entries'));
        self::assertSame($statistics, $this->rows("SELECT idx, stat FROM sqlite_stat1 WHERE tbl = 'metadataprovider_entries' AND idx NOT LIKE 'sqlite_autoindex%' ORDER BY idx"));
        self::assertNotSame([], $statistics);
        $unique = $this->rows("SELECT stat FROM sqlite_stat1 WHERE idx = 'sqlite_autoindex_metadataprovider_entries_1'");
        self::assertSame([['stat' => '2 2 2 2 1 1']], $unique, 'One value per column of the key, position the last.');
        self::assertSame(2, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_metadataprovider_entries_%'"));

        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, position, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', 1, 1, 2, 'f', 'c', 'u')"));
        self::assertSame(41, $this->db->lastInsertRowID(), 'The sequence stays past an id that was used.');
    }

    public function testADatabaseNeverAnalyzedIsRebuiltToo(): void
    {
        $this->apply();

        self::assertTrue($this->ddl->columnExists('metadataprovider_entries', 'position'));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM metadataprovider_entries'));
    }

    public function testTheMediaServerColumnsArriveEmptyAndNothingStoredChanges(): void
    {
        $this->apply();

        foreach (['tmdb_id', 'tvdb_id', 'imdb_id'] as $column) {
            self::assertTrue($this->ddl->columnExists('mediaserver_entries', $column));
        }
        self::assertSame(
            [['episode_order' => 'dvd', 'episode_order_group' => null, 'remote_episode_order' => null, 'remote_episode_order_name' => null]],
            $this->rows('SELECT episode_order, episode_order_group, remote_episode_order, remote_episode_order_name FROM mediaserver_titles'),
        );
    }

    /** An incremental Jellyfin or Emby walk reads only what was saved since, which no unchanged episode was. */
    public function testALibraryOfSeriesIsReadInFullByTheNextScanAndUpdate(): void
    {
        $this->db->exec('CREATE TABLE mediaserver_libraries (id INTEGER PRIMARY KEY, service TEXT, library_type TEXT, remote_saved_watermark INTEGER, walked_entry_total INTEGER)');
        $this->db->exec("INSERT INTO mediaserver_libraries VALUES (1, 'jellyfin', 'tvshows', 5, 6), (2, 'emby', NULL, 5, 6), (3, 'jellyfin', 'movies', 5, 6), (4, 'emby', 'music', 5, 6), (5, 'plex', 'show', 5, 6)");

        $this->apply();

        self::assertSame(
            [1 => null, 2 => null, 3 => 5, 4 => 5, 5 => 5],
            array_column($this->rows('SELECT id, remote_saved_watermark FROM mediaserver_libraries'), 'remote_saved_watermark', 'id'),
        );
        self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM mediaserver_libraries WHERE walked_entry_total = 6'));
    }

    public function testATitleNumberedFromATmdbGroupIsAskedAgain(): void
    {
        $this->db->exec("INSERT INTO metadataprovider_titles VALUES
            (1, 'themoviedb', 'aired', 'aired', 'f'), (2, 'themoviedb', 'dvd', 'dvd', 'f'), (3, 'themoviedb', 'absolute', 'absolute', 'f'),
            (4, 'themoviedb', 'alternate', 'alternate:Seasons', 'f'), (5, 'themoviedb', 'absolute', 'id:g-1', 'f'), (6, 'thetvdb', 'dvd', 'dvd', 'f')");

        $this->apply();

        self::assertSame(
            [1 => 'aired', 2 => null, 3 => 'absolute', 4 => null, 5 => null, 6 => 'dvd'],
            array_column($this->rows('SELECT id, episode_order_request FROM metadataprovider_titles ORDER BY id'), 'episode_order_request', 'id'),
        );
    }

    private function apply(): void
    {
        $step = new V202MediaServerEpisodeIds();
        self::assertSame(202, $step->targetVersion());
        $result = $step->apply($this->db, $this->ddl, self::createStub(LoggerInterface::class));
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = $result->fetchAll(SQLITE3_ASSOC);
        self::assertNotFalse($rows);

        return $rows;
    }
}
