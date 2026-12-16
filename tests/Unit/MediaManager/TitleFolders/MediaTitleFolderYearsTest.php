<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\TitleFolders;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * {@see MediaTitleFolderChoiceRepository::yearsOfTitleAt()} gives Shorten the Title Folder the years
 * the library holds for a title, which say where the year stands in its folder's name: the title's
 * own year and the year of each media manager in use, once each, read on a migrated database.
 */
final class MediaTitleFolderYearsTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $tempDir = '';

    public function testTheYearsOfATitleAreItsOwnAndEachManagersOnceEach(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('folder-years');
        $main = $this->main();
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));
        new SchemaMigrator(new SystemMonotonicClock(), $main, self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock())->migrate();
        $db = $main->getDb();
        $now = '2026-12-16 00:00:00';
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'sonarr-2', 'Sonarr 4K', 'sonarr'), (3, 'sonarr-3', 'Sonarr Off', 'sonarr')");
        $db->exec('UPDATE connections SET enabled = CASE id WHEN 3 THEN 0 ELSE 1 END');
        $db->exec("INSERT INTO media_titles (id, title_path, release_year, created_at, updated_at) VALUES (1, '/media/Series/Eighty Six2021 {tvdb-1}', 2021, '{$now}', '{$now}'), (2, '/media/Series/Other', NULL, '{$now}', '{$now}')");
        $db->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, year, created_at, updated_at) VALUES (1, 1, 'sonarr', 2021, '{$now}', '{$now}'), (1, 2, 'sonarr', 2020, '{$now}', '{$now}'), (1, 3, 'sonarr', 1999, '{$now}', '{$now}'), (2, 1, 'sonarr', NULL, '{$now}', '{$now}')");
        $repository = new MediaTitleFolderChoiceRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());

        $years = self::assertSucceeded($repository->yearsOfTitleAt('/media/Series/Eighty Six2021 {tvdb-1}'));
        sort($years);

        self::assertSame([2020, 2021], $years, 'a manager that is off gives no year');
        self::assertSame([], self::assertSucceeded($repository->yearsOfTitleAt('/media/Series/Other')), 'a title with no year anywhere has none');
        self::assertSame([], self::assertSucceeded($repository->yearsOfTitleAt('/media/Series/Nowhere')), 'a folder no title holds has none');
    }

    private function main(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);

        return new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }
}
