<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V372LiveFileCountsPerLine;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Files\FileTypeService;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V372LiveFileCountsPerLine.php
 *
 * A database of v371 counts no live files. The step creates the count and its triggers and counts the
 * live video and audio files of every line, a second run counts the same, and every kind of write to
 * a file's row then leaves each line's count equal to the live files it holds.
 */
final class V372LiveFileCountsPerLineTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-21 10:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('live-counts');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES
            (1, 1, 'media', '" . self::NOW . "', '" . self::NOW . "'), (2, 1, 'media', '" . self::NOW . "', '" . self::NOW . "'),
            (3, 1, 'media', '" . self::NOW . "', '" . self::NOW . "'), (4, 1, 'companion', '" . self::NOW . "', '" . self::NOW . "')");
    }

    public function testTheStepCountsTheLiveVideoAndAudioFilesOfEveryLine(): void
    {
        // The shape of v371: no count and no triggers.
        foreach (CurrentSchema::LIVE_FILE_COUNT_TRIGGERS as $trigger) {
            $this->exec('DROP TRIGGER ' . $trigger);
        }
        $this->exec('DROP TABLE media_item_live_files');
        // Line 1: two live copies and one gone. Line 2: one live file with no extension. Line 3: only
        // a gone file. Line 4: a live subtitle, which counts for nothing. And a live file with no line.
        $this->file(1, 1, 'mkv');
        $this->file(2, 1, 'MP4');
        $this->file(3, 1, 'mkv', gone: true);
        $this->file(4, 2, '');
        $this->file(5, 3, 'mkv', gone: true);
        $this->file(6, 4, 'srt');
        $this->file(7, null, 'mkv');

        for ($run = 1; $run <= 2; $run++) {
            $result = (new V372LiveFileCountsPerLine())->apply($this->db, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertSame([1 => 2, 2 => 1], $this->counts(), "Run $run counts the live files of each line.");
        }
        self::assertSame(372, (new V372LiveFileCountsPerLine())->targetVersion());
    }

    public function testEveryWriteToAFileRowKeepsTheCountOfItsLines(): void
    {
        $this->file(1, 1, 'mkv');
        $this->file(2, 1, 'mkv');
        $this->file(3, 2, 'mkv', gone: true);
        $this->file(4, 4, 'srt');
        $this->assertCountsAreTheLiveFiles('new files');

        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', deleted_reason = 'missing' WHERE id = 2");
        $this->assertCountsAreTheLiveFiles('a file gone missing');
        $this->exec('UPDATE media_files SET deleted_at = NULL, deleted_reason = NULL WHERE id = 3');
        $this->assertCountsAreTheLiveFiles('a file that came back');
        $this->exec('UPDATE media_files SET media_item_id = 3 WHERE id = 1');
        $this->assertCountsAreTheLiveFiles('a file moved to another line');
        $this->exec("UPDATE media_files SET file_extension = 'nfo' WHERE id = 3");
        $this->assertCountsAreTheLiveFiles('an extension that no longer counts');
        $this->exec("UPDATE media_files SET file_extension = 'mkv', media_item_id = 1 WHERE id = 3");
        $this->assertCountsAreTheLiveFiles('an extension that counts again on another line');
        $this->exec("UPDATE media_files SET file_path = '/tv/Show/renamed.mkv', filename = 'renamed.mkv' WHERE id = 3");
        $this->assertCountsAreTheLiveFiles('a rename');
        $this->exec('UPDATE media_files SET media_item_id = NULL WHERE id = 3');
        $this->assertCountsAreTheLiveFiles('a file that left its line');
        $this->exec('UPDATE media_files SET media_item_id = 2 WHERE id IN (1, 3)');
        $this->assertCountsAreTheLiveFiles('two files that joined one line');
        $this->exec('DELETE FROM media_files WHERE id = 1');
        $this->assertCountsAreTheLiveFiles('a purged live file');
        $this->exec('DELETE FROM media_files WHERE id = 2');
        $this->assertCountsAreTheLiveFiles('a purged gone file');
        $this->exec('DELETE FROM media_files');
        $this->assertCountsAreTheLiveFiles('every file purged');
        self::assertSame([], $this->counts());
    }

    public function testTheCountedExtensionsAreTheVideoAndAudioExtensionsTabularrKnows(): void
    {
        self::assertSame(FileTypeService::primaryMediaExtensions(), CurrentSchema::LIVE_FILE_COUNT_EXTENSIONS, 'A change to the video and audio extensions needs a step that makes the triggers of the count again.');
    }

    private function assertCountsAreTheLiveFiles(string $after): void
    {
        $live = [];
        foreach ($this->rows('SELECT media_item_id, file_extension FROM media_files WHERE deleted_at IS NULL AND media_item_id IS NOT NULL') as $row) {
            $extension = strtolower(RowCast::string($row['file_extension']));
            if ($extension === '' || FileTypeService::isPrimaryMediaExtension($extension)) {
                $item = RowCast::int($row['media_item_id']);
                $live[$item] = ($live[$item] ?? 0) + 1;
            }
        }
        ksort($live);
        self::assertSame($live, $this->counts(), "The count after $after.");
    }

    /** @return array<int, int> */
    private function counts(): array
    {
        $counts = [];
        foreach ($this->rows('SELECT media_item_id, live_files FROM media_item_live_files ORDER BY media_item_id') as $row) {
            $counts[RowCast::int($row['media_item_id'])] = RowCast::int($row['live_files']);
        }

        return $counts;
    }

    private function file(int $id, ?int $item, string $extension, bool $gone = false): void
    {
        $this->exec(sprintf(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (%d, %s, '/tv/Show/f%d.%s', 'f%d.%s', '%s', 1000, 1, '%s', %s, %s)",
            $id,
            $item === null ? 'NULL' : (string) $item,
            $id,
            $extension,
            $id,
            $extension,
            $extension,
            self::NOW,
            $gone ? "'" . self::NOW . "'" : 'NULL',
            $gone ? "'missing'" : 'NULL',
        ));
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg() . ' in ' . $sql);
    }
}
