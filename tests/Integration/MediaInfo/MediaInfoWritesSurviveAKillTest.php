<?php

declare(strict_types=1);

namespace Tests\Integration\MediaInfo;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaInfo\WritesTogetherServiceFactory;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A scan whose process is killed while its reads hold MediaInfo for a write loses no stored
 * result and writes no file twice: every file the killed run wrote keeps its whole record, each
 * file it read and had not written is read again by the next run, and every file is written once.
 */
final class MediaInfoWritesSurviveAKillTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Runs a populate of the files the list names, as a scan's worker would. */
    private const string SCAN = <<<'PHP'
        <?php
        [, $root, $folder, $idsFile] = $argv;
        require $root . '/vendor/autoload.php';
        $database = Tests\Support\MediaInfo\WritesTogetherServiceFactory::database($folder);
        $service = Tests\Support\MediaInfo\WritesTogetherServiceFactory::service($database, $folder, new App\Core\Utils\SystemMonotonicClock(), 20000);
        file_put_contents($folder . '/scan.pid', (string) getmypid());
        $ids = array_map('intval', explode(',', (string) file_get_contents($idsFile)));
        $service->populateForMediaFileIds($ids);
        PHP;

    private const int FILES = 200;

    public function testAKilledRunLosesNoStoredResultAndWritesNoFileTwice(): void
    {
        $folder = $this->createTemporaryDirectory('mediainfo-writes-kill');
        $database = WritesTogetherServiceFactory::database($folder);
        $db = $database->getDb();
        $this->migrate($database);
        $ids = $this->seedFiles($db, $folder);
        // Every committed write of a file's General row, which a rolled-back write leaves out.
        $db->exec('CREATE TABLE test_writes (media_file_id INTEGER NOT NULL)');
        $db->exec('CREATE TRIGGER test_written_insert AFTER INSERT ON mediainfo_general_tracks BEGIN INSERT INTO test_writes VALUES (NEW.media_file_id); END');
        $db->exec('CREATE TRIGGER test_written_update AFTER UPDATE ON mediainfo_general_tracks BEGIN INSERT INTO test_writes VALUES (NEW.media_file_id); END');
        file_put_contents($folder . '/ids.txt', implode(',', $ids));
        file_put_contents($folder . '/scan.php', self::SCAN);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

        $scan = proc_open(
            [...PhpCliCommand::prefix(), $folder . '/scan.php', dirname(__DIR__, 3), $folder, $folder . '/ids.txt'],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        self::assertIsResource($scan);
        try {
            $pid = $this->waitForPid($folder . '/scan.pid');
            // Killed once its first write is committed, while it reads and holds the next files.
            $this->waitFor(static fn(): bool => (int) $db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks') > 0);
            $this->kill($pid);
        } finally {
            proc_terminate($scan, 9);
            proc_close($scan);
        }

        $kept = (int) $db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks');
        self::assertGreaterThan(0, $kept);
        self::assertLessThan(self::FILES, $kept, 'The run was killed before it wrote every file.');
        self::assertSame(
            0,
            (int) $db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks g WHERE NOT EXISTS (SELECT 1 FROM mediainfo_video_tracks v WHERE v.media_file_id = g.media_file_id)'),
            'Every file the killed run wrote has its whole record.',
        );

        $stats = WritesTogetherServiceFactory::service($database, $folder, new SystemMonotonicClock())->populateForMediaFileIds($ids);

        self::assertSame(self::FILES - $kept, $stats['refreshed'], 'The next run reads the files the killed run did not write, and only those.');
        self::assertSame(self::FILES, (int) $db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks'));
        self::assertSame(
            [self::FILES, self::FILES],
            [(int) $db->querySingle('SELECT COUNT(*) FROM test_writes'), (int) $db->querySingle('SELECT COUNT(DISTINCT media_file_id) FROM test_writes')],
            'Every file is written once across both runs.',
        );
    }

    /** @return list<int> */
    private function seedFiles(SqliteConnection $db, string $folder): array
    {
        $now = '2026-12-05 10:00:00';
        $db->exec("INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES ('Seed', '" . \SQLite3::escapeString($folder) . "', '{$now}', '{$now}')");
        $titleId = (int) $db->lastInsertRowID();
        $ids = [];
        for ($index = 1; $index <= self::FILES; $index++) {
            $path = $folder . '/file-' . $index . '.mkv';
            file_put_contents($path, str_repeat('x', $index));
            $db->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES ({$titleId}, '{$now}', '{$now}')");
            $itemId = (int) $db->lastInsertRowID();
            $db->exec('INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('
                . $itemId . ", '" . \SQLite3::escapeString($path) . "', 'file-" . $index . ".mkv', 'mkv', "
                . (int) filesize($path) . ', ' . (int) filemtime($path) . ", '{$now}')");
            $ids[] = (int) $db->lastInsertRowID();
        }

        return $ids;
    }

    private function migrate(MainDatabase $database): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));

        (new SchemaMigrator(new SystemMonotonicClock(), $database, self::createStub(LoggerInterface::class), $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    /** What a forced cancel does to a scan's worker: its process ends at once. */
    private function kill(int $pid): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::assertTrue(WindowsProcessTree::terminate($pid));

            return;
        }
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('The kill needs the posix extension.');
        }
        posix_kill($pid, 9);
    }

    private function waitForPid(string $file): int
    {
        $pid = 0;
        $this->waitFor(static function () use ($file, &$pid): bool {
            $pid = (int) @file_get_contents($file);

            return $pid > 0;
        });

        return $pid;
    }

    /** @param \Closure(): bool $condition */
    private function waitFor(\Closure $condition): void
    {
        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline) {
            if ($condition()) {
                return;
            }
            usleep(5000);
        }
        self::fail('The condition did not hold within 60 seconds.');
    }
}
