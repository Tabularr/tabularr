<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V362LyricsFilesOnTheirSongsLines;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V362LyricsFilesOnTheirSongsLines.php
 *
 * A lyrics file of an album whose line names no song names the song whose file name begins its own,
 * the longest such name winning, in its folder or the folder above a `Subs` folder, and takes the
 * song's track with the link it drops kept. A lyrics file two songs' names begin as long, or whose
 * name differs from its song's in letter case, a cover, a gone song, and a subtitle of a series are
 * left as they are, and a second run changes nothing.
 */
final class V362LyricsFilesOnTheirSongsLinesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';
    private const string ALBUM = '/music/Band/Album/';

    private MainDatabase $main;

    private SqliteConnection $db;

    private int $file = 100;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('lyrics-lines');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES
            (1, 'Album', '/music/Band/Album', 'album', '" . self::THEN . "', '" . self::THEN . "'),
            (2, 'Show', '/tv/Show', 'series', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (5, 1, 1, '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES
            (50, 5, 1, 1, 'Tide', '" . self::THEN . "', '" . self::THEN . "'),
            (51, 5, 1, 2, 'Tide Pool', '" . self::THEN . "', '" . self::THEN . "')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachLyricsFileNamesTheSongItsNameBeginsWith(): void
    {
        $this->line(10, 'media', 1, self::ALBUM . '01 - Tide.flac');
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (50, 10, 1, 1, '" . self::THEN . "')");
        $this->line(11, 'media', 1, self::ALBUM . '02 - Tide Pool.flac');
        $this->line(12, 'media', 1, self::ALBUM . 'CD2/Tide.flac');
        $this->line(13, 'media', 1, self::ALBUM . 'CD2/Tide Pool.mp3');
        $this->line(14, 'media', 1, self::ALBUM . 'CD2/Echo.flac');
        $this->line(15, 'media', 1, self::ALBUM . 'CD2/Echo.mp3');
        $this->line(16, 'media', 1, self::ALBUM . 'CD2/Gone.flac');
        $this->exec("UPDATE media_files SET deleted_at = '" . self::THEN . "' WHERE media_item_id = 16");
        $this->line(17, 'media', 2, '/tv/Show/Show.S01E01.mkv');

        $this->line(20, 'companion', 1, self::ALBUM . '01 - Tide.lrc');
        $this->line(21, 'companion', 1, self::ALBUM . '02 - Tide Pool.en.lrc');
        // The lyrics of the second song linked the first song's track by a number in their name.
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (50, 21, 1, 1, '" . self::THEN . "')");
        $this->line(22, 'companion', 1, self::ALBUM . 'Subs/01 - Tide.lrc');
        $this->line(23, 'companion', 1, self::ALBUM . 'CD2/Tide Pool_lyrics.lrc');
        $this->line(24, 'companion', 1, self::ALBUM . 'CD2/Echo.lrc');
        $this->line(25, 'companion', 1, self::ALBUM . 'CD2/Gone.lrc');
        $this->line(26, 'companion', 1, self::ALBUM . 'CD2/tide.lrc');
        $this->line(27, 'companion', 1, self::ALBUM . '01 - Tide.jpg');
        $this->line(28, 'companion', 2, '/tv/Show/Show.S01E01.srt');

        self::assertTrue($this->apply());

        self::assertSame(
            [[20, 10], [21, 11], [22, 10], [23, 13], [24, null], [25, null], [26, null], [27, null], [28, null]],
            $this->rows('SELECT id, video_item_id FROM media_items WHERE id >= 20 ORDER BY id'),
        );
        self::assertSame([[50, 10], [50, 20], [50, 22]], $this->rows('SELECT media_entry_id, media_item_id FROM media_entry_items ORDER BY media_item_id'), 'each takes its song\'s links');
        self::assertSame([[50, 21]], $this->rows('SELECT media_entry_id, media_item_id FROM media_entry_item_spans'), 'the link it drops is kept');

        $before = $this->rows('SELECT * FROM media_items ORDER BY id');
        self::assertTrue($this->apply());
        self::assertSame($before, $this->rows('SELECT * FROM media_items ORDER BY id'), 'a second run changes nothing');
    }

    private function apply(): bool
    {
        $step = new V362LyricsFilesOnTheirSongsLines();
        self::assertSame(362, $step->targetVersion());

        return $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->isSuccess();
    }

    private function line(int $id, string $kind, int $title, string $path): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$title}, '{$kind}', '" . self::THEN . "', '" . self::THEN . "')");
        $file = ++$this->file;
        $name = basename($path);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
            VALUES ({$file}, {$id}, '{$path}', '{$name}', '{$extension}', {$file}, 1, X'" . dechex($file) . "', '" . self::THEN . "')");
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
