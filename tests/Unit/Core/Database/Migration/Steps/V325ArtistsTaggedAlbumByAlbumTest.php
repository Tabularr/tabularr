<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V325ArtistsTaggedAlbumByAlbum;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * The step adds an empty memory of the artists whose albums carry a tag one by one, which goes
 * with its link and says whether the tag was Lidarr's own, and an index over the albums of one
 * Lidarr artist, and a second run adds nothing.
 *
 * The parent tables are the v324 shapes the step meets, reduced to the columns it touches.
 */
final class V325ArtistsTaggedAlbumByAlbumTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        self::assertTrue($this->db->exec(<<<'SQL'
CREATE TABLE tag_mappings (id INTEGER PRIMARY KEY);
CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, connection_id INTEGER NOT NULL, artist_remote_id TEXT);
INSERT INTO tag_mappings (id) VALUES (5), (6);
SQL));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheTableStartsEmptyWithTheArtistIndexAndASecondRunAddsNothing(): void
    {
        $step = new V325ArtistsTaggedAlbumByAlbum();
        self::assertSame(325, $step->targetVersion());

        $this->apply();
        $this->apply();

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_mapping_split_artists'));
        self::assertSame(
            'idx_mediamanager_titles_artist',
            $this->db->querySingle("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'mediamanager_titles'"),
        );
    }

    public function testAnArtistIsRememberedOnceForALinkAndGoesWithIt(): void
    {
        $this->apply();
        $insert = "INSERT INTO tag_mapping_split_artists (mapping_id, artist_remote_id, created_at) VALUES (%d, '%s', '2026-12-14 00:00:00')";

        self::assertTrue($this->db->exec(sprintf($insert, 5, '12')));
        self::assertTrue($this->db->exec(sprintf($insert, 6, '12')));
        self::assertFalse(@$this->db->exec(sprintf($insert, 5, '12')));
        self::assertFalse(@$this->db->exec(sprintf($insert, 99, '12')));

        self::assertTrue($this->db->exec('DELETE FROM tag_mappings WHERE id = 5'));

        self::assertSame('6:12:0', $this->db->querySingle("SELECT group_concat(mapping_id || ':' || artist_remote_id || ':' || is_artist_tag) FROM tag_mapping_split_artists"));
    }

    private function apply(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        self::assertSucceeded((new V325ArtistsTaggedAlbumByAlbum())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger));
    }
}
