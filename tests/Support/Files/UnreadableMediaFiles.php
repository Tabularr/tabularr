<?php

declare(strict_types=1);

namespace Tests\Support\Files;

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
use App\Library\Files\MediaFileRepository;
use Tests\Support\MigrationStates;

/**
 * A real {@see MediaFileRepository} on a migrated database whose `media_files` table cannot be
 * read, as a damaged or busy database answers, so a test sees what a caller does with a read
 * the database did not answer rather than with a file the library does not hold.
 */
trait UnreadableMediaFiles
{
    /**
     * The database, kept on the test, because the temporary folder's cleanup closes the
     * databases a test's properties hold before it removes the folder.
     */
    private ?MainDatabase $unreadableDatabase = null;

    /** @param string $dir An empty folder the test owns, which holds the database. */
    private function unreadableMediaFiles(string $dir): MediaFileRepository
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $database = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug));
        (new SchemaMigrator(new SystemMonotonicClock(), $database, $logger, $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        $database->getDb()->exec('ALTER TABLE media_files RENAME TO unreadable_media_files');
        $this->unreadableDatabase = $database;

        return new MediaFileRepository($database, $logger, new SqliteRunnerFactory());
    }
}
