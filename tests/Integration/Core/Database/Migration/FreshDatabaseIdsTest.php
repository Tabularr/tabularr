<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A new database built beside a used runtime.db, as Start a New Database leaves one, numbers its
 * rows above every id runtime.db holds, so its first job does not show another run's files and log.
 */
final class FreshDatabaseIdsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testANewDatabaseBesideAUsedRuntimeDatabaseStartsItsIdsAboveIt(): void
    {
        $dir = $this->createTemporaryDirectory('fresh-ids');
        $first = $this->build($dir);
        $first->getDb()->exec("INSERT INTO runtime.job_logs (job_id, raw_output) VALUES (64, 'an earlier run')");
        $first->getDb()->exec("INSERT INTO runtime.job_listed_files (job_id, seq, media_file_id) VALUES (64, 1, 9000)");
        $first->close();
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($dir . '/tabularr.db' . $suffix);
        }

        $second = $this->build($dir);
        $db = $second->getDb();

        self::assertSame(64, (int) $db->querySingle("SELECT seq FROM main.sqlite_sequence WHERE name = 'jobs'"));
        self::assertSame(9000, (int) $db->querySingle("SELECT seq FROM main.sqlite_sequence WHERE name = 'media_files'"));
        $second->close();
    }

    public function testANewInstallHasNoSequenceToRaise(): void
    {
        $built = $this->build($this->createTemporaryDirectory('fresh-ids-new'));

        self::assertSame(0, (int) $built->getDb()->querySingle("SELECT COUNT(*) FROM main.sqlite_sequence WHERE name = 'jobs'"));
        $built->close();
    }

    private function build(string $dir): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $main = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $migrator = new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            self::createStub(LoggerInterface::class),
            new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir),
            new CacheSchema(self::createStub(LoggerInterface::class)),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        );
        $migrator->migrate();
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, (int) $main->getDb()->querySingle('PRAGMA user_version'));

        return $main;
    }
}
