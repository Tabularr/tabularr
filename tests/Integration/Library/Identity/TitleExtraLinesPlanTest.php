<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Identity\MediaIdentityPurgeRepository;
use App\Library\Identity\MediaIdentityRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The read of an extra's lines and the purge of an extra that lost its last line both seek
 * `idx_media_items_title_extra`, so neither reads every line of `media_items`.
 *
 * A library holds a few lines of extras beside many films and episodes, which is the library this
 * test builds before it reads the statistics, and each statement looks up the lines of one extra.
 */
final class TitleExtraLinesPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-18 10:00:00';

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('title-extra-lines-plan');
        $this->runMigration();
        $db = $this->db();
        $db->exec('BEGIN');
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Film', '/m/Film (2001)', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
        for ($extra = 1; $extra <= 5; $extra++) {
            $db->exec("INSERT INTO media_title_extras (id, media_title_id, extra_key, created_at, updated_at) VALUES ($extra, 1, 'trailers/teaser $extra', '" . self::NOW . "', '" . self::NOW . "')");
        }
        for ($item = 1; $item <= 3000; $item++) {
            $isExtra = $item <= 10;
            $kind = $isExtra ? "'extra'" : "'media'";
            $key = $isExtra ? "'trailers/teaser " . (($item - 1) % 5 + 1) . "'" : 'NULL';
            $extraId = $isExtra ? (string) (($item - 1) % 5 + 1) : 'NULL';
            $part = $isExtra ? 1 : $item;
            $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, extra_key, media_title_extra_id, created_at, updated_at) VALUES ($item, 1, $part, $kind, $key, $extraId, '" . self::NOW . "', '" . self::NOW . "')");
        }
        $db->exec('COMMIT');
        $db->exec('ANALYZE main');
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testTheLinesOfAnExtraAreReadThroughTheirIndex(): void
    {
        $plan = $this->plan(str_replace([':title_id', ':extra_key'], ['1', "'trailers/teaser 2'"], MediaIdentityRepository::EXTRA_LINES_SQL));

        self::assertStringContainsString('SEARCH mi USING COVERING INDEX idx_media_items_title_extra', $plan, $plan);
        self::assertStringNotContainsString('SCAN mi', $plan, $plan);
    }

    public function testThePurgeOfAnExtraWithoutLinesSeeksItsLines(): void
    {
        $plan = $this->plan(str_replace(':ids', "'[2,3]'", MediaIdentityPurgeRepository::DELETE_EXTRAS_WITHOUT_LINES_SQL));

        self::assertStringContainsString('idx_media_items_title_extra', $plan, $plan);
        self::assertStringNotContainsString('SCAN mi', $plan, $plan);
    }

    private function plan(string $sql): string
    {
        $result = $this->db()->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result, $this->db()->lastErrorMsg());
        $plan = '';
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan .= RowCast::string($row['detail'] ?? null) . "\n";
        }

        return $plan;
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
