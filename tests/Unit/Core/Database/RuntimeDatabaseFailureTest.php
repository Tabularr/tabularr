<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins attachment failures and preserves data needed by a later retry. */
final class RuntimeDatabaseFailureTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use AssertsResults;

    public function testMissingDirectoryAndDatabaseAreCreatedAndAttachmentIsRepeatable(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-missing') . '/nested';
        $db = new SqliteConnection(':memory:');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir);
        try {
            $first = $runtime->ensureAttached($db);
            $db->exec("INSERT INTO runtime.cache_library_statistics VALUES (7, '{\"count\":3}')");
            $second = $runtime->ensureAttached($db);
            self::assertSame([true, true, '{"count":3}', true], [
                $first->isSuccess(), $second->isSuccess(),
                $db->querySingle('SELECT payload_json FROM runtime.cache_library_statistics WHERE library_id = 7'),
                is_file($runtime->getDatabasePath()),
            ]);
        } finally {
            $db->close();
        }
    }

    /** The main connection does not create files, and an ATTACH takes its connection's flags. */
    public function testAMissingRuntimeFileIsMadeBesideAMainConnectionThatMayNotCreate(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-beside');
        (new SqliteConnection($dir . '/tabularr.db'))->close();
        $db = new SqliteConnection($dir . '/tabularr.db', SQLITE3_OPEN_READWRITE);
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir);
        try {
            $attached = $runtime->ensureAttached($db);
            self::assertTrue($attached->isSuccess(), $attached->getMessage());
            self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM runtime.events'));
        } finally {
            $db->close();
        }
    }

    public function testCorruptRuntimeFileRefusesAttachmentWithoutReplacingItsBytes(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-corrupt');
        file_put_contents($dir . '/runtime.db', 'corrupt database');
        $db = new SqliteConnection(':memory:');
        try {
            $result = (new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($db);
            self::assertSame([true, 'corrupt database'], [
                $result->isFailure(), file_get_contents($dir . '/runtime.db'),
            ]);
            self::assertStringContainsString('Failed to ATTACH runtime.db', $result->getMessage());
        } finally {
            $db->close();
        }
    }

    public function testAnAuthorizerRefusalReportsTheAttachPreparationFailure(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-denied');
        $db = new SqliteConnection(':memory:');
        $db->setAuthorizer(static fn(int $action): int => $action === SQLite3::ATTACH ? SQLite3::DENY : SQLite3::OK);
        try {
            $result = (new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($db);
            self::assertTrue($result->isFailure());
            self::assertStringContainsString('Failed to prepare the runtime.db ATTACH', $result->getMessage());
        } finally {
            $db->setAuthorizer(null);
            $db->close();
        }
    }

    public function testAnExclusiveRuntimeLockIsReportedAndRetryWorksAfterRelease(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-locked');
        $holder = new SqliteConnection($dir . '/runtime.db');
        $holder->exec('CREATE TABLE sentinel (value TEXT)');
        $holder->exec("INSERT INTO sentinel VALUES ('original')");
        $holder->exec('PRAGMA user_version = ' . \App\Core\Database\Migration\RuntimeSchemaMigrator::SCHEMA_VERSION);
        $holder->exec('BEGIN EXCLUSIVE');
        $db = new SqliteConnection(':memory:');
        $db->busyTimeout(1);
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir);
        try {
            $refused = $runtime->ensureAttached($db);
            $holder->exec('ROLLBACK');
            $retried = $runtime->ensureAttached($db);
            self::assertSame([true, true, 'original'], [
                $refused->isFailure(), $retried->isSuccess(),
                $db->querySingle('SELECT value FROM runtime.sentinel'),
            ]);
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
            $db->close();
        }
    }

    /**
     * A lock held on runtime.db when the ATTACH runs is tried again, as a busy read is, so a lock
     * that ends during the retries costs the request nothing. The holder lets go when the first
     * retry is logged, which is the moment the ATTACH waits before its second try.
     */
    public function testALockThatEndsWhileTheAttachIsTriedAgainIsWaitedOut(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-locked-then-free');
        $holder = $this->lockedRuntime($dir);
        $db = new SqliteConnection(':memory:');
        $db->busyTimeout(1);
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function (string|array $message) use ($holder): void {
            if (is_string($message) && str_contains($message, 'ATTACH runs again')) {
                $holder->exec('ROLLBACK');
            }
        });
        try {
            $attached = (new RuntimeDatabase($logger, $dir))->ensureAttached($db);
            self::assertTrue($attached->isSuccess(), $attached->getMessage());
            self::assertSame('original', $db->querySingle('SELECT value FROM runtime.sentinel'));
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
            $db->close();
        }
    }

    /**
     * The busy handler already waits the connection's busy timeout inside the ATTACH, so a try
     * that waited that long is not tried again. Three tries of production's 30 seconds kept a
     * worker that started under a lock waiting about 96 seconds a connection. Here the busy
     * timeout is 400 ms and the lock outlasts it, so the ATTACH gives up after one wait.
     */
    public function testAnAttachThatWaitedTheBusyTimeoutIsNotTriedAgain(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-locked-long');
        $holder = $this->lockedRuntime($dir);
        $db = new SqliteConnection(':memory:');
        $db->busyTimeout(400);
        $retries = 0;
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(static function (string|array $message) use (&$retries): void {
            if (is_string($message) && str_contains($message, 'ATTACH runs again')) {
                $retries++;
            }
        });
        try {
            $started = hrtime(true);
            $attached = (new RuntimeDatabase($logger, $dir))->ensureAttached($db);
            $waitedMs = intdiv(hrtime(true) - $started, 1_000_000);

            self::assertTrue($attached->isFailure());
            self::assertSame(0, $retries, 'The ATTACH was tried again after it waited the busy timeout.');
            // The count of tries is the proof. The wait only shows that the one try waited, because
            // a machine under load stretches a single busy timeout past any upper bound worth setting.
            self::assertGreaterThanOrEqual(350, $waitedMs);
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
            $db->close();
        }
    }

    /**
     * When the lock outlasts the retries, a read of the runtime schema fails because the schema
     * is not there, which SQLite words as "no such table". The connection adds why, so the log
     * names the lock and a reader is told the database is busy rather than that it reported an
     * error. An ATTACH that later succeeds clears the reason.
     */
    public function testAReadAfterALockedAttachSaysTheDatabaseIsBusy(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-locked-read');
        $holder = $this->lockedRuntime($dir);
        $db = new SqliteConnection(':memory:');
        $db->busyTimeout(1);
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir);
        try {
            self::assertTrue($runtime->ensureAttached($db)->isFailure());

            self::assertFalse($db->prepare('SELECT value FROM runtime.sentinel'));
            $message = $db->lastErrorMsg();
            self::assertStringStartsWith('no such table: runtime.sentinel', $message);
            self::assertStringContainsString('database is locked', $message);
            self::assertSame(
                ReaderMessage::DATABASE_BUSY,
                ReaderMessage::of(Result::databaseFailure('prepare failed (1): ' . $message)),
            );

            $holder->exec('ROLLBACK');
            self::assertTrue($runtime->ensureAttached($db)->isSuccess());
            self::assertFalse($db->prepare('SELECT value FROM runtime.missing_table'));
            self::assertSame('no such table: runtime.missing_table', $db->lastErrorMsg());
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
            $db->close();
        }
    }

    /** A runtime.db with one row in `sentinel`, held by a connection in an exclusive transaction. */
    private function lockedRuntime(string $dir): SqliteConnection
    {
        $holder = new SqliteConnection($dir . '/runtime.db');
        $holder->exec('CREATE TABLE sentinel (value TEXT)');
        $holder->exec("INSERT INTO sentinel VALUES ('original')");
        $holder->exec('PRAGMA user_version = ' . \App\Core\Database\Migration\RuntimeSchemaMigrator::SCHEMA_VERSION);
        $holder->exec('BEGIN EXCLUSIVE');

        return $holder;
    }

    public function testStatisticsStagingSurvivesARefusedCopyAndMovesOnRetry(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-statistics');
        $db = new SqliteConnection(':memory:');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir);
        self::assertSucceeded($runtime->ensureAttached($db));
        $db->exec('CREATE TABLE library_statistics_staging (library_id INTEGER, payload_json TEXT)');
        $db->exec("INSERT INTO library_statistics_staging VALUES (8, '{\"count\":4}')");
        $db->setAuthorizer(static fn(int $action, ?string $table): int
            => $action === SQLite3::INSERT && $table === 'cache_library_statistics' ? SQLite3::DENY : SQLite3::OK);
        try {
            $result = $runtime->ensureAttached($db);
            self::assertTrue($result->isFailure());
            self::assertStringContainsString('Could not move library statistics', $result->getMessage());
            self::assertSame('{"count":4}', $db->querySingle('SELECT payload_json FROM library_statistics_staging'));
            $db->setAuthorizer(null);
            self::assertSucceeded($runtime->ensureAttached($db));
            self::assertSame(['{"count":4}', 0], [
                $db->querySingle('SELECT payload_json FROM runtime.cache_library_statistics WHERE library_id = 8'),
                $db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'library_statistics_staging'"),
            ]);
        } finally {
            $db->setAuthorizer(null);
            $db->close();
        }
    }

    public function testARefusedStagingDropIsReportedAfterTheCopy(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-drop');
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE library_statistics_staging (library_id INTEGER, payload_json TEXT)');
        $db->exec("INSERT INTO library_statistics_staging VALUES (9, '{}')");
        $db->setAuthorizer(static fn(int $action, ?string $table): int
            => $action === SQLite3::DROP_TABLE && $table === 'library_statistics_staging' ? SQLite3::DENY : SQLite3::OK);
        try {
            $result = (new RuntimeDatabase(self::createStub(LoggerInterface::class), $dir))->ensureAttached($db);
            self::assertTrue($result->isFailure());
            self::assertStringContainsString('Could not retire library statistics staging', $result->getMessage());
            self::assertSame('{}', $db->querySingle('SELECT payload_json FROM runtime.cache_library_statistics WHERE library_id = 9'));
        } finally {
            $db->setAuthorizer(null);
            $db->close();
        }
    }

    public function testAnUnreadableLegacyCacheRemainsAvailableForRetry(): void
    {
        $dir = $this->createTemporaryDirectory('runtime-legacy');
        file_put_contents($dir . '/Cache_MKVMerge.db', 'corrupt legacy cache');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('Could not attach the legacy mkvmerge cache'),
            'RuntimeDatabase',
        );
        $db = new SqliteConnection(':memory:');
        try {
            $result = (new RuntimeDatabase($logger, $dir))->ensureAttached($db);
            self::assertSame([true, 'corrupt legacy cache'], [
                $result->isSuccess(), file_get_contents($dir . '/Cache_MKVMerge.db'),
            ]);
        } finally {
            $db->close();
        }
    }
}
