<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Database;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Files\MediaFileScopeRepository;
use PHPUnit\Framework\TestCase;

/** Verifies the automatic cadence count excludes work folders and deleted files. */
final class AutomaticScheduleFileCountTest extends TestCase
{
    public function testOnlyLiveLibraryFilesCount(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER, library_id INTEGER, deleted_at TEXT)');
        $db->exec('CREATE TABLE libraries (id INTEGER, kind TEXT)');
        $db->exec("INSERT INTO libraries VALUES (1, 'library'), (2, 'work_folder')");
        $db->exec("INSERT INTO media_files VALUES (1, 1, NULL), (2, 1, NULL), (3, 1, '2026-09-01'), (4, 2, NULL), (5, NULL, NULL)");
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $repo = new MediaFileScopeRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        $result = $repo->countLibraryFiles();
        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
        $db->close();
    }
}
