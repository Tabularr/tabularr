<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V196MovedTitlePairs;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * V196 creates `moved_title_pairs`, records the pairs a copy then a delete already left, keeps
 * its rows when applied twice, and drops a pair with either title.
 */
final class V196MovedTitlePairsTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, kind TEXT, title_path TEXT, tvdb_id INTEGER, tmdb_id INTEGER, imdb_id TEXT, musicbrainz_release_group_id TEXT)');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, deleted_at TEXT, deleted_reason TEXT)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsOneHundredNinetySix(): void
    {
        self::assertSame(196, (new V196MovedTitlePairs())->targetVersion());
    }

    /**
     * The step records a show whose files all went missing beside its copy, and no pair for a
     * renamed folder, an album under another artist, a differing id or a title still holding a file.
     */
    public function testItRecordsThePairsTheLibraryAlreadyHolds(): void
    {
        $this->title(1, 'series', '/tv/ANIME/Lab Show (2020)', 'tvdb_id', '42', live: false);
        $this->title(2, 'series', '/tv/ANIME-DUB/Lab Show (2020)', 'tvdb_id', '42', live: true);
        $this->title(3, 'series', '/tv/ANIME/Renamed', 'tvdb_id', '43', live: false);
        $this->title(4, 'series', '/tv/ANIME-DUB/Renamed (2021)', 'tvdb_id', '43', live: true);
        $this->title(5, 'album', '/music/Artist A/Greatest Hits', 'musicbrainz_release_group_id', 'ABC', live: false);
        $this->title(6, 'album', '/music2/Artist B/Greatest Hits', 'musicbrainz_release_group_id', 'abc', live: true);
        $this->title(7, 'movie', '/films/Heat (1995)', 'tmdb_id', '949', live: false);
        $this->title(8, 'movie', '/films2/Heat (1995)', 'tmdb_id', '949', live: true);
        $this->db->exec("UPDATE media_titles SET imdb_id = 'tt1' WHERE id = 7");
        $this->db->exec("UPDATE media_titles SET imdb_id = 'tt2' WHERE id = 8");
        $this->title(9, 'movie', '/films/Ran (1985)', 'tmdb_id', '11645', live: true);
        $this->title(10, 'movie', '/films2/Ran (1985)', 'tmdb_id', '11645', live: true);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame([[1, 2]], $this->pairs());
    }

    public function testTheTableIsCreatedOnceAndAPairGoesWithItsTitle(): void
    {
        $this->title(1, 'series', '/tv/A/Show', 'tvdb_id', '42', live: false);
        $this->title(2, 'series', '/tv/B/Show', 'tvdb_id', '42', live: true);

        self::assertTrue($this->apply()->isSuccess());
        self::assertTrue($this->apply()->isSuccess());
        self::assertSame([[1, 2]], $this->pairs());

        $this->db->exec('DELETE FROM media_titles WHERE id = 2');
        self::assertSame([], $this->pairs());
    }

    /**
     * A title counts as gone by its most recently removed file, and a rename is no removal, so
     * a title the user trashed after one earlier rename records no pair.
     */
    public function testATitleTrashedAfterOneEarlierRenameRecordsNoPair(): void
    {
        $this->title(1, 'series', '/tv/A/Show', 'tvdb_id', '42', live: false);
        $this->db->exec("UPDATE media_files SET deleted_reason = 'trashed' WHERE media_item_id = 1");
        $this->db->exec("INSERT INTO media_files (media_item_id, deleted_at, deleted_reason) VALUES (1, '2026-11-01 10:00:00', 'renamed')");
        $this->title(2, 'series', '/tv/B/Show', 'tvdb_id', '42', live: true);
        $this->title(3, 'series', '/tv/A/Moved', 'tvdb_id', '43', live: false);
        $this->db->exec("INSERT INTO media_files (media_item_id, deleted_at, deleted_reason) VALUES (3, '2026-11-01 10:00:00', 'trashed')");
        $this->title(4, 'series', '/tv/B/Moved', 'tvdb_id', '43', live: true);

        self::assertTrue($this->apply()->isSuccess());

        self::assertSame([[3, 4]], $this->pairs(), 'A title whose newest removed file went missing pairs, though an earlier one was trashed.');
    }

    /** @return \App\Core\Models\Result<null> */
    private function apply(): \App\Core\Models\Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V196MovedTitlePairs())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    private function title(int $id, string $kind, string $path, string $idColumn, string $value, bool $live): void
    {
        $stmt = $this->db->prepare("INSERT INTO media_titles (id, kind, title_path, $idColumn) VALUES (:id, :kind, :path, :value)");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':value', $value, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES ($id, $id)");
        $this->db->exec($live
            ? "INSERT INTO media_files (media_item_id) VALUES ($id)"
            : "INSERT INTO media_files (media_item_id, deleted_at, deleted_reason) VALUES ($id, '2026-11-22 10:00:00', 'missing')");
    }

    /** @return list<array{0: int, 1: int}> */
    private function pairs(): array
    {
        $pairs = [];
        $rows = $this->db->query('SELECT media_title_id, new_media_title_id FROM moved_title_pairs ORDER BY id');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $pairs[] = [\App\Core\Utils\RowCast::int($row[0] ?? null), \App\Core\Utils\RowCast::int($row[1] ?? null)];
        }

        return $pairs;
    }
}
