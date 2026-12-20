<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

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
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The read of the line a moved file is on seeks the line by the file's row, whatever the planner
 * statistics say.
 *
 * A library holds few extras beside many films and episodes, so true statistics rate the
 * partial index of the extras as tiny, and an earlier form of this read went over every extra once for
 * each file a rename or a move took, which QueryPlanAuditor reported as a scan of `media_items`.
 */
final class ExtraKeyOfFileSeekTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-11-30 10:00:00';

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('extra-key-seek');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testTheReadSeeksTheFilesItemRatherThanReadingEveryExtra(): void
    {
        $db = $this->db();
        $db->exec('BEGIN');
        $db->exec("INSERT INTO libraries (id, config_key, name, kind) VALUES (1, 'films', 'Films', 'library')");
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Film', '/m/Film (2001)', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
        for ($item = 1; $item <= 3000; $item++) {
            if ($item <= 5) {
                self::assertNotFalse($db->exec("INSERT INTO media_title_extras (id, media_title_id, extra_key, created_at, updated_at) VALUES ($item, 1, 'trailer-$item', '" . self::NOW . "', '" . self::NOW . "')"), $db->lastErrorMsg());
            }
            $kind = $item <= 5 ? "'extra'" : "'media'";
            $key = $item <= 5 ? "'trailer-" . $item . "'" : 'NULL';
            $extra = $item <= 5 ? (string) $item : 'NULL';
            $part = $item <= 5 ? 1 : $item;
            self::assertNotFalse($db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, extra_key, media_title_extra_id, created_at, updated_at) VALUES ($item, 1, $part, $kind, $key, $extra, '" . self::NOW . "', '" . self::NOW . "')"), $db->lastErrorMsg());
        }
        $db->exec('COMMIT');
        $db->exec('ANALYZE main.media_items');

        $plan = '';
        $result = $db->query('EXPLAIN QUERY PLAN ' . str_replace([':file', ':companion', ':side'], ['1', "'companion'", '0'], MediaIdentityRepository::LINE_OF_ROW_SQL));
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan .= RowCast::string($row['detail'] ?? null) . "\n";
        }

        self::assertStringNotContainsString('SCAN mi', $plan, $plan);
        self::assertStringContainsString('SEARCH mi USING INTEGER PRIMARY KEY', $plan, $plan);

        self::assertNotFalse($db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, 3, 1, '/m/Film (2001)/Trailers/Film.mkv', 'Film.mkv', 'mkv', 1, 1, '" . self::NOW . "'),
                   (2, 9, 1, '/m/Film (2001)/Film - cd1.mkv', 'Film - cd1.mkv', 'mkv', 1, 1, '" . self::NOW . "')"), $db->lastErrorMsg());
        $repository = new MediaIdentityRepository($this->mainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        self::assertSame(3, $repository->lineOf(FilePlace::extra(1, 'trailer-3'), self::NOW, 1)->getValue(), 'The extra\'s file goes on with its line.');
        self::assertSame(9, $repository->lineOf(FilePlace::film(1, 9), self::NOW, 2)->getValue(), 'A film part goes on with its line.');
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
