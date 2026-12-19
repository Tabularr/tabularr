<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\SqliteConnection;
use App\Core\Process\ProcessEnvironment;
use App\Core\Process\ProcessSwitch;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Every schema step holds its memory to a batch of rows, so its peak heap stays the same on a
 * library four times the size.
 *
 * The test builds two libraries at the oldest schema an update starts from, one of
 * {@see self::SMALL_ITEMS} items and one four times that, in which every item holds an earlier
 * version of its file that a rename replaced and every tenth item a second copy, the shapes the
 * steps that read files work on. It updates each as a server does, with `bin/migrate.php` in a
 * process of its own under the package's memory limit of 128 MB, reads the peak heap each step
 * logs, and fails a step whose peak on the larger library passes its peak on the smaller one by
 * more than {@see self::MARGIN_MB}. A step that reads every multi-file item at once, as the step
 * that gave each file its own line of versions once did, grows by more than that between the two.
 * It runs every step, so a session's check of a change to a step or to what a step calls runs it.
 */
#[ReadsFolders('src/Core/Database/Migration')]
final class SchemaStepMemoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The items of the smaller library, each with two or three file rows. */
    private const int SMALL_ITEMS = 5000;

    /** How much larger the second library is. */
    private const int GROWTH = 4;

    /** The memory limit of the package's PHP. */
    private const string MEMORY_LIMIT = '128M';

    /**
     * How much more heap a step may use on the larger library, in MB. A step that holds a batch
     * uses the same on both, and PHP reports its heap in steps of 2 MB.
     */
    private const int MARGIN_MB = 4;

    public function testNoStepsPeakHeapGrowsWithTheLibrary(): void
    {
        $small = $this->update(self::SMALL_ITEMS);
        $large = $this->update(self::SMALL_ITEMS * self::GROWTH);
        self::assertSame(array_keys($small), array_keys($large), 'Both updates ran the same steps.');
        self::assertGreaterThan(200, count($small), 'The update ran every step from the oldest supported schema.');

        $grown = [];
        foreach ($large as $version => $peak) {
            if ($peak - $small[$version] > self::MARGIN_MB) {
                $grown[] = sprintf('v%d: %d MB on %d items, %d MB on %d items', $version, $small[$version], self::SMALL_ITEMS, $peak, self::SMALL_ITEMS * self::GROWTH);
            }
        }
        self::assertSame([], $grown, 'These steps use more memory on a larger library, so read a batch of rows at a time.');
    }

    /**
     * Updates a library of `$items` items from the oldest supported schema and returns the peak
     * heap of each step, in MB, by the version it reaches.
     *
     * @return array<int, int>
     */
    private function update(int $items): array
    {
        $root = $this->createTemporaryDirectory('step-memory');
        foreach (['db', 'log', 'backups'] as $folder) {
            mkdir($root . '/' . $folder);
        }
        $template = (string) file_get_contents(self::checkout() . '/src/Config/.config.json.template');
        $config = json_decode(str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $root . '/db';
        $config['global_config']['log_dir'] = $root . '/log';
        $config['global_config']['db_backup_dir'] = $root . '/backups';
        // A throwaway root makes no backup before the update, which the test does not measure.
        $config['global_config']['skip_update_backup'] = true;
        $config['global_config']['development_mode'] = true;
        file_put_contents($root . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));

        $db = new SqliteConnection($root . '/db/tabularr.db');
        MigrationV81Fixture::load($db);
        self::fill($db, $items);
        $db->close();

        $environment = ProcessEnvironment::forChild([
            'TABULARR_DATA_DIR' => $root,
            ProcessSwitch::BackgroundRunner->value => '1',
            ProcessSwitch::OutboundRequests->value => '1',
        ]);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=' . self::MEMORY_LIMIT, self::checkout() . '/bin/migrate.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output);

        preg_match_all('/Schema step to v(\d+) \(.*?\) took [\d.]+ s, and its peak heap was (\d+) MB/', $output, $matches, PREG_SET_ORDER);
        $peaks = [];
        foreach ($matches as $match) {
            $peaks[(int) $match[1]] = (int) $match[2];
        }

        return $peaks;
    }

    /**
     * Fills the library: a title for every hundred items, and in each item the file a rename
     * replaced, its rename event, the file now in place, and in every tenth item a second copy.
     */
    private static function fill(SqliteConnection $db, int $items): void
    {
        $titles = intdiv($items, 100);
        $stamp = "'2026-01-01 00:00:00'";
        $statements = [
            'BEGIN',
            "INSERT INTO libraries (id, name) VALUES (1, 'Movies')",
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$titles})
             INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             SELECT i, 'Title ' || i, '/media/Title ' || i, 'movie', {$stamp}, {$stamp} FROM n",
            "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < {$items})
             INSERT INTO media_items (id, media_title_id, created_at, updated_at)
             SELECT i, (i - 1) / 100 + 1, {$stamp}, {$stamp} FROM n",
            // The earlier version of each item's file, which a rename replaced.
            "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, deleted_at, deleted_reason, created_at)
             SELECT id, id, 1, '/media/Title ' || ((id - 1) / 100 + 1) || '/Part ' || id || ' old.mkv', 'Part ' || id || ' old.mkv', 'mkv', 1000000 + id, 1700000000, {$stamp}, 'renamed', {$stamp} FROM media_items",
            // The file now in place.
            "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             SELECT {$items} + id, id, 1, '/media/Title ' || ((id - 1) / 100 + 1) || '/Part ' || id || '.mkv', 'Part ' || id || '.mkv', 'mkv', 1000000 + id, 1700000000, {$stamp} FROM media_items",
            "INSERT INTO media_file_events (media_file_id, new_media_file_id, event_type, created_at)
             SELECT id, {$items} + id, 'renamed', {$stamp} FROM media_items",
            // A second copy in every tenth item.
            "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             SELECT 2 * {$items} + id, id, 1, '/media/Title ' || ((id - 1) / 100 + 1) || '/Part ' || id || ' copy.mkv', 'Part ' || id || ' copy.mkv', 'mkv', 2000000 + id, 1700000000, {$stamp}
               FROM media_items WHERE id % 10 = 0",
            'COMMIT',
        ];
        foreach ($statements as $statement) {
            self::assertTrue($db->exec($statement), $db->lastErrorMsg());
        }
    }

    private static function checkout(): string
    {
        return dirname(__DIR__, 5);
    }
}
