<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V368FileKeepsItsLine;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V368FileKeepsItsLine.php
 *
 * The earlier rows of a file that was renamed or moved to another episode come to the line the file is
 * on now, through every rename of it, a gone file whose line it took and a live video that shares its
 * line get lines of their own, and a title of a merge and a rename that cannot be told are left as they
 * are. A step that fails changes nothing, and a second run changes nothing.
 */
final class V368FileKeepsItsLineTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';
    private const string FIRST = '2026-12-02 10:00:00';
    private const string SECOND = '2026-12-03 10:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('file-keeps-line');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        $then = "'" . self::THEN . "', '" . self::THEN . "'";
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', {$then}), (2, 'Other', '/tv/Other', 'series', {$then})");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, {$then}), (2, 2, 1, {$then})");
        // Entry 1N is S01E0N of the first series and entry 2N the same of the second.
        foreach ([1, 2] as $title) {
            for ($number = 1; $number <= 6; $number++) {
                $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES ({$title}{$number}, {$title}, {$title}, {$number}, 'Episode', {$then})");
            }
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAFileRenamedTwiceHasItsVersionsOnTheLineItIsOnNow(): void
    {
        $this->line(1, 1, [11]);
        $this->line(2, 1, [12]);
        $this->line(3, 1, [13]);
        $this->file(100, 1, 'Old.mkv', 'aa', self::THEN, 'changed', self::FIRST);
        $this->file(101, 1, 'E01.mkv', 'bb', self::FIRST, 'renamed', self::SECOND);
        $this->file(102, 2, 'E02.mkv', 'bb', self::SECOND, 'renamed', '2026-12-04 10:00:00');
        $this->file(103, 3, 'E03.mkv', 'bb', '2026-12-04 10:00:00');

        $this->assertApplies();

        self::assertSame([[100, 3], [101, 3], [102, 3], [103, 3]], $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'));
        self::assertSame(
            [[11, 3, self::SECOND], [12, 3, '2026-12-04 10:00:00']],
            $this->rows('SELECT media_entry_id, media_item_id, ended_at FROM media_entry_item_spans ORDER BY media_entry_id'),
            'the episodes it was on stay known',
        );
    }

    public function testAGoneFileWhoseLineWasTakenGetsALineOfItsOwn(): void
    {
        $this->line(1, 1, [12]);
        $this->line(2, 1, [13]);
        $this->file(90, 2, 'Gone.mkv', 'cc', self::THEN, 'missing', self::FIRST);
        $this->check(2, 'cc', 90);
        $this->file(101, 1, 'E02.mkv', 'bb', self::THEN, 'renamed', self::SECOND);
        $this->check(1, 'bb', 101);
        $this->file(102, 2, 'E03.mkv', 'bb', self::SECOND);

        $this->assertApplies();

        self::assertSame([[90, 3], [101, 2], [102, 2]], $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'));
        self::assertSame([[13]], $this->rows('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = 3'), 'the gone file is still a file of its episode');
        self::assertSame([['bb', 2], ['cc', 3]], $this->rows('SELECT DISTINCT lower(hex(video_edge_hash)), media_item_id FROM media_subtitle_checks WHERE (media_item_id = 3) = (lower(hex(video_edge_hash)) = \'cc\') AND media_item_id <> 1 ORDER BY 1'));
    }

    public function testTheEpisodesTellWhichOfTwoEqualFilesARowIs(): void
    {
        // Two equal files renamed in one second, one of them on the same episode before and after.
        $this->line(1, 1, [11]);
        $this->line(2, 1, [12]);
        $this->line(3, 1, [11]);
        $this->line(4, 1, [13]);
        $this->file(101, 1, 'E01 a.mkv', 'bb', self::THEN, 'renamed', self::FIRST);
        $this->file(102, 2, 'E02 a.mkv', 'bb', self::THEN, 'renamed', self::FIRST);
        $this->file(103, 3, 'E01 b.mkv', 'bb', self::FIRST);
        $this->file(104, 4, 'E03 b.mkv', 'bb', self::FIRST);

        $this->assertApplies();

        self::assertSame([[101, 3], [102, 2], [103, 3], [104, 4]], $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'), 'what nothing tells stays');
    }

    public function testATaskThatMovedAFileToAnotherTitleTellsItsNextRowAndTheTitleItLeft(): void
    {
        $this->line(1, 1, [11]);
        $this->line(2, 2, [21]);
        $this->file(101, 1, 'E01.mkv', 'bb', self::THEN, 'moved', self::FIRST);
        $this->file(102, 2, 'Other E01.mkv', 'dd', '2026-12-02 10:00:05');
        $this->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at) VALUES (101, 102, 'moved', '" . self::FIRST . "')");

        $this->assertApplies();

        self::assertSame([[101, 2], [102, 2]], $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'));
        self::assertSame([['title-left', 1, '2', '101', self::FIRST]], $this->rows('SELECT reason, subject_id, subject_path, detail, written_at FROM scan_owed_work_items'));
    }

    public function testATitleOfAMergeIsLeftAsItIs(): void
    {
        $this->line(1, 1, [11]);
        $this->line(2, 1, [12]);
        $this->file(101, 1, 'E01.mkv', 'bb', self::THEN, 'renamed', self::FIRST);
        $this->file(102, 2, 'E02.mkv', 'bb', self::FIRST);
        $this->exec('UPDATE media_titles SET merged_into_id = 1 WHERE id = 2');

        $this->assertApplies();

        self::assertSame([[101, 1], [102, 2]], $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'));
    }

    public function testEachOfTwoLiveVideosOfOneLineHasALineOfItsOwn(): void
    {
        $this->line(1, 1, [11, 12]);
        $this->line(2, 1, [], video: 1);
        $this->line(3, 1, [], video: 1);
        // The first came back after the second had continued its line.
        $this->file(101, 1, 'E01 - A.mkv', 'aa', self::THEN);
        $this->file(102, 1, 'E01 - B old.mkv', 'bb', self::FIRST, 'renamed', self::SECOND);
        $this->file(103, 1, 'E01 - B.mkv', 'bb', self::SECOND);
        $this->file(104, 2, 'E01 - A.en.srt', 'e1', self::THEN);
        $this->file(105, 3, 'E01 - B.en.srt', 'e2', self::SECOND);
        $this->check(1, 'bb', 103);

        $this->assertApplies();

        self::assertSame([[101, 1], [102, 4], [103, 4], [104, 2], [105, 3]], $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'));
        self::assertSame([[2, 1], [3, 4]], $this->rows('SELECT id, video_item_id FROM media_items WHERE kind = \'companion\' ORDER BY id'), 'each subtitle is beside the video it is named after');
        self::assertSame([[11], [12]], $this->rows('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = 4 ORDER BY position'));
        self::assertSame([[11], [12]], $this->rows('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = 3 ORDER BY position'));
        self::assertSame(1, (int) $this->db->querySingle('SELECT COUNT(*) FROM media_subtitle_checks WHERE media_item_id = 4'));
    }

    public function testAnOwedHandOverNamesTheTitle(): void
    {
        $this->line(1, 1, [11]);
        $this->line(2, 1, [12]);
        $this->line(3, 2, [21]);
        foreach ([1, 2] as $item) {
            $this->exec("INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq) VALUES ('item-handover', 's', {$item}, '3', '2', '" . self::THEN . "', 1)");
        }

        $this->assertApplies();

        self::assertSame([['title-handover', 's', 1, '3', '4']], $this->rows('SELECT reason, source, subject_id, subject_path, detail FROM scan_owed_work_items'));
    }

    public function testAStepThatFailsChangesNothingAndRunsAgain(): void
    {
        $this->line(1, 1, [12]);
        $this->line(2, 1, [13]);
        $this->file(90, 2, 'Gone.mkv', 'cc', self::THEN, 'missing', self::FIRST);
        $this->file(101, 1, 'E02.mkv', 'bb', self::THEN, 'renamed', self::SECOND);
        $this->file(102, 2, 'E03.mkv', 'bb', self::SECOND);
        $this->exec("CREATE TRIGGER stops BEFORE UPDATE OF media_item_id ON media_files BEGIN SELECT RAISE(ABORT, 'stopped'); END");
        $before = $this->state();

        self::assertStringContainsString('stopped', $this->apply());
        self::assertSame($before, $this->state());

        $this->exec('DROP TRIGGER stops');
        $this->assertApplies();
        self::assertSame([[90, 3], [101, 2], [102, 2]], $this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'));
    }

    /** Runs the step, and a second time, which changes nothing. */
    private function assertApplies(): void
    {
        $messages = [$this->apply()];
        $state = $this->state();
        $messages[] = $this->apply();
        self::assertSame(['The versions of each file are together.', 'The versions of each file are together.'], $messages);
        self::assertSame($state, $this->state(), 'a second run changes nothing');
        self::assertSame([], $this->rows('PRAGMA foreign_key_check'));
        self::assertSame([], $this->rows("SELECT name FROM sqlite_temp_master WHERE name LIKE '%v368%'"), 'the work tables are gone');
    }

    /** @return list<list<int|string|null>> */
    private function state(): array
    {
        return [
            ...$this->rows('SELECT id, media_item_id FROM media_files ORDER BY id'),
            ...$this->rows('SELECT id, media_title_id, video_item_id FROM media_items ORDER BY id'),
            ...$this->rows('SELECT media_entry_id, media_item_id, position FROM media_entry_items ORDER BY 1, 2'),
            ...$this->rows('SELECT media_entry_id, media_item_id, position, started_at, ended_at FROM media_entry_item_spans ORDER BY 1, 2'),
            ...$this->rows('SELECT reason, source, subject_id, subject_path, detail FROM scan_owed_work_items ORDER BY 1, 2, 3, 4'),
            ...$this->rows('SELECT media_item_id, hex(video_edge_hash) FROM media_subtitle_checks ORDER BY 1, 2'),
        ];
    }

    private function apply(): string
    {
        $step = new V368FileKeepsItsLine();
        self::assertSame(368, $step->targetVersion());

        return $step->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class))->getMessage();
    }

    /** @param list<int> $entries */
    private function line(int $id, int $title, array $entries, ?int $video = null): void
    {
        $kind = $video === null ? 'media' : 'companion';
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, video_item_id, created_at, updated_at) VALUES ({$id}, {$title}, '{$kind}', " . ($video ?? 'NULL') . ", '" . self::THEN . "', '" . self::THEN . "')");
        foreach ($entries as $index => $entry) {
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$id}, {$title}, " . ($index + 1) . ", '" . self::THEN . "')");
        }
    }

    private function file(int $id, int $line, string $name, string $hash, string $at, ?string $reason = null, ?string $goneAt = null): void
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $gone = $goneAt === null ? 'NULL, NULL' : "'{$goneAt}', '{$reason}'";
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason)
            VALUES ({$id}, {$line}, '/tv/Show/{$name}', '{$name}', '{$extension}', 1000, 1, X'{$hash}', '{$at}', {$gone})");
    }

    private function check(int $line, string $hash, int $serial): void
    {
        $this->exec("INSERT INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at) VALUES ({$line}, 'file', 's{$serial}', X'{$hash}', 1000, 'marked', '" . self::THEN . "')");
    }

    /** @return list<list<int|string|null>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $sql);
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
