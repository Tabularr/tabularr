<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/FileLineageSplit.php
 *
 * The split holds its memory to a batch of file rows, so a library whose files have many versions
 * in a few titles splits under a memory limit its whole set of rows would pass. The split reads a
 * library of 61,200 file rows in eight titles here, in a child process whose memory_limit is 64 MB,
 * which those rows pass when the split reads them at once. It holds the same limit where it gives
 * each side file a line of its own, as V358SideFileLines does, over the same library with a subtitle
 * beside every episode.
 */
final class FileLineageSplitHoldsItsMemoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int TITLES = 8;

    private const int ITEMS_PER_TITLE = 1500;

    /** Each file has four earlier versions, each joined to the next by an event. */
    private const int VERSIONS = 5;

    /** The ID step between two versions of one file, above the highest item ID. */
    private const int VERSION_STEP = 20000;

    public function testManyVersionsInAFewTitlesSplitUnderALowMemoryLimit(): void
    {
        $counts = $this->splitUnderTheLimit($this->library(false), false);

        $items = self::TITLES * self::ITEMS_PER_TITLE;
        self::assertSame($items / 10, $counts['lines_made'] ?? null, 'Every tenth item holds a second copy, which gets a line of its own.');
        self::assertSame($items * (self::VERSIONS - 1), $counts['by_event'] ?? null, 'Every version is joined to the next by its event.');
    }

    public function testSideFilesGetLinesOfTheirOwnUnderTheSameLimit(): void
    {
        $counts = $this->splitUnderTheLimit($this->library(true), true);

        $items = self::TITLES * self::ITEMS_PER_TITLE;
        self::assertSame($items / 10 + $items, $counts['lines_made'] ?? null, 'Every subtitle gets a line of its own, and so does every second copy.');
        self::assertSame($items, $counts['side_files_followed'] ?? null, 'Every subtitle names the line of the episode file its name starts with.');
        self::assertSame($items * (self::VERSIONS - 1), $counts['by_event'] ?? null, 'Every version is joined to the next by its event.');
    }

    /** @return array<mixed> The split's counts, from a child process whose memory_limit is 64 MB. */
    private function splitUnderTheLimit(string $path, bool $sideFilesApart): array
    {
        $command = [PHP_BINARY, '-d', 'memory_limit=64M', dirname(__DIR__, 4) . '/Support/Migration/run_lineage_split.php', $path, ...($sideFilesApart ? ['apart'] : [])];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        self::assertSame(0, $exit, 'The split ran out of memory or failed: ' . $out . $err);
        $result = json_decode(trim($out), true);
        self::assertIsArray($result);
        $counts = $result['counts'] ?? null;
        self::assertIsArray($counts);

        return $counts;
    }

    /**
     * A library of eight titles whose every file has four earlier versions, and every tenth item a
     * second copy, and with `$subtitles` a subtitle beside every episode file on its item.
     */
    private function library(bool $subtitles): string
    {
        $dir = $this->createTemporaryDirectory('lineage-memory');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $db = $main->getDb();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $items = self::TITLES * self::ITEMS_PER_TITLE;
        $step = self::VERSION_STEP;
        $last = self::VERSIONS - 1;
        $statements = [
            'BEGIN',
            'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ' . self::TITLES . ")
             INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             SELECT i, 'Show ' || i, '/tv/Show ' || i, 'series', '2026-01-01 00:00:00', '2026-01-01 00:00:00' FROM n",
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$items})
             INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at)
             SELECT i, (i - 1) / " . self::ITEMS_PER_TITLE . " + 1, 'media', '2026-01-01 00:00:00', '2026-01-01 00:00:00' FROM n",
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$items}),
                  v(k) AS (SELECT 0 UNION ALL SELECT k + 1 FROM v WHERE k < {$last})
             INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason)
             SELECT k * {$step} + i, i, '/tv/Show ' || ((i - 1) / " . self::ITEMS_PER_TITLE . " + 1) || '/Episode ' || i || '.mkv', 'Episode ' || i || '.mkv', 'mkv',
                    1000 + k, 1, X'aa', datetime('2026-01-01', '+' || (k * 10) || ' days'),
                    CASE WHEN k < {$last} THEN datetime('2026-01-01', '+' || ((k + 1) * 10) || ' days') END,
                    CASE WHEN k < {$last} THEN 'processed' END
               FROM n, v",
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$items}),
                  v(k) AS (SELECT 0 UNION ALL SELECT k + 1 FROM v WHERE k < {$last} - 1)
             INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at)
             SELECT k * {$step} + i, (k + 1) * {$step} + i, 'processed', datetime('2026-01-01', '+' || ((k + 1) * 10) || ' days') FROM n, v",
            "WITH RECURSIVE n(i) AS (SELECT 10 UNION ALL SELECT i + 10 FROM n WHERE i + 10 <= {$items})
             INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
             SELECT " . self::VERSIONS . " * {$step} + i, i, '/tv/Copy ' || i || '.mkv', 'Copy ' || i || '.mkv', 'mkv', 5000, 1, X'bb', '2026-03-01 00:00:00' FROM n",
            ...($subtitles ? ["WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$items})
             INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
             SELECT (" . self::VERSIONS . " + 1) * {$step} + i, i, '/tv/Show ' || ((i - 1) / " . self::ITEMS_PER_TITLE . " + 1) || '/Episode ' || i || '.en.srt',
                    'Episode ' || i || '.en.srt', 'srt', 40, 1, X'cc', '2026-03-01 00:00:00' FROM n"] : []),
            'COMMIT',
        ];
        foreach ($statements as $sql) {
            self::assertNotFalse($db->exec($sql), $db->lastErrorMsg());
        }
        $db->close();

        return $dir . '/tabularr.db';
    }
}
