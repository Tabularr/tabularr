<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\FileLineageSplit;
use App\Core\Database\Migration\LineageStatements;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/FileLineageSplitPages.php
 *
 * The split of a batch from temporary tables makes the same rows as the split in memory, row for
 * row: the same items with the same IDs, the same file on each line, the same links and link
 * history, the same checks, and the same rows of the New Subtitles page, and the same counts. Each
 * case builds a library at random from a seed, with files renamed in place, renamed in the second
 * their successors were written, moved to another item of the title, copies, side files whose name
 * starts a video's or none, events, checks, and new subtitles, and splits one copy of it in memory
 * and another from temporary tables.
 */
final class FileLineageSplitPagesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-19 12:00:00';

    /** The tables the split writes, each read in full in the order of its key. */
    private const array TABLES = [
        'media_items' => 'SELECT id, media_title_id, part_number, kind, created_at, updated_at, extra_key, media_title_extra_id, video_item_id FROM media_items ORDER BY id',
        'media_files' => 'SELECT id, media_item_id FROM media_files ORDER BY id',
        'media_entry_items' => 'SELECT rowid, media_entry_id, media_item_id, media_title_id, position, created_at FROM media_entry_items ORDER BY rowid',
        'media_entry_item_spans' => 'SELECT * FROM media_entry_item_spans ORDER BY rowid',
        'media_subtitle_checks' => 'SELECT * FROM media_subtitle_checks ORDER BY id',
        'media_new_subtitles' => 'SELECT * FROM media_new_subtitles ORDER BY rowid',
    ];

    /** @return iterable<string, array{int, bool}> */
    public static function seeds(): iterable
    {
        for ($seed = 1; $seed <= 40; $seed++) {
            yield 'seed ' . $seed . ($seed % 4 === 0 ? ', the first file keeps the item' : '') => [$seed, $seed % 4 === 0];
        }
    }

    #[DataProvider('seeds')]
    public function testTheSplitFromTemporaryTablesMakesTheRowsOfTheSplitInMemory(int $seed, bool $firstFileKeepsItem): void
    {
        $dir = $this->createTemporaryDirectory('lineage-pages');
        $this->library($dir, $seed);
        $paged = $dir . '/paged.db';
        self::assertTrue(copy($dir . '/tabularr.db', $paged));

        $inMemory = $this->split($dir . '/tabularr.db', $firstFileKeepsItem, 2 * 5000);
        $fromTables = $this->split($paged, $firstFileKeepsItem, 0);

        self::assertSame($inMemory['counts'], $fromTables['counts'], 'The counts differ.');
        self::assertGreaterThan(0, $inMemory['counts']['lines_made'], 'The library gave the split nothing to do.');
        foreach (array_keys(self::TABLES) as $table) {
            self::assertSame($inMemory['tables'][$table], $fromTables['tables'][$table], 'The rows of ' . $table . ' differ.');
        }
    }

    /**
     * Splits the database at `$path` as V358SideFileLines does, with its triggers on items set aside,
     * and reads what the split wrote.
     *
     * @return array{counts: array<string, int>, tables: array<string, list<list<int|string|null>>>}
     */
    private function split(string $path, bool $firstFileKeepsItem, int $rowsInMemory): array
    {
        $db = new SqliteConnection($path);
        $result = $db->query("SELECT name FROM sqlite_master WHERE type = 'trigger' AND (sql LIKE '%media_items%' OR name = 'media_new_subtitles_follow_file')");
        self::assertNotFalse($result);
        $triggers = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $triggers[] = RowCast::string($row['name']);
        }
        foreach ($triggers as $name) {
            self::assertNotFalse($db->exec('DROP TRIGGER "' . $name . '"'));
        }
        $runner = new SqliteStatementRunner($db, new SpyLogger());
        $split = (new FileLineageSplit($runner, new LineageStatements($runner), sideFilesApart: true, scope: FileLineageSplit::SCOPE_ALL, firstFileKeepsItem: $firstFileKeepsItem, rowsInMemory: $rowsInMemory))
            ->run(self::NOW);
        self::assertTrue($split->isSuccess(), $split->getMessage());
        $tables = [];
        foreach (self::TABLES as $table => $sql) {
            $read = $db->query($sql);
            self::assertNotFalse($read, $db->lastErrorMsg());
            $rows = [];
            while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
                $rows[] = array_map(static fn(mixed $value): int|string|null => is_int($value) || $value === null ? $value : RowCast::string($value), $row);
            }
            $tables[$table] = $rows;
        }
        $db->close();
        /** @var array<string, int> $counts */
        $counts = $split->getValue();

        return ['counts' => $counts, 'tables' => $tables];
    }

    /**
     * A library of a few series and films whose items hold files that came and went in a handful of
     * seconds, with names, paths, sizes, and edge hashes from small pools, so rows share a path, a
     * second, and the same bytes often.
     */
    private function library(string $dir, int $seed): void
    {
        mt_srand($seed);
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $db = $main->getDb();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $then = '2026-12-01 10:00:0';
        $statements = ['PRAGMA foreign_keys = OFF', 'BEGIN'];
        $fileId = 100;
        $itemId = 10;
        $checkHashes = [];
        for ($title = 1; $title <= 6; $title++) {
            $kind = $title % 2 === 0 ? 'movie' : 'series';
            $statements[] = "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$title}, 'T{$title}', '/m/T{$title}', '{$kind}', '{$then}0', '{$then}0')";
            $statements[] = "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$title}, {$title}, 1, '{$then}0', '{$then}0')";
            $titleFiles = [];
            for ($i = 0, $items = mt_rand(1, 4); $i < $items; $i++) {
                $itemId++;
                $statements[] = "INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$itemId}, {$title}, 'media', '{$then}0', '{$then}0')";
                $entry = $title * 10 + mt_rand(1, 2);
                $statements[] = "INSERT OR IGNORE INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$entry}, {$title}, {$title}, " . ($entry % 10) . ", '{$then}0', '{$then}0')";
                $statements[] = "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$itemId}, {$title}, 1, '{$then}0')";
                for ($f = 0, $files = mt_rand(1, 12); $f < $files; $f++) {
                    $fileId++;
                    $stem = ['Show - S01E01', 'Show - S01E01 - 720p', 'Show.S01E02.720p', 'Show.S01E02', 'Film'][mt_rand(0, 4)];
                    $ext = ['mkv', 'mp4', 'en.srt', 'srt', 'nfo', 'jpg', 'mkv', 'en.forced.srt'][mt_rand(0, 7)];
                    $name = $stem . '.' . $ext;
                    $folder = ['/m/T' . $title, '/m/T' . $title . '/Season 1'][mt_rand(0, 1)];
                    $created = $then . mt_rand(0, 4);
                    $deleted = mt_rand(0, 2) === 0 ? 'NULL' : "'" . $then . mt_rand(0, 5) . "'";
                    $reason = $deleted === 'NULL' ? 'NULL' : ["'renamed'", "'moved'", "'deleted'", "'processed'", 'NULL'][mt_rand(0, 4)];
                    $hash = mt_rand(0, 6) === 0 ? 'NULL' : "X'" . bin2hex('h' . mt_rand(1, 5)) . "'";
                    $size = [100, 200, 300][mt_rand(0, 2)];
                    $extension = substr($ext, (int) strrpos('.' . $ext, '.'));
                    $statements[] = "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason)
                        VALUES ({$fileId}, {$itemId}, '{$folder}/{$name}', '{$name}', '{$extension}', {$size}, 1, {$hash}, '{$created}', {$deleted}, {$reason})";
                    $titleFiles[] = $fileId;
                    if ($hash !== 'NULL' && mt_rand(0, 3) === 0) {
                        $checkHashes[] = [$itemId, $hash, $size];
                    }
                    if (str_ends_with($ext, 'srt') && mt_rand(0, 2) === 0) {
                        $statements[] = "INSERT INTO media_new_subtitles (media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at)
                            VALUES ({$itemId}, {$fileId}, 'sub{$fileId}', 'library', 'new', '{$then}0')";
                    }
                }
            }
            for ($e = 0, $events = mt_rand(0, 6); $e < $events && count($titleFiles) > 1; $e++) {
                $old = $titleFiles[mt_rand(0, count($titleFiles) - 1)];
                $new = $titleFiles[mt_rand(0, count($titleFiles) - 1)];
                $statements[] = "INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at) VALUES ({$old}, {$new}, 'renamed', '{$then}0')";
            }
        }
        foreach ($checkHashes as $n => [$item, $hash, $size]) {
            $statements[] = "INSERT OR IGNORE INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
                VALUES ({$item}, 'file', 'sub" . ($n % 3) . "', {$hash}, {$size}, '" . ($n % 2 === 0 ? 'checked' : 'auto') . "', '{$then}0')";
        }
        $statements[] = 'UPDATE media_new_subtitles SET media_subtitle_check_id = (SELECT MIN(c.id) FROM media_subtitle_checks c WHERE c.media_item_id = media_new_subtitles.media_item_id) WHERE media_file_id % 2 = 0';
        $statements[] = 'COMMIT';
        foreach ($statements as $sql) {
            self::assertNotFalse($db->exec($sql), $db->lastErrorMsg() . ' in ' . $sql);
        }
        $db->close();
    }
}
