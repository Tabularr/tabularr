<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V339VobSubLanguagesOwed;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V339VobSubLanguagesOwed.php
 *
 * V339 marks each VobSub file New Subtitles lists in a database of V338, so its languages are read
 * next, and marks no other subtitle. Every row keeps its language, its check, and its ignoring, and a
 * second run marks nothing.
 */
final class V339VobSubLanguagesOwedTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('vobsub-languages-owed');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheStepMarksTheVobSubFilesThePageListsAndKeepsEveryRow(): void
    {
        $fresh = $this->schema();
        $this->exec('DROP INDEX idx_media_new_subtitles_owes_languages');
        $this->exec('ALTER TABLE media_new_subtitles DROP COLUMN owes_languages');
        $this->exec("INSERT INTO libraries (id, config_key, name, kind) VALUES (1, 'tv', 'TV', 'library')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, '2026-12-01 00:00:00', '2026-12-01 00:00:00')");
        $rows = ['idx' => [10, null], 'IDX' => [11, null], 'srt' => [12, null], 'mkv' => [13, 2]];
        foreach ($rows as $extension => [$id, $track]) {
            $this->exec("INSERT INTO media_files (id, library_id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ($id, 1, 1, '/tv/Show/$id.$extension', '$id.$extension', '$extension', 10, 1, '2026-12-01 00:00:00')");
            $this->exec("INSERT INTO media_new_subtitles (id, media_item_id, media_file_id, track_number, subtitle_hash, source_kind, reason_kind, listed_at, checked_at, language, ignored_at)
                         VALUES ($id, 1, $id, " . ($track ?? 'NULL') . ", 'h$id', 'scan', 'new', '2026-12-01 00:00:00', " . ($id === 10 ? "'2026-12-02 00:00:00'" : 'NULL') . ", 'EN', " . ($id === 11 ? "'2026-12-03 00:00:00'" : 'NULL') . ')');
        }
        $before = $this->rows('id, language, checked_at, ignored_at, subtitle_hash');
        $step = new V339VobSubLanguagesOwed();
        self::assertSame(339, $step->targetVersion());

        self::assertTrue($this->apply($step));
        self::assertSame($fresh, $this->schema());
        self::assertSame([[10, 1], [11, 1], [12, 0], [13, 0]], $this->rows('id, owes_languages'));
        self::assertSame($before, $this->rows('id, language, checked_at, ignored_at, subtitle_hash'));

        $this->exec('UPDATE media_new_subtitles SET owes_languages = 0');
        self::assertTrue($this->apply($step));
        self::assertSame([[10, 1], [11, 1], [12, 0], [13, 0]], $this->rows('id, owes_languages'), 'A step stopped after it added the column marks the files when it runs again.');
    }

    /** @return list<list<mixed>> */
    private function rows(string $columns): array
    {
        $result = $this->db->query("SELECT $columns FROM media_new_subtitles ORDER BY id");
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_values($row);
        }

        return $rows;
    }

    /** The column and its index as the database holds them. */
    private function schema(): string
    {
        return RowCast::string($this->db->querySingle("SELECT group_concat(type || '/' || \"notnull\" || '/' || dflt_value) FROM pragma_table_info('media_new_subtitles') WHERE name = 'owes_languages'"))
            . RowCast::string($this->db->querySingle("SELECT sql FROM sqlite_master WHERE name = 'idx_media_new_subtitles_owes_languages'"));
    }

    private function apply(V339VobSubLanguagesOwed $step): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return $step->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
