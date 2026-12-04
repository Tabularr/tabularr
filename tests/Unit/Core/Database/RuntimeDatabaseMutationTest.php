<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies retired-cache cleanup and refused legacy imports in temporary database files. */
final class RuntimeDatabaseMutationTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    public function testTheRuntimePathTrimsTrailingSeparators(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-path');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir . '/\\');
        self::assertSame($dir . '/runtime.db', $runtime->getDatabasePath());
    }

    public function testRetiredDopusAndMediaInfoFilesAndSidecarsAreRemoved(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-retired');
        foreach (['Cache_Dopus.db', 'Cache_MediaInfo.db'] as $name) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                file_put_contents($dir . '/' . $name . $suffix, 'retired cache');
            }
        }
        $main = new SqliteConnection($dir . '/main.db');
        try {
            self::assertSucceeded((new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($main));
            self::assertSame([], glob($dir . '/Cache_*'));
        } finally {
            $main->close();
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function importFailures(): iterable
    {
        yield 'refused copy' => [false];
        yield 'refused detach' => [true];
    }

    #[DataProvider('importFailures')]
    public function testARefusedImportRetainsItsSourceAndCompletesAfterTheRefusalEnds(bool $detach): void
    {
        $dir = $this->createTemporaryDirectory('runtime-import');
        $main = new SqliteConnection($dir . '/main.db');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir);
        $legacyPath = $dir . '/Cache_MKVMerge.db';
        try {
            self::assertSucceeded($runtime->ensureAttached($main));
            $legacy = new SqliteConnection($legacyPath);
            self::assertTrue($legacy->exec('CREATE TABLE Cache_MKVMerge (path TEXT, modified INTEGER, filesize INTEGER, json TEXT)'));
            self::assertTrue($legacy->exec("INSERT INTO Cache_MKVMerge VALUES ('/movie.mkv', 123, 456, '{}')"));
            $legacy->close();
            $main->setAuthorizer(static function (int $action, ?string $table) use ($detach): int {
                $refused = $detach
                    ? $action === SQLite3::DETACH
                    : $action === SQLite3::INSERT && $table === 'cache_mkvmerge_entries';
                return $refused ? SQLite3::DENY : SQLite3::OK;
            });
            self::assertSucceeded($runtime->ensureAttached($main));
            self::assertFileExists($legacyPath);
            self::assertSucceeded($runtime->ensureAttached($main));
            self::assertFileExists($legacyPath);
            $main->setAuthorizer(null);
            self::assertSucceeded($runtime->ensureAttached($main));
            self::assertFileDoesNotExist($legacyPath);
            self::assertNull($main->querySingle("SELECT name FROM pragma_database_list WHERE name = 'legacy_mkv'"));
            self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_mkvmerge_entries'));
            self::assertSame('{}', $main->querySingle("SELECT payload_json FROM runtime.cache_mkvmerge_entries WHERE path = '/movie.mkv'"));
        } finally {
            $main->setAuthorizer(null);
            $main->close();
        }
    }
}
