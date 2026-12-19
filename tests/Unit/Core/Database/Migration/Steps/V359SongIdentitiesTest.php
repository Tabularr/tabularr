<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V359SongIdentities;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V359SongIdentities.php
 *
 * A copy a task kept beside its source gets a line of its own while the source keeps its line, its
 * side files, and its checks, a lone side file whose name differs from its video's only in letter
 * case names the video where its folder ignores case and never on a tie, and a second run changes
 * nothing.
 */
final class V359SongIdentitiesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('song-identities');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (5, 1, 1, '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (50, 5, 1, 1, '" . self::THEN . "', '" . self::THEN . "')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A file a task added beside its source and registered on the source's line gets a line of its own that holds the
     * same episode, while the source keeps the line, the subtitle that names it, and its check.
     */
    public function testACopyATaskKeptBesideItsSourceGetsALineOfItsOwn(): void
    {
        $this->item(10, 1, 'media');
        $this->link(10, 50);
        $this->file(100, 10, '/tv/Show/Season 01/Show - S01E01.mkv', 'ed', 100);
        $this->file(101, 10, '/tv/Show/Season 01/Show - S01E01.mp4', 'a2', 80, '2026-12-02 10:00:00');
        $this->item(11, 1, 'companion');
        $this->exec('UPDATE media_items SET video_item_id = 10 WHERE id = 11');
        $this->file(110, 11, '/tv/Show/Season 01/Show - S01E01.en.srt', 'a3', 2);
        $check = $this->check(10);

        self::assertTrue($this->apply());

        $copy = $this->itemOf(101);
        self::assertSame(10, $this->itemOf(100), 'The source keeps its line.');
        self::assertNotSame(10, $copy);
        self::assertSame([[$copy, 'media']], $this->rows("SELECT id, kind FROM media_items WHERE id = {$copy}"));
        self::assertSame([[50, 1]], $this->rows("SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = {$copy}"));
        self::assertSame(10, RowCast::int($this->db->querySingle('SELECT video_item_id FROM media_items WHERE id = 11')), 'The subtitle still names the source.');
        self::assertSame(10, RowCast::int($this->db->querySingle("SELECT media_item_id FROM media_subtitle_checks WHERE id = {$check}")));
    }

    /**
     * A subtitle whose name differs from its video's only in letter case names the video where its
     * folder ignores case, and takes the video's episode, as a scan names it there.
     */
    public function testALoneSideFileNamesItsVideoWithoutCaseWhereTheFolderIgnoresCase(): void
    {
        $this->loneSubtitleBeside(['Show - 2001-05-03.mkv']);

        self::assertTrue($this->apply(true));

        self::assertSame([[13]], $this->rows('SELECT video_item_id FROM media_items WHERE id = 12'));
        self::assertSame([[50, 1]], $this->rows('SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = 12'));
    }

    /**
     * A subtitle the step before put on a line of its own that holds its episode, because its name
     * starts its video's only without case, names the video where its folder ignores case, and its
     * New Subtitles row and the check on it go to the video's line, as a scan places it there.
     */
    public function testASideFileOnItsEpisodeNamesItsVideoWithoutCaseWhereTheFolderIgnoresCase(): void
    {
        $this->item(13, 1, 'media');
        $this->link(13, 50);
        $this->file(130, 13, '/tv/Show/Season 01/Show - S01E01 - Pilot.mkv', 'ed', 100);
        $this->item(12, 1, 'companion');
        $this->link(12, 50);
        $this->file(120, 12, '/tv/Show/Season 01/show - s01e01 - pilot.en.srt', 'e1', 2);
        $check = $this->check(12);
        $this->exec("INSERT INTO media_new_subtitles (media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, media_subtitle_check_id)
            VALUES (12, 120, 'hash', 'file', 'new', '" . self::THEN . "', '" . self::THEN . "', {$check})");

        self::assertTrue($this->apply(true));

        self::assertSame([[13]], $this->rows('SELECT video_item_id FROM media_items WHERE id = 12'));
        self::assertSame([[50, 1]], $this->rows('SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = 12'));
        self::assertSame([], $this->rows('SELECT media_entry_id FROM media_entry_item_spans WHERE media_item_id = 12'), 'The subtitle kept its episode, so nothing went to its past links.');
        self::assertSame([[13, $check]], $this->rows('SELECT media_item_id, media_subtitle_check_id FROM media_new_subtitles WHERE media_file_id = 120'));
        self::assertSame([[13]], $this->rows("SELECT media_item_id FROM media_subtitle_checks WHERE id = {$check}"));
    }

    /** In a folder that tells case apart the names are two names, so the subtitle names no video. */
    public function testALoneSideFileNamesNoVideoWhereTheFolderTellsCaseApart(): void
    {
        $this->loneSubtitleBeside(['Show - 2001-05-03.mkv']);

        self::assertTrue($this->apply(false));

        self::assertSame([[null]], $this->rows('SELECT video_item_id FROM media_items WHERE id = 12'));
    }

    /** Two videos whose names are as long without case leave the subtitle naming neither. */
    public function testALoneSideFileBesideTwoVideosOfOneNameWithoutCaseNamesNeither(): void
    {
        $this->loneSubtitleBeside(['Show - 2001-05-03.mkv', 'SHOW - 2001-05-03.mp4']);

        self::assertTrue($this->apply(true));

        self::assertSame([[null]], $this->rows('SELECT video_item_id FROM media_items WHERE id = 12'));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->item(10, 1, 'media');
        $this->link(10, 50);
        $this->file(100, 10, '/tv/Show/Season 01/Show - S01E01.mkv', 'ed', 100);
        $this->file(101, 10, '/tv/Show/Season 01/Show - S01E01.mp4', 'a2', 80, '2026-12-02 10:00:00');
        self::assertTrue($this->apply());
        $before = $this->rows('SELECT id, media_title_id, part_number, kind, video_item_id FROM media_items ORDER BY id');
        $files = $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id');

        self::assertTrue($this->apply());

        self::assertSame($before, $this->rows('SELECT id, media_title_id, part_number, kind, video_item_id FROM media_items ORDER BY id'));
        self::assertSame($files, $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'));
        self::assertSame([['media_new_subtitles_follow_file']], $this->rows("SELECT name FROM sqlite_master WHERE type = 'trigger' AND name = 'media_new_subtitles_follow_file'"));
    }

    /**
     * A whole album in one file with a cue sheet beside it, linked to the sheet's first track by its
     * tags, gets the rest of the sheet's tracks, in the sheet's order and with its titles, and the
     * sheet's line names the file. A second run changes nothing.
     */
    public function testAWholeAlbumFileTakesTheTracksOfItsCueSheet(): void
    {
        $folder = str_replace('\\', '/', $this->createTemporaryDirectory('song-identities-album')) . '/Kelp/Live (2022)';
        mkdir($folder, 0777, true);
        file_put_contents($folder . '/Live.cue', "FILE \"CDImage.wav\" WAVE\n  TRACK 01 AUDIO\n    TITLE \"Intro\"\n  TRACK 02 AUDIO\n    TITLE \"Tide\"\n  TRACK 03 AUDIO\n");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Live', '{$folder}', 'album', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (7, 3, 1, '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (70, 7, 3, 1, 'Kept', '" . self::THEN . "', '" . self::THEN . "')");
        $this->item(30, 3, 'media');
        $this->link(30, 70);
        $this->file(300, 30, $folder . '/Live.flac', 'f1', 900);
        $this->item(31, 3, 'companion');
        $this->file(310, 31, $folder . '/Live.cue', 'f2', 1);

        self::assertTrue($this->apply());

        self::assertSame([[1, 1, 'Kept'], [2, 2, 'Tide'], [3, 3, null]], $this->rows(
            'SELECT e.number, l.position, e.name FROM media_entry_items l JOIN media_entries e ON e.id = l.media_entry_id WHERE l.media_item_id = 30 ORDER BY l.position',
        ));
        self::assertSame([[30]], $this->rows('SELECT video_item_id FROM media_items WHERE id = 31'));
        self::assertSame(3, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_entry_items WHERE media_item_id = 31')), 'The sheet holds the tracks of its file.');
        self::assertSame([], $this->rows('SELECT media_entry_id FROM media_entry_item_spans WHERE media_item_id = 30'), 'No link was dropped.');
        $links = $this->rows('SELECT media_entry_id, media_item_id, position FROM media_entry_items ORDER BY media_item_id, position');

        self::assertTrue($this->apply());

        self::assertSame($links, $this->rows('SELECT media_entry_id, media_item_id, position FROM media_entry_items ORDER BY media_item_id, position'));
    }

    /** @param list<string> $videos */
    private function loneSubtitleBeside(array $videos): void
    {
        $this->item(12, 1, 'companion');
        $this->file(120, 12, '/tv/Show/Season 2001/show - 2001-05-03.en.srt', 'e1', 2);
        foreach ($videos as $index => $name) {
            $item = 13 + $index;
            $this->item($item, 1, 'media');
            $this->link($item, 50);
            $this->file(130 + $index, $item, '/tv/Show/Season 2001/' . $name, 'e' . (2 + $index), 100 + $index);
        }
    }

    private function apply(bool $ignoresCase = true): bool
    {
        $step = new V359SongIdentities(static fn(string $folder, string $name): bool => $ignoresCase);
        self::assertSame(359, $step->targetVersion());

        return $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->isSuccess();
    }

    private function item(int $id, int $title, string $kind): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$title}, '{$kind}', '" . self::THEN . "', '" . self::THEN . "')");
    }

    private function link(int $item, int $entry): void
    {
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
            SELECT {$entry}, {$item}, media_title_id, 1, '" . self::THEN . "' FROM media_items WHERE id = {$item}");
    }

    private function check(int $item): int
    {
        $this->exec("INSERT INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
            VALUES ({$item}, 'file', 'hash', X'ed', 100, 'checked', '" . self::THEN . "')");

        return RowCast::int($this->db->querySingle('SELECT last_insert_rowid()'));
    }

    private function file(int $id, int $item, string $path, string $hash, int $size, string $created = self::THEN): void
    {
        $name = basename($path);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
            VALUES ({$id}, {$item}, '{$path}', '{$name}', '{$extension}', {$size}, 1, X'{$hash}', '{$created}')");
    }

    private function itemOf(int $file): int
    {
        return RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $file));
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
