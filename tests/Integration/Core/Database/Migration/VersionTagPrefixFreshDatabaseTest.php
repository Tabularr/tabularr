<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A database built from {@see \App\Core\Database\Schema\CurrentSchema} stores no version-tag
 * prefix, so a new install tags files with the default `TB`. Only V161 writes `MB`, and only
 * on a database that existed before it.
 */
final class VersionTagPrefixFreshDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAFreshDatabaseStartsOnTheNewDefault(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('version-tag-fresh'));
        $logger = self::createStub(LoggerInterface::class);
        $library = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        $runtime = new RuntimeDatabase($logger, dirname($library->getDatabasePath()));

        (new SchemaMigrator(new SystemMonotonicClock(), $library, $logger, $runtime, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        $db = $library->getDb();
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $db->querySingle('PRAGMA user_version'));
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM app_settings WHERE setting_key = 'tasks.version_tag.prefix'"));
        self::assertSame('TB', SettingsRegistry::defaultFor('tasks.version_tag.prefix'));
        self::assertSame('TB', VersionTagStyleFactory::normalizePrefix(''));
    }
}
