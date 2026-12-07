<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Cleanup\PurgeWorkTables;
use App\Library\Files\MediaFileRemovalRepository;
use App\Library\Identity\MediaIdentityPurgeRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The staging of a library's purge reads only the rows of its scope, and stages exactly the files
 * and titles the library holds.
 *
 * The staging resolved the library of every file and every title of the database through the
 * path-affinity subquery, which took 34 to 43 s of each purge of a large library on a copy of a
 * million files. It now reads the ranges of the library's paths and the gaps between the active
 * paths from the path indexes. The connection's {@see \App\Core\Database\QueryPlanAuditor} logs
 * every full scan of `media_files` or `media_titles` it plans, so a staging that goes back to
 * resolving every row fails here.
 */
final class PurgeStagingReadsItsScopeTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-07 00:00:00';

    private SqliteConnection $db;

    private SpyLogger $logger;

    private MainDatabase $main;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('purge-staging-scope');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $this->logger = new SpyLogger();
        $this->db = (new MainDatabase(new SystemMonotonicClock(), $config, $this->logger))->getDb();
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheSchema = self::createStub(CacheSchema::class);
        $cacheSchema->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->main = $main;
        (new SchemaMigrator(new SystemMonotonicClock(), $main, self::createStub(LoggerInterface::class), $runtime, $cacheSchema, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testALibrarysStagingReadsOnlyItsScope(): void
    {
        // Shows holds /m/Series, Anime holds /m/Series/ANIME inside it, and Music holds /m/Music.
        $this->library(1, 'Shows', ['/m/Series']);
        $this->library(2, 'Anime', ['/m/Series/ANIME']);
        $this->library(3, 'Music', ['/m/Music']);
        $this->title(10, '/m/Series/Show A', [100, 101]);
        $this->title(11, '/m/Series/ANIME/Show B', [110]);
        $this->title(12, '/m/Music/Artist', [120, 121]);
        $this->title(13, '/m/Series/anime/Show C', [130]);
        // A removed file of Shows whose library id went stale still belongs to Shows by its path.
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "', library_id = 3 WHERE id = 101");

        $tables = new PurgeWorkTables($this->main, new SqliteRunnerFactory(), $this->logger);
        self::assertSucceeded($tables->reset());
        self::assertSucceeded((new MediaFileRemovalRepository($this->main, $this->logger, new SqliteRunnerFactory()))->stageFilesForLibrary(2));
        self::assertSucceeded((new MediaIdentityPurgeRepository($this->main, $this->logger, new SqliteRunnerFactory()))->stageTitlesForLibrary(2));

        // The Anime library's own path holds Show B, and Show C's folder is the same folder in
        // another case, so both are Anime's, and nothing of Shows or Music is.
        self::assertSame([110, 130], $this->ids('SELECT id FROM temp.' . PurgeWorkTables::FILES . ' ORDER BY id'));
        self::assertSame([11, 13], $this->ids('SELECT id FROM temp.' . PurgeWorkTables::TITLES . ' ORDER BY id'));
        $this->assertNoFullScan();

        self::assertSucceeded($tables->reset());
        self::assertSucceeded((new MediaFileRemovalRepository($this->main, $this->logger, new SqliteRunnerFactory()))->stageFilesForLibrary(1));
        self::assertSucceeded((new MediaIdentityPurgeRepository($this->main, $this->logger, new SqliteRunnerFactory()))->stageTitlesForLibrary(1));

        self::assertSame([100, 101], $this->ids('SELECT id FROM temp.' . PurgeWorkTables::FILES . ' ORDER BY id'));
        self::assertSame([10], $this->ids('SELECT id FROM temp.' . PurgeWorkTables::TITLES . ' ORDER BY id'));
        $this->assertNoFullScan();
    }

    /** No statement the staging ran was planned as a full scan of the files or the titles. */
    private function assertNoFullScan(): void
    {
        $scans = array_values(array_filter(
            $this->logger->messagesAt(LogLevel::Debug),
            static fn(string $message): bool => str_contains($message, "full SCAN of hot table 'media_files'") || str_contains($message, "full SCAN of hot table 'media_titles'"),
        ));

        self::assertSame([], $scans, 'The staging resolved every row of the table rather than reading its scope.');
    }

    /** @param list<string> $paths */
    private function library(int $id, string $name, array $paths): void
    {
        $this->exec("INSERT INTO libraries (id, name) VALUES ({$id}, '{$name}')");
        foreach ($paths as $path) {
            $this->exec("INSERT INTO library_paths (library_id, path) VALUES ({$id}, '{$path}')");
        }
    }

    /**
     * A title at `$path` with one file of an episode of its own for each id given.
     *
     * @param list<int> $fileIds
     */
    private function title(int $id, string $path, array $fileIds): void
    {
        $now = self::NOW;
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES ({$id}, 'Title {$id}', '{$path}', '{$now}', '{$now}')");
        foreach ($fileIds as $fileId) {
            $this->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$fileId}, {$id}, '{$now}', '{$now}')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$fileId}, {$fileId}, '{$path}/E{$fileId}.mkv', 'E{$fileId}.mkv', 'mkv', 1000, 1748000000, '{$now}')");
        }
    }

    /** @return list<int> */
    private function ids(string $sql): array
    {
        $rows = $this->db->query($sql);
        self::assertNotFalse($rows);
        $ids = [];
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = RowCast::int($row[0] ?? null);
        }

        return $ids;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
