<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Database\SqliteFileSwap;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The page-cache ceiling a library connection opens with, and what outranks it.
 *
 * The ceiling is a setting and nothing measures the library to derive it. A connection
 * carries the configured value for its whole life, including across the reopen a restore
 * forces, and only a spawning process may pin a different one through the environment.
 */
final class MainDatabasePageCacheSizingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $dbPath;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('libdbsize');
        $this->dbPath = $this->dir . '/tabularr.db';

        $this->seedLibrary($this->dbPath);
    }

    protected function tearDown(): void
    {
        putenv('SCRIPTS_LIBRARY_CACHE_MB');
        putenv('TABULARR_DB_PATH');

    }

    /** Automatic resolves to one measured figure, and the connection opens at it. */
    public function testAnAutomaticInstallOpensAtTheMeasuredCeiling(): void
    {
        $library = $this->buildLibrary(configuredMb: SettingsRegistry::LIBRARY_CACHE_AUTO_MB);

        self::assertSame(SettingsRegistry::LIBRARY_CACHE_AUTO_MB, $this->ceilingMb($library));
    }

    /** An explicit setting is what the connection gets, whatever Automatic would say. */
    public function testAPinnedCeilingIsUsedVerbatim(): void
    {
        $library = $this->buildLibrary(configuredMb: 16);

        self::assertSame(16, $this->ceilingMb($library));
    }

    /**
     * A scan enrichment lane was handed its ceiling by whoever spawned it, and runs
     * indexed lookups over a changed-title scope rather than the folder view's working
     * set. The environment outranks the setting for exactly that reason.
     */
    public function testAnEnvOverriddenLaneKeepsTheCeilingItWasGiven(): void
    {
        putenv('SCRIPTS_LIBRARY_CACHE_MB=8');

        $library = $this->buildLibrary(configuredMb: 400);

        self::assertSame(8, $this->ceilingMb($library));
    }

    /**
     * A restore replaces the file underneath a process that does not exit. The reopened
     * connection has to carry the ceiling again, because a connection opened without one
     * runs on SQLite's own 8 MB default for the life of the worker.
     */
    public function testAReopenAfterARestoreKeepsTheCeiling(): void
    {
        $epoch = new DatabaseEpoch($this->dir . '/database-epoch');
        $logger = new SpyLogger();
        $library = $this->buildLibrary(configuredMb: 128, epoch: $epoch, logger: $logger);

        $staging = SqliteFileSwap::stagingPath($this->dbPath);
        $this->seedLibrary($staging);

        $swap = SqliteFileSwap::swapIntoPlace($staging, $this->dbPath);
        if ($swap->isFailure()) {
            // Windows refuses the rename while a connection is open; the restore service
            // releases its own handle and retries, so mirror that here.
            $library->close();
            $swap = SqliteFileSwap::swapIntoPlace($staging, $this->dbPath);
        }
        self::assertTrue($swap->isSuccess(), $swap->getMessage());
        SqliteFileSwap::releaseStaging($staging);
        self::assertTrue($epoch->bump()->isSuccess());

        self::assertTrue($library->reopenIfReplaced());
        self::assertStringContainsString('was replaced by a restore', implode("\n", $logger->messagesAt(LogLevel::Notice)));
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));

        self::assertSame(128, $this->ceilingMb($library));

        // Reopened above, so it is open again here, and on Windows an open handle refuses
        // the unlink of the file under it.
        $library->close();
    }

    /**
     * The background runner lowers its own ceiling after it opens the library, and a restore that
     * reopens the connection must not hand it the full ceiling back.
     */
    public function testAHeldCeilingIsLowerAndSurvivesAReopen(): void
    {
        $epoch = new DatabaseEpoch($this->dir . '/database-epoch');
        $library = $this->buildLibrary(configuredMb: 64, epoch: $epoch);

        self::assertTrue($library->holdPageCacheTo(8));
        self::assertSame(8, $this->ceilingMb($library));

        $library->close();
        self::assertTrue($library->reopen());

        self::assertSame(8, $this->ceilingMb($library));
        $library->close();
    }

    /** Holding the cache only ever lowers it, so a smaller setting stays as the person set it. */
    public function testHoldingNeverRaisesASmallerCeiling(): void
    {
        $library = $this->buildLibrary(configuredMb: 16);

        self::assertTrue($library->holdPageCacheTo(32));

        self::assertSame(16, $this->ceilingMb($library));
    }

    // helpers

    /** The ceiling this connection is actually configured with, read back off the PRAGMA. */
    private function ceilingMb(MainDatabase $library): int
    {
        $bytes = $library->pageCacheCeilingBytes();
        self::assertNotNull($bytes, 'the connection must report a ceiling');

        return (int) round($bytes / 1048576);
    }

    private function seedLibrary(string $path): void
    {
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
        $db->close();
    }

    private function buildLibrary(int $configuredMb, ?DatabaseEpoch $epoch = null, ?LoggerInterface $logger = null): MainDatabase
    {
        // The path comes from the env override rather than Config, so the fixture never
        // depends on a data root.
        putenv('TABULARR_DB_PATH=' . $this->dbPath);

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->dir);
        $config->method('getLibraryCacheSizeMb')->willReturn($configuredMb);

        $library = new MainDatabase(
            new \App\Core\Utils\SystemMonotonicClock(),
            $config,
            $logger ?? self::createStub(LoggerInterface::class),
            new SqliteConnectionFactory(),
            $epoch,
        );

        putenv('TABULARR_DB_PATH');

        return $library;
    }
}
