<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V358SideFileLines;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\BeforeSideFileLines;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V358SideFileLines.php
 *
 * Each side file gets a line of its own that names the video whose name starts its own, or no video
 * where none does, a line's kind becomes `media`, `companion`, or `extra`, a check and a row of the
 * New Subtitles page stay on the video's line, every ID and the table's high-water mark are kept,
 * and a second run changes nothing.
 */
final class V358SideFileLinesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';

    /** The lone side files of the test that names many, ten to a series. */
    private const int LONE = 40000;

    private const int SERIES = self::LONE / 10;

    /** The subtitles, each beside its video, of the test that names the videos of one large folder. */
    private const int ONE_FOLDER = 10000;

    /** The subtitles the version before kept on one title item, in the test of the split's pages. */
    private const int ONE_ITEM = 30000;



    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('side-file-lines');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        BeforeSideFileLines::main($this->db);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Film (2001)', '/movies/Film (2001)', 'movie', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (5, 1, 1, '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (50, 5, 1, 1, '" . self::THEN . "', '" . self::THEN . "')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * A subtitle on its episode's line gets a line of its own that names the video and holds the
     * same episode, and its check and its row of the New Subtitles page stay on the video's line.
     */
    public function testASideFileOfAnEpisodeGetsALineThatNamesItsVideo(): void
    {
        $this->item(10, 1, 'entry');
        $this->link(10, 50);
        $this->file(100, 10, '/tv/Show/Season 01/Show - S01E01.mkv', 'a1', 100);
        $this->file(101, 10, '/tv/Show/Season 01/Show - S01E01.en.srt', 'a2', 2);
        $check = $this->check(10);
        $this->exec("INSERT INTO media_new_subtitles (media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at, media_subtitle_check_id, checked_at)
            VALUES (10, 101, 'hash', 'library', 'new', '" . self::THEN . "', {$check}, '" . self::THEN . "')");

        self::assertTrue($this->apply());

        $line = $this->itemOf(101);
        self::assertSame(10, $this->itemOf(100), 'The video keeps its line.');
        self::assertNotSame(10, $line);
        self::assertSame([[$line, 'companion', 10]], $this->rows("SELECT id, kind, video_item_id FROM media_items WHERE id = {$line}"));
        self::assertSame([[50, 1]], $this->rows("SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = {$line}"));
        self::assertSame('media', $this->kindOf(10));
        self::assertSame([[10, $check]], $this->rows('SELECT media_item_id, media_subtitle_check_id FROM media_new_subtitles WHERE media_file_id = 101'));
        self::assertSame(10, RowCast::int($this->db->querySingle("SELECT media_item_id FROM media_subtitle_checks WHERE id = {$check}")));
    }

    /**
     * A subtitle whose name starts with no video's name, beside two copies of its episode, holds the
     * episode and names no video, so it never goes with one copy by a guess.
     */
    public function testASideFileThatNamesNoOneVideoHoldsItsEpisodeOnly(): void
    {
        $this->item(10, 1, 'entry');
        $this->item(11, 1, 'entry');
        $this->link(10, 50);
        $this->link(11, 50);
        $this->file(100, 10, '/tv/Show/Season 01/Show - S01E01 - 720p.mkv', 'b1', 100);
        $this->file(101, 10, '/tv/Show/Season 01/Show - S01E01.en.srt', 'b2', 2);
        $this->file(110, 11, '/tv/Show/Season 01/Show - S01E01 - 1080p.mkv', 'b3', 200);

        self::assertTrue($this->apply());

        $line = $this->itemOf(101);
        self::assertNotContains($line, [10, 11]);
        self::assertSame([[$line, 'companion', null]], $this->rows("SELECT id, kind, video_item_id FROM media_items WHERE id = {$line}"));
        self::assertSame([[50, 1]], $this->rows("SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = {$line}"));
    }

    /**
     * A film's NFO file names the film and its poster names nothing, so each has a line of its
     * own, and a line that holds only a cover becomes a side file's line.
     */
    public function testEachSideFileOfAFilmHasALineAndALineOfSideFilesAloneIsACompanion(): void
    {
        $this->item(20, 2, 'title');
        $this->item(30, 2, 'dedicated');
        $this->file(200, 20, '/movies/Film (2001)/Film (2001).mkv', 'c1', 300);
        $this->file(201, 20, '/movies/Film (2001)/Film (2001).nfo', 'c2', 3);
        $this->file(202, 20, '/movies/Film (2001)/poster.jpg', 'c3', 4);
        $this->file(300, 30, '/movies/Film (2001)/cover.jpg', 'c4', 5);

        self::assertTrue($this->apply());

        $nfo = $this->itemOf(201);
        $poster = $this->itemOf(202);
        self::assertSame(20, $this->itemOf(200));
        self::assertCount(3, array_unique([20, $nfo, $poster]));
        self::assertSame([['companion', 20]], $this->rows("SELECT kind, video_item_id FROM media_items WHERE id = {$nfo}"));
        self::assertSame([['companion', null]], $this->rows("SELECT kind, video_item_id FROM media_items WHERE id = {$poster}"));
        self::assertSame([[30, 'companion', null]], $this->rows('SELECT id, kind, video_item_id FROM media_items WHERE id = 30'));
        self::assertSame('media', $this->kindOf(20));
    }

    /** Every kind of the version before becomes `media`, an extra stays an extra, and no ID changes. */
    public function testTheKindsBecomeMediaAndExtraAndEveryIdIsKept(): void
    {
        $this->item(10, 1, 'entry');
        $this->item(20, 2, 'title');
        $this->item(30, 2, 'dedicated');
        $this->exec("INSERT INTO media_title_extras (id, media_title_id, extra_key, created_at, updated_at) VALUES (7, 2, 'trailers/teaser', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, extra_key, media_title_extra_id, created_at, updated_at) VALUES (40, 2, 'extra', 'trailers/teaser', 7, '" . self::THEN . "', '" . self::THEN . "')");
        $this->file(100, 10, '/tv/Show/Season 01/Show - S01E01.mkv', 'd1', 100);
        $this->file(200, 20, '/movies/Film (2001)/Film (2001).mkv', 'd2', 200);
        $this->file(300, 30, '/movies/Film (2001)/Other.mkv', 'd3', 300);
        $this->file(400, 40, '/movies/Film (2001)/Trailers/Teaser.mkv', 'd4', 400);
        $this->exec("UPDATE sqlite_sequence SET seq = 900 WHERE name = 'media_items'");

        self::assertTrue($this->apply());

        self::assertSame(
            [[10, 'media'], [20, 'media'], [30, 'media'], [40, 'extra']],
            $this->rows('SELECT id, kind FROM media_items ORDER BY id'),
        );
        self::assertSame(900, RowCast::int($this->db->querySingle("SELECT seq FROM sqlite_sequence WHERE name = 'media_items'")));
    }

    /** A second run changes nothing, and the triggers of the side files' lines are there. */
    public function testASecondRunChangesNothingAndTheTriggersAreThere(): void
    {
        $this->item(10, 1, 'entry');
        $this->link(10, 50);
        $this->file(100, 10, '/tv/Show/Season 01/Show - S01E01.mkv', 'e1', 100);
        $this->file(101, 10, '/tv/Show/Season 01/Show - S01E01.en.srt', 'e2', 2);
        self::assertTrue($this->apply());
        $lines = $this->rows('SELECT id, kind, video_item_id FROM media_items ORDER BY id');

        self::assertTrue($this->apply());

        self::assertSame($lines, $this->rows('SELECT id, kind, video_item_id FROM media_items ORDER BY id'));
        foreach (['media_new_subtitles_follow_file', 'media_items_side_files_follow_link_added', 'media_items_side_files_follow_line', 'media_files_side_files_follow_video'] as $trigger) {
            self::assertSame(1, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = '{$trigger}'")), $trigger);
        }
        self::assertSame(1, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'idx_media_items_video'")));
    }

    /** After the step, a video that gains an episode takes its side files' lines along. */
    public function testAfterTheStepASideFileFollowsItsVideoOntoAnEpisode(): void
    {
        $this->item(10, 1, 'dedicated');
        $this->file(100, 10, '/tv/Show/Season 01/Show - 2001-05-02.mkv', 'f1', 100);
        $this->file(101, 10, '/tv/Show/Season 01/Show - 2001-05-02.en.srt', 'f2', 2);
        self::assertTrue($this->apply());
        $line = $this->itemOf(101);
        self::assertSame([[10]], $this->rows("SELECT video_item_id FROM media_items WHERE id = {$line}"));

        $this->link(10, 50);

        self::assertSame([[50, 1]], $this->rows("SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = {$line}"));
    }

    /**
     * A subtitle the version before kept on its title's item, apart from the item of its video that no
     * episode was known for yet, names that video after the step, and follows it onto the episode
     * that Sonarr's placement gives the video later.
     */
    public function testASideFileOnTheTitlesItemNamesTheVideoInItsFolderWhoseNameStartsItsOwn(): void
    {
        $this->item(12, 1, 'title');
        $this->item(13, 1, 'dedicated');
        $this->file(120, 12, '/tv/Show/Season 2001/Show - 2001-05-02.en.srt', 'd1', 2);
        $this->file(121, 12, '/tv/Show/poster.jpg', 'd2', 3);
        $this->file(130, 13, '/tv/Show/Season 2001/Show - 2001-05-02.mkv', 'd3', 100);

        self::assertTrue($this->apply());

        $line = $this->itemOf(120);
        self::assertSame([[$line, 'companion', 13]], $this->rows("SELECT id, kind, video_item_id FROM media_items WHERE id = {$line}"));
        $poster = $this->itemOf(121);
        self::assertSame([[null]], $this->rows("SELECT video_item_id FROM media_items WHERE id = {$poster}"), 'A poster names no video.');

        $this->link(13, 50);

        self::assertSame([[50, 1]], $this->rows("SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = {$line}"));
    }

    /**
     * A subtitle in the `Subs` folder of an episode no episode was known for names the video in the
     * folder above, and a track's cover beside its music file stays with the album, because a scan
     * names a side file's video only in a series or a movie.
     */
    public function testASideFileInASubsFolderNamesItsVideoAndATracksCoverStaysWithTheAlbum(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (3, 'Album (2007)', '/music/Artist/Album (2007)', 'music', '" . self::THEN . "', '" . self::THEN . "')");
        $this->item(12, 1, 'title');
        $this->item(13, 1, 'dedicated');
        $this->file(120, 12, '/tv/Show/Season 2001/Subs/Show - 2001-05-04.en.srt', 'f3', 2);
        $this->file(130, 13, '/tv/Show/Season 2001/Show - 2001-05-04.mkv', 'f4', 100);
        $this->item(30, 3, 'title');
        $this->item(31, 3, 'dedicated');
        $this->file(300, 30, '/music/Artist/Album (2007)/02 - Song.png', 'f5', 5);
        $this->file(310, 31, '/music/Artist/Album (2007)/02 - Song.mp3', 'f6', 500);

        self::assertTrue($this->apply());

        self::assertSame([[13]], $this->rows('SELECT video_item_id FROM media_items WHERE id = ' . $this->itemOf(120)));
        self::assertSame([[null]], $this->rows('SELECT video_item_id FROM media_items WHERE id = ' . $this->itemOf(300)), 'A track\'s cover stays with the album.');
    }

    /**
     * A subtitle on its title's item beside two copies of one video whose names are as long, one an
     * MKV and one an MP4 file, names neither, so it never goes with one copy by a guess.
     */
    public function testASideFileOnTheTitlesItemBesideTwoCopiesOfItsVideoNamesNeither(): void
    {
        $this->item(12, 1, 'title');
        $this->item(13, 1, 'dedicated');
        $this->item(14, 1, 'dedicated');
        $this->file(120, 12, '/tv/Show/Season 2001/Show - 2001-05-03.en.srt', 'e1', 2);
        $this->file(130, 13, '/tv/Show/Season 2001/Show - 2001-05-03.mkv', 'e2', 100);
        $this->file(140, 14, '/tv/Show/Season 2001/Show - 2001-05-03.mp4', 'e3', 200);

        self::assertTrue($this->apply());

        $line = $this->itemOf(120);
        self::assertSame([[$line, 'companion', null]], $this->rows("SELECT id, kind, video_item_id FROM media_items WHERE id = {$line}"));
    }


    /**
     * The step holds one lone side file at a time while it names their videos, so 40,000 subtitles
     * that no episode was known for, ten on the title's item of each of 4,000 series, each beside its
     * own video, cost it about 11 MB, as 30,000 and 60,000 do, where holding each costs more than 32 MB,
     * and each still names its video.
     */
    public function testNamingTheVideosOfManyLoneSideFilesHoldsOneAtATime(): void
    {
        $then = "'" . self::THEN . "'";
        $numbers = 'WITH RECURSIVE n(k) AS (SELECT 1 UNION ALL SELECT k + 1 FROM n WHERE k < ' . self::LONE . ')';
        $this->exec("{$numbers} INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
            SELECT 10000 + k, 'Show ' || k, '/tv/Show ' || k, 'series', {$then}, {$then} FROM n WHERE k <= " . self::SERIES);
        $this->exec("{$numbers} INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at)
            SELECT 500000 + k, 10000 + k, 'title', {$then}, {$then} FROM n WHERE k <= " . self::SERIES . "
            UNION ALL SELECT 1000 + k, 10001 + k % " . self::SERIES . ", 'dedicated', {$then}, {$then} FROM n");
        $this->exec("{$numbers} INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
            SELECT 100000 + k, 1000 + k, '/tv/Show ' || (1 + k % " . self::SERIES . ") || '/Season 1/Show - Day ' || k || '.mkv', 'Show - Day ' || k || '.mkv', 'mkv', 100, 1, X'aa' || k, {$then} FROM n
            UNION ALL
            SELECT 200000 + k, 500001 + k % " . self::SERIES . ", '/tv/Show ' || (1 + k % " . self::SERIES . ") || '/Season 1/Show - Day ' || k || '.en.srt', 'Show - Day ' || k || '.en.srt', 'srt', 2, 1, X'bb' || k, {$then} FROM n");
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertTrue($this->apply());

        $grown = memory_get_peak_usage() - $before;
        self::assertSame([[self::LONE]], $this->rows("SELECT count(*) FROM media_items s JOIN media_files f ON f.media_item_id = s.id AND f.id > 200000
            JOIN media_files v ON v.id = f.id - 100000 AND v.media_item_id = s.video_item_id WHERE s.kind = 'companion'"), 'Each subtitle names its own video.');
        self::assertLessThan(16 * 1024 * 1024, $grown, 'The step held ' . intdiv($grown, 1024) . ' KB while it named ' . self::LONE . ' videos.');
    }

    /**
     * The step looks up each video whose name a lone side file's name begins with, so 10,000
     * subtitles beside their 10,000 videos in one folder, as a daily show's season holds them, take a
     * few seconds, where pairing every side file with every video of its folder took minutes.
     */
    public function testLoneSideFilesOfOneLargeFolderNameTheirVideosWithoutReadingTheWholeFolderForEach(): void
    {
        $then = "'" . self::THEN . "'";
        $numbers = 'WITH RECURSIVE n(k) AS (SELECT 1 UNION ALL SELECT k + 1 FROM n WHERE k < ' . self::ONE_FOLDER . ')';
        $this->item(12, 1, 'title');
        $this->exec("{$numbers} INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) SELECT 1000 + k, 1, 'dedicated', {$then}, {$then} FROM n");
        $this->exec("{$numbers} INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
            SELECT 100000 + k, 1000 + k, '/tv/Show/Season 1/Show.' || k || '.720p.mkv', 'Show.' || k || '.720p.mkv', 'mkv', 100, 1, X'aa' || k, {$then} FROM n
            UNION ALL
            SELECT 200000 + k, 12, '/tv/Show/Season 1/Show.' || k || '.720p.en.srt', 'Show.' || k || '.720p.en.srt', 'srt', 2, 1, X'bb' || k, {$then} FROM n");
        $started = hrtime(true);

        self::assertTrue($this->apply());

        $seconds = (hrtime(true) - $started) / 1e9;
        self::assertSame([[self::ONE_FOLDER]], $this->rows("SELECT count(*) FROM media_items s JOIN media_files f ON f.media_item_id = s.id AND f.id > 200000
            JOIN media_files v ON v.id = f.id - 100000 AND v.media_item_id = s.video_item_id WHERE s.kind = 'companion'"), 'Each subtitle names its own video.');
        self::assertLessThan(30.0, $seconds, sprintf('The step took %.1f s to name the videos of %d subtitles in one folder.', $seconds, self::ONE_FOLDER));
    }

    /**
     * The split reads the files of one item in pages, so 30,000 subtitles that the version before
     * kept on one series' title item cost the step no more than a few megabytes, where holding them
     * all at once cost about 56 MB, and each still gets a line of its own that names its video.
     */
    public function testTheSplitOfOneItemOfManySideFilesHoldsAPageAtATime(): void
    {
        $then = "'" . self::THEN . "'";
        $numbers = 'WITH RECURSIVE n(k) AS (SELECT 1 UNION ALL SELECT k + 1 FROM n WHERE k < ' . self::ONE_ITEM . ')';
        $this->item(12, 1, 'title');
        $this->exec("{$numbers} INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) SELECT 1000 + k, 1, 'dedicated', {$then}, {$then} FROM n");
        $this->exec("{$numbers} INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
            SELECT 100000 + k, 1000 + k, '/tv/Show/Season ' || (k / 10) || '/Show - Day ' || k || '.mkv', 'Show - Day ' || k || '.mkv', 'mkv', 100, 1, X'aa' || k, {$then} FROM n
            UNION ALL
            SELECT 200000 + k, 12, '/tv/Show/Season ' || (k / 10) || '/Show - Day ' || k || '.en.srt', 'Show - Day ' || k || '.en.srt', 'srt', 2, 1, X'bb' || k, {$then} FROM n");
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertTrue($this->apply());

        $grown = memory_get_peak_usage() - $before;
        self::assertSame([[self::ONE_ITEM]], $this->rows("SELECT count(*) FROM media_items s JOIN media_files f ON f.media_item_id = s.id AND f.id > 200000
            JOIN media_files v ON v.id = f.id - 100000 AND v.media_item_id = s.video_item_id WHERE s.kind = 'companion'"), 'Each subtitle names its own video.');
        self::assertSame([[self::ONE_ITEM]], $this->rows('SELECT count(DISTINCT media_item_id) FROM media_files WHERE id > 200000'), 'Each subtitle has a line of its own.');
        self::assertLessThan(16 * 1024 * 1024, $grown, 'The step held ' . intdiv($grown, 1024) . ' KB while it split one item of ' . self::ONE_ITEM . ' subtitles.');
    }

    private function apply(): bool
    {
        $step = new V358SideFileLines();
        self::assertSame(358, $step->targetVersion());

        $applied = $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));
        self::assertSame('', $applied->isSuccess() ? '' : $applied->getMessage(), 'The step failed.');

        return $applied->isSuccess();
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

    private function kindOf(int $item): string
    {
        return RowCast::string($this->db->querySingle('SELECT kind FROM media_items WHERE id = ' . $item));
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
