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
use App\Library\Identity\SameIdentitySql;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The triggers that keep a side file's line in step with its video, and the readers of a video's
 * side files, seek `idx_media_items_video`, so none reads every line of `media_items`.
 *
 * A library holds a side file or two beside most videos, and many videos with none, which is the
 * library this test builds before it reads the statistics, and each statement looks up the side
 * files of one video.
 */
final class SideFileLinesPlanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-18 10:00:00';

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('side-file-lines-plan');
        $this->runMigration();
        $db = $this->db();
        $db->exec('BEGIN');
        // A thousand series of three videos each, and two side files of each video of the first.
        for ($title = 1; $title <= 1000; $title++) {
            self::assertTrue($db->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($title, 'Show $title', '/tv/Show $title', 'series', '" . self::NOW . "', '" . self::NOW . "')"));
        }
        for ($video = 1; $video <= 3000; $video++) {
            $title = intdiv($video - 1, 3) + 1;
            self::assertTrue($db->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ($video, $title, 'media', '" . self::NOW . "', '" . self::NOW . "')"));
        }
        for ($side = 1; $side <= 2000; $side++) {
            $video = $side % 1000 + 1;
            $title = intdiv($video - 1, 3) + 1;
            self::assertTrue($db->exec("INSERT INTO media_items (id, media_title_id, kind, video_item_id, created_at, updated_at) VALUES (" . (10000 + $side) . ", $title, 'companion', $video, '" . self::NOW . "', '" . self::NOW . "')"));
        }
        $db->exec('COMMIT');
        $db->exec('ANALYZE main');
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** The triggers ask whether a video's line has side files, and change their lines, by this seek. */
    public function testTheSideFilesOfAVideoAreFoundThroughTheirIndex(): void
    {
        foreach (['SELECT 1 FROM media_items c WHERE c.video_item_id = 5', 'SELECT c.id FROM media_items c WHERE c.video_item_id = 5 AND c.media_title_id = 2'] as $sql) {
            $plan = $this->plan($sql);

            self::assertStringContainsString('idx_media_items_video', $plan, $plan);
            self::assertStringNotContainsString('SCAN c', $plan, $plan);
        }
    }

    /** The lines of one identity read the side files of a video nothing identified by the same seek. */
    public function testTheLinesOfAVideosIdentityReadItsSideFilesThroughTheirIndex(): void
    {
        $plan = $this->plan('SELECT 1 FROM media_items i WHERE i.id = 5 AND 10004 IN (' . SameIdentitySql::itemIds('i')->sql . ')');

        self::assertStringContainsString('idx_media_items_video', $plan, $plan);
        self::assertStringNotContainsString('SCAN _si_other', $plan, $plan);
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
