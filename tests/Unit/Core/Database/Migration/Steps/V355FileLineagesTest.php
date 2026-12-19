<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V355FileLineages;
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
 * Mirrors: src/Core/Database/Migration/Steps/V355FileLineages.php
 *
 * The step splits every item that held two physical files into one item per file, the line of the
 * newest live video keeping the item's ID, keeps a side file on its own video's line, continues the
 * line of a file a scan found renamed to another episode with the episodes it was on in the link
 * history, puts each check on every line whose video had its bytes, and changes nothing on a second
 * run.
 */
final class V355FileLineagesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';

    private const string LATER = '2026-12-05 10:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('file-lineages');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        BeforeSideFileLines::main($this->db);
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Film', '/movies/Film (2001)', 'movie', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '" . self::THEN . "', '" . self::THEN . "')");
        foreach ([1, 2, 3, 4] as $episode) {
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$episode}, 1, 1, {$episode}, '" . self::THEN . "', '" . self::THEN . "')");
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTwoCopiesOfAnEpisodeGetALineEachAndEachSubtitleStaysWithItsVideo(): void
    {
        $this->item(10, 1, 'entry', [1]);
        $this->file(100, 10, '/tv/Show/Show - S01E01 720p.mkv', 'aa', 700);
        $this->file(101, 10, '/tv/Show/Show - S01E01 720p.en.srt', 'a1', 1);
        $this->file(102, 10, '/tv/Show/Show - S01E01 1080p.mkv', 'bb', 900);
        $this->file(103, 10, '/tv/Show/Show - S01E01 1080p.en.srt', 'b1', 2);
        $this->check(1, 10, 'sub720', 'aa', 700);
        $this->check(2, 10, 'sub1080', 'bb', 900);
        $this->newSubtitle(103, 10, 2);

        self::assertTrue($this->apply());

        // The 1080p file is the newest live video, so its line keeps item 10.
        $items = $this->itemsOf([100, 101, 102, 103]);
        self::assertSame(10, $items[102]);
        self::assertSame(10, $items[103]);
        self::assertNotSame(10, $items[100]);
        self::assertSame($items[100], $items[101], 'A subtitle stays on the line of the video its name starts with.');
        self::assertSame([[1, 1]], $this->links($items[100]), 'The new line holds the same episode at the same position.');
        self::assertSame([[1, 1]], $this->links(10));
        self::assertSame([[10, 'sub1080'], [$items[100], 'sub720']], $this->checks(), 'Each check goes with the line whose video had its bytes.');
        self::assertSame([[103, 10, 2]], $this->newSubtitles());
    }

    public function testACopyWhoseFirstRowHasTheItemsOwnIdGetsALineOfItsOwn(): void
    {
        // An item and a file row can share an ID, which says nothing about which line keeps the item.
        $this->item(100, 1, 'entry', [1]);
        $this->file(100, 100, '/tv/Show/Show - S01E01.mkv', 'aa', 700);
        $this->file(101, 100, '/tv/Show/Show - S01E01 - 1080p.mkv', 'bb', 900);

        self::assertTrue($this->apply());

        $items = $this->itemsOf([100, 101]);
        self::assertSame(100, $items[101], 'The newest live video keeps the item.');
        self::assertNotSame(100, $items[100], 'The other copy is a line of its own.');
    }

    public function testAnUpgradeUnderANewNameIsAnotherFileAndTheNewOneKeepsTheItem(): void
    {
        $this->item(10, 1, 'entry', [2]);
        $this->file(100, 10, '/tv/Show/Show - S01E02 720p.mkv', 'aa', 700, self::THEN, self::LATER, 'missing');
        $this->file(101, 10, '/tv/Show/Show - S01E02 1080p.mkv', 'bb', 900, self::LATER);

        self::assertTrue($this->apply());

        $items = $this->itemsOf([100, 101]);
        self::assertSame(10, $items[101]);
        self::assertNotSame(10, $items[100], 'A file that went missing names no successor, so nothing joins the two on a guess.');
        self::assertSame([[2, 1]], $this->links($items[100]));
    }

    public function testVersionsOfOneFileStayOneLineByPathByEventAndBySecond(): void
    {
        $this->item(10, 1, 'entry', [3]);
        // Changed at its own path, converted by a task, and renamed in the same second.
        $this->file(100, 10, '/tv/Show/Show - S01E03.avi', 'a0', 500, self::THEN, '2026-12-02 10:00:00', 'changed');
        $this->file(101, 10, '/tv/Show/Show - S01E03.avi', 'a1', 510, '2026-12-02 10:00:00', '2026-12-03 10:00:00', 'processed');
        $this->file(102, 10, '/tv/Show/Show - S01E03.mkv', 'a2', 520, '2026-12-03 10:00:00', '2026-12-04 10:00:00', 'renamed');
        $this->file(103, 10, '/tv/Show/Show - S01E03 - Name.mkv', 'a2', 520, '2026-12-04 10:00:00');
        $this->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at) VALUES (101, 102, 'processed', '2026-12-03 10:00:00')");

        self::assertTrue($this->apply());

        self::assertSame([100 => 10, 101 => 10, 102 => 10, 103 => 10], $this->itemsOf([100, 101, 102, 103]));
        self::assertSame(1, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_items')));
    }

    public function testAFileAScanFoundRenamedToAnotherEpisodeContinuesItsLineWithTheEpisodeItWasOnInHistory(): void
    {
        $this->item(10, 1, 'entry', [2]);
        $this->item(11, 1, 'entry', [3]);
        $this->file(100, 10, '/tv/Show/Show - S01E02 - Two.mkv', 'cc', 800, self::THEN, self::LATER, 'renamed');
        $this->file(101, 11, '/tv/Show/Show - S01E03 - Two.mkv', 'cc', 800, self::LATER);
        $this->check(1, 10, 'sub', 'cc', 800);

        self::assertTrue($this->apply());

        self::assertSame([100 => 11, 101 => 11], $this->itemsOf([100, 101]));
        self::assertSame([[2, 11, 1, self::THEN, self::LATER]], $this->history());
        self::assertSame([[11, 'sub']], $this->checks(), 'The check goes with the line whose earlier version had its bytes.');
        self::assertSame([[2, 1]], $this->links(10), 'The item the file left keeps its episode, as an item a file left always does.');
    }

    public function testAVideoRenamedWithItsSubtitlesLeavesOneHistoryRowAndTakesItsMissingSubtitleAndItsMark(): void
    {
        // Rename Files took S01E02 to S01E03 with two of its subtitles, a third had gone missing,
        // and the rename carried the person's check to the new item.
        $this->item(10, 1, 'entry', [2]);
        $this->item(11, 1, 'entry', [3]);
        $this->file(100, 10, '/tv/Show/Show - S01E02 - Two.mkv', 'cc', 800, self::THEN, self::LATER, 'renamed');
        $this->file(101, 10, '/tv/Show/Show - S01E02 - Two.en.srt', 'c1', 10, '2026-12-01 10:00:05', self::LATER, 'renamed');
        $this->file(102, 10, '/tv/Show/Show - S01E02 - Two.en.sdh.srt', 'c2', 11, '2026-12-02 10:00:00', self::LATER, 'renamed');
        $this->file(103, 10, '/tv/Show/Show - S01E02 - Two.fr.srt', 'c3', 12, self::THEN, '2026-12-04 10:00:00', 'missing');
        $this->file(110, 11, '/tv/Show/Show - S01E03 - Two.mkv', 'cc', 800, self::LATER);
        $this->file(111, 11, '/tv/Show/Show - S01E03 - Two.en.srt', 'c1', 10, self::LATER);
        $this->file(112, 11, '/tv/Show/Show - S01E03 - Two.en.sdh.srt', 'c2', 11, self::LATER);
        $this->check(1, 10, 'sub', 'cc', 800);
        $this->check(2, 11, 'sub', 'cc', 800, 'carried');

        self::assertTrue($this->apply());

        self::assertSame([100 => 11, 101 => 11, 102 => 11, 103 => 11, 110 => 11, 111 => 11, 112 => 11], $this->itemsOf([100, 101, 102, 103, 110, 111, 112]));
        self::assertSame([[2, 11, 1, self::THEN, self::LATER]], $this->history(), 'The video and the subtitles renamed with it leave one row for the episode they left.');
        self::assertSame('marked', $this->db->querySingle('SELECT check_kind FROM media_subtitle_checks WHERE media_item_id = 11'), 'The check on the line says a person made it.');
    }

    public function testATwoEpisodeFileRenamedOneEpisodeOnKeepsTheOrderItHeldTheEpisodesIn(): void
    {
        foreach ([5, 6, 7] as $episode) {
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$episode}, 1, 1, {$episode}, '" . self::THEN . "', '" . self::THEN . "')");
        }
        $this->item(12, 1, 'entry', [5, 6]);
        $this->item(13, 1, 'entry', [6, 7]);
        $this->file(120, 12, '/tv/Show/Show - S01E05-E06 - Pair.mkv', 'ee', 900, self::THEN, self::LATER, 'renamed');
        $this->file(130, 13, '/tv/Show/Show - S01E06-E07 - Pair.mkv', 'ee', 900, self::LATER);

        self::assertTrue($this->apply());

        self::assertSame([120 => 13, 130 => 13], $this->itemsOf([120, 130]));
        self::assertSame([[5, 13, 1, self::THEN, self::LATER], [6, 13, 2, self::THEN, self::LATER]], $this->history(), 'Episode 6 was second before and is first now, so the history keeps where it was.');
    }

    public function testARenamedRowWithTwoCandidatesEndsItsLineAndAFilmExtraStaysWhole(): void
    {
        $this->item(10, 1, 'entry', [4]);
        $this->file(100, 10, '/tv/Show/Show - S01E04.mkv', 'dd', 600, self::THEN, self::LATER, 'renamed');
        $this->file(101, 10, '/tv/Show/Show - S01E04 - A.mkv', 'd1', 601, self::LATER);
        $this->file(102, 10, '/tv/Show/Show - S01E04 - B.mkv', 'd2', 602, self::LATER);
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, extra_key, created_at, updated_at) VALUES (20, 2, 'extra', 'film (2001)-trailer', '" . self::THEN . "', '" . self::THEN . "')");
        $this->file(200, 20, '/movies/Film (2001)/Film (2001)-trailer.mkv', 'e1', 300);
        $this->file(201, 20, '/movies/Film (2001)/Film (2001)-trailer.mp4', 'e2', 301);

        self::assertTrue($this->apply());

        $items = $this->itemsOf([100, 101, 102, 200, 201]);
        self::assertCount(3, array_unique([$items[100], $items[101], $items[102]]), 'Nothing moves on a guess.');
        self::assertSame(10, $items[102]);
        self::assertSame([200 => 20, 201 => 20], [200 => $items[200], 201 => $items[201]]);
    }

    public function testASecondRunChangesNothingAndTheTriggerOfTheNewSubtitlesIsBack(): void
    {
        $this->item(10, 1, 'entry', [1]);
        $this->file(100, 10, '/tv/Show/Show - S01E01 720p.mkv', 'aa', 700);
        $this->file(101, 10, '/tv/Show/Show - S01E01 1080p.mkv', 'bb', 900);
        self::assertTrue($this->apply());
        $items = $this->itemsOf([100, 101]);
        $count = RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_items'));

        self::assertTrue($this->apply());

        self::assertSame($items, $this->itemsOf([100, 101]));
        self::assertSame($count, RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_items')));
        self::assertSame(1, RowCast::int($this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name = 'media_new_subtitles_follow_file'")));
    }

    private function apply(): bool
    {
        $step = new V355FileLineages();
        self::assertSame(355, $step->targetVersion());

        return $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->isSuccess();
    }

    /** @param list<int> $entries */
    private function item(int $id, int $title, string $kind, array $entries): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, {$title}, '{$kind}', '" . self::THEN . "', '" . self::THEN . "')");
        foreach ($entries as $index => $entry) {
            $this->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (' . $entry . ", {$id}, {$title}, " . ($index + 1) . ", '" . self::THEN . "')");
        }
    }

    private function file(int $id, int $item, string $path, string $hash, int $size, string $created = self::THEN, ?string $deleted = null, ?string $reason = null): void
    {
        $name = basename($path);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason)
            VALUES ({$id}, {$item}, '{$path}', '{$name}', '{$extension}', {$size}, 1, X'{$hash}', '{$created}', " . ($deleted === null ? 'NULL' : "'{$deleted}'") . ', ' . ($reason === null ? 'NULL' : "'{$reason}'") . ')');
    }

    private function check(int $id, int $item, string $subtitle, string $videoHash, int $videoSize, string $kind = 'marked'): void
    {
        $this->exec("INSERT INTO media_subtitle_checks (id, media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
            VALUES ({$id}, {$item}, 'file', '{$subtitle}', X'{$videoHash}', {$videoSize}, '{$kind}', '" . self::THEN . "')");
    }

    private function newSubtitle(int $file, int $item, int $check): void
    {
        $this->exec("INSERT INTO media_new_subtitles (media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, media_subtitle_check_id)
            VALUES ({$item}, {$file}, 'sub', 'file', 'new', '" . self::THEN . "', '" . self::THEN . "', {$check})");
    }

    /**
     * @param list<int> $files
     * @return array<int, int>
     */
    private function itemsOf(array $files): array
    {
        $items = [];
        foreach ($files as $file) {
            $items[$file] = RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $file));
        }

        return $items;
    }

    /** @return list<list<int|string>> */
    private function links(int $item): array
    {
        return $this->rows('SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = ' . $item . ' ORDER BY position');
    }

    /** @return list<list<int|string>> */
    private function history(): array
    {
        return $this->rows('SELECT media_entry_id, media_item_id, position, started_at, ended_at FROM media_entry_item_spans ORDER BY id');
    }

    /** @return list<list<int|string>> */
    private function checks(): array
    {
        return $this->rows('SELECT media_item_id, subtitle_hash FROM media_subtitle_checks ORDER BY media_item_id, subtitle_hash');
    }

    /** @return list<list<int|string>> */
    private function newSubtitles(): array
    {
        return $this->rows('SELECT media_file_id, media_item_id, media_subtitle_check_id FROM media_new_subtitles ORDER BY id');
    }

    /** @return list<list<int|string>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): int|string => is_int($value) ? $value : RowCast::string($value), $row);
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' ' . $this->db->lastErrorMsg());
    }
}
