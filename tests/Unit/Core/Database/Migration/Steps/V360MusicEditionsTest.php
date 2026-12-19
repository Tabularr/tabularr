<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V360MusicEditions;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V360MusicEditions.php
 *
 * Two releases of an album that hold a song at one disc and number: the song of the release that
 * holds most of the album keeps the track, the other gets a track of its own on its release's
 * edition with its side file and its media server row, the Lidarr row stays, the shared track takes
 * back the title the other song gave it, the disc's key holds the edition, and a second run changes
 * nothing.
 */
final class V360MusicEditionsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';
    private const string STANDARD = 'aaaaaaaa-0000-4000-8000-000000000001';
    private const string DELUXE = 'bbbbbbbb-0000-4000-8000-000000000002';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('music-editions');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        // The shape of v359: no edition, and a disc unique by its title and number.
        $this->exec('DROP INDEX idx_media_volumes_title_number');
        $this->exec('ALTER TABLE media_volumes DROP COLUMN edition');
        $this->exec('CREATE UNIQUE INDEX idx_media_volumes_title_number ON media_volumes(media_title_id, number) WHERE number IS NOT NULL');
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Album', '/music/Band/Album', 'album', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (5, 1, 1, '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (7, 'plex', 'Plex', 'plex'), (8, 'lidarr', 'Lidarr', 'lidarr')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheSongOfTheOtherReleaseGetsATrackOfItsOwn(): void
    {
        // Track 1 holds the standard release's "Opening" and the deluxe release's "Opening (Demo)",
        // and took the demo's title; tracks 2 and 3 hold the standard release alone.
        $this->track(50, 1, 'Opening (Demo)');
        $this->track(51, 2, 'Second');
        $this->track(52, 3, 'Third');
        $this->song(10, 100, 50, self::STANDARD, 'Opening');
        $this->song(11, 101, 51, self::STANDARD, 'Second');
        $this->song(12, 102, 52, self::STANDARD, 'Third');
        $this->song(20, 200, 50, self::DELUXE, 'Opening (Demo)');
        $this->item(21, 'companion');
        // Naming the song gives the lyrics' line the song's track.
        $this->exec('UPDATE media_items SET video_item_id = 20 WHERE id = 21');
        $this->file(210, 21, '/music/Band/Album/01 Opening (Demo).lrc');
        $this->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_id, created_at, updated_at) VALUES (200, 7, 'plex', 'r200', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, created_at, updated_at) VALUES (50, 7, 'plex', 'r200', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, created_at, updated_at) VALUES (50, 8, 'lidarr', '" . self::THEN . "', '" . self::THEN . "')");

        self::assertTrue($this->apply());

        $own = $this->rows("SELECT e.id, v.number, v.edition, e.number, e.name FROM media_entry_items l JOIN media_entries e ON e.id = l.media_entry_id
            JOIN media_volumes v ON v.id = e.media_volume_id WHERE l.media_item_id = 20");
        self::assertCount(1, $own);
        [$entry, $disc, $edition, $number, $name] = $own[0];
        self::assertSame([1, self::DELUXE, 1, 'Opening (Demo)'], [$disc, $edition, $number, $name], 'the demo has disc 1 track 1 of its release');
        self::assertSame([[50]], $this->rows('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = 10'), 'the standard song keeps the track');
        self::assertSame([['Opening', '']], $this->rows('SELECT e.name, v.edition FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id WHERE e.id = 50'), 'the track takes back its own title');
        self::assertSame([[$entry]], $this->rows('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = 21'), 'the lyrics follow the demo');
        self::assertSame([], $this->rows('SELECT media_entry_id, media_item_id FROM media_entry_item_spans ORDER BY media_item_id'), 'the links they left were a wrong merge, so History keeps none');
        self::assertSame([[$entry]], $this->rows("SELECT media_entry_id FROM mediaserver_entries WHERE remote_id = 'r200'"));
        self::assertSame([[50]], $this->rows('SELECT media_entry_id FROM mediamanager_entries'), 'Lidarr reads the album\'s own edition');
        self::assertSame(
            [['CREATE UNIQUE INDEX idx_media_volumes_title_number ON media_volumes(media_title_id, edition, number) WHERE number IS NOT NULL']],
            $this->rows("SELECT sql FROM sqlite_master WHERE name = 'idx_media_volumes_title_number'"),
        );

        $before = $this->rows('SELECT * FROM media_entry_items ORDER BY media_entry_id, media_item_id');
        self::assertTrue($this->apply());
        self::assertSame($before, $this->rows('SELECT * FROM media_entry_items ORDER BY media_entry_id, media_item_id'), 'a second run changes nothing');
        self::assertSame([[4]], $this->rows('SELECT COUNT(*) FROM media_entries'));
    }

    public function testCopiesOfOneReleaseAndSongsNothingTellsApartKeepTheirTrack(): void
    {
        $this->track(50, 1, 'Opening');
        $this->song(10, 100, 50, self::STANDARD, 'Opening');
        $this->song(11, 101, 50, self::STANDARD, 'Opening');
        $this->track(51, 2, 'Second');
        $this->song(12, 102, 51, self::STANDARD, 'Second');
        $this->song(13, 103, 51, null, 'Second');

        self::assertTrue($this->apply());

        self::assertSame([[50, 10], [50, 11], [51, 12], [51, 13]], $this->rows('SELECT media_entry_id, media_item_id FROM media_entry_items ORDER BY media_item_id'));
        self::assertSame([[1]], $this->rows('SELECT COUNT(*) FROM media_volumes'));
    }

    private function apply(): bool
    {
        $step = new V360MusicEditions();
        self::assertSame(360, $step->targetVersion());

        return $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->isSuccess();
    }

    private function track(int $id, int $number, string $name): void
    {
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at)
            VALUES ({$id}, 5, 1, {$number}, '{$name}', '" . self::THEN . "', '" . self::THEN . "')");
    }

    private function song(int $item, int $file, int $entry, ?string $release, string $title): void
    {
        $this->item($item, 'media');
        $this->link($item, $entry);
        $this->file($file, $item, '/music/Band/Album/' . $file . ' ' . $title . '.flac');
        $this->exec('INSERT INTO mediainfo_music_tags (media_file_id, album, track_title, musicbrainz_release_id) VALUES ('
            . $file . ", 'Album', '{$title}', " . ($release === null ? 'NULL' : "'{$release}'") . ')');
    }

    private function item(int $id, string $kind): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, 1, '{$kind}', '" . self::THEN . "', '" . self::THEN . "')");
    }

    private function link(int $item, int $entry): void
    {
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$item}, 1, 1, '" . self::THEN . "')");
    }

    private function file(int $id, int $item, string $path): void
    {
        $name = basename($path);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
            VALUES ({$id}, {$item}, '{$path}', '{$name}', '{$extension}', {$id}, 1, X'" . dechex($id) . "', '" . self::THEN . "')");
    }

    /** @return list<list<int|string|null>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): int|string|null => is_int($value) || $value === null ? $value : RowCast::string($value), $row);
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' ' . $this->db->lastErrorMsg());
    }
}
