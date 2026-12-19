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
use Tests\Support\Migration\LineageSplits;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/FileLineageSplit.php
 *
 * The split's time grows with the library, not with its square, when many versions were closed in
 * the same second as the files that followed them were written, as a library scan that finds a
 * rename of a whole library writes them. The listing of the versions continued on another item
 * once looked up, for each file, every version closed in the second the file was written, which on
 * a library of four times the items took sixteen times as long.
 */
final class FileLineageSplitScalesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int ITEMS = 2500;

    /** The most the time may grow on a library four times the size, where the square grows 16 times. */
    private const int MOST_GROWTH = 8;

    /** A time below which the run is too short to compare, in seconds. */
    private const float SHORTEST = 0.25;

    public function testFourTimesTheItemsClosedInOneSecondTakeLessThanEightTimesAsLong(): void
    {
        $small = $this->timeSplit(self::ITEMS);
        $large = $this->timeSplit(self::ITEMS * 4);

        self::assertLessThan(
            self::MOST_GROWTH * max($small, self::SHORTEST),
            $large,
            sprintf('The split took %.2f s on %d items and %.2f s on %d.', $small, self::ITEMS, $large, self::ITEMS * 4),
        );
    }

    /** Builds a library of `$items` items and returns how long the split took on it, in seconds. */
    private function timeSplit(int $items): float
    {
        $path = $this->library($items);
        $started = hrtime(true);
        $result = LineageSplits::runRolledBack($path);
        $seconds = (hrtime(true) - $started) / 1e9;
        self::assertTrue($result['ok'], $result['message']);

        return $seconds;
    }

    /**
     * A library of a hundred items in each title, where each item holds the version of its file a
     * rename closed and the file that followed it, both written in the same second for every item,
     * the two with the same size and edge hash, which no other file shares, and every tenth item a
     * second copy.
     */
    private function library(int $items): string
    {
        $dir = $this->createTemporaryDirectory('lineage-scales');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $db = $main->getDb();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $titles = intdiv($items, 100);
        $stamp = "'2026-01-01 00:00:00'";
        $statements = [
            'BEGIN',
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$titles})
             INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             SELECT i, 'Title ' || i, '/media/Title ' || i, 'movie', {$stamp}, {$stamp} FROM n",
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$items})
             INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at)
             SELECT i, (i - 1) / 100 + 1, 'media', {$stamp}, {$stamp} FROM n",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason)
             SELECT id, id, '/media/Title ' || ((id - 1) / 100 + 1) || '/Part ' || id || ' old.mkv', 'Part ' || id || ' old.mkv', 'mkv', 1000000, 1, CAST('a' || id AS BLOB), {$stamp}, {$stamp}, 'renamed' FROM media_items",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
             SELECT {$items} + id, id, '/media/Title ' || ((id - 1) / 100 + 1) || '/Part ' || id || '.mkv', 'Part ' || id || '.mkv', 'mkv', 1000000, 1, CAST('a' || id AS BLOB), {$stamp} FROM media_items",
            "INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at)
             SELECT id, {$items} + id, 'renamed', {$stamp} FROM media_items",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at)
             SELECT 2 * {$items} + id, id, '/media/Title ' || ((id - 1) / 100 + 1) || '/Part ' || id || ' copy.mkv', 'Part ' || id || ' copy.mkv', 'mkv', 2000000, 1, CAST('b' || id AS BLOB), {$stamp}
               FROM media_items WHERE id % 10 = 0",
            'COMMIT',
        ];
        foreach ($statements as $sql) {
            self::assertNotFalse($db->exec($sql), $db->lastErrorMsg());
        }
        $db->close();

        return $dir . '/tabularr.db';
    }
}
