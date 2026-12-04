<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Database;

use App\Config\AppSettingsRepository;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The settings read that bounds how many backup files retention deletes, run against a
 * real database.
 *
 * `BackupService::pruneOldBackups()` unlinks every backup past `backups.retention_count`,
 * and every caller of {@see AppSettingsRepository::getByKey()} in the suite stubs it. A
 * read that fails now keeps every backup, so the read itself has to be known to work.
 */
final class GuardSettingReadTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('guard-setting');
        $this->runMigration();
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    public function testTheStoredRetentionCountIsReadBack(): void
    {
        $repository = $this->repository();
        self::assertTrue(
            $repository->upsertRaw('backups.retention_count', '50')->isSuccess(),
        );

        $result = $repository->getByKey('backups.retention_count');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(50, $result->getValue()['value'] ?? null);
    }

    /** An absent key is an empty row, not a failure, and the caller reads its default. */
    public function testAnAbsentKeyIsAnEmptyRow(): void
    {
        $result = $this->repository()->getByKey('backups.retention_count');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    public function testASoftDeletedKeyIsNotReadBack(): void
    {
        $repository = $this->repository();
        self::assertTrue(
            $repository->upsertRaw('backups.retention_count', '50')->isSuccess(),
        );
        self::assertTrue($repository->softDeleteKeys(['backups.retention_count'])->isSuccess());

        $result = $repository->getByKey('backups.retention_count');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    // -- Fixtures

    private function repository(): AppSettingsRepository
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::successWithInt(1, 'bumped', LogLevel::Debug));

        return new AppSettingsRepository(
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            $cache,
            self::createStub(ResultHandler::class),
        );
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $config->method('getDbDir')->willReturn($this->tempDir);


        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
