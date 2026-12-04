<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\MainDatabasePermit;
use App\Core\Models\LogLevel;
use App\Core\Utils\SystemMonotonicClock;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Who may open the main database, and who may create it.
 */
final class MainDatabasePermitTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;
    private MainDatabasePermit $permit;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('permit') . '/tabularr.db';
        $this->permit = new MainDatabasePermit();
        putenv('TABULARR_DB_PATH=' . $this->path);
    }

    protected function tearDown(): void
    {
        putenv('TABULARR_DB_PATH');
    }

    public function testNothingOpensBeforeACheckHasPassed(): void
    {
        self::assertSame(
            'The main database was not opened, because no start check has passed it yet.',
            $this->refusalOfAnOpen(),
        );
        self::assertFileDoesNotExist($this->path);
    }

    public function testAStoppedStartOpensNothingAndSaysWhy(): void
    {
        $this->permit->allowNew();
        $this->permit->refuse('The app stopped.');

        self::assertSame('The app stopped.', $this->refusalOfAnOpen());
        self::assertFileDoesNotExist($this->path);
    }

    public function testAnEmptyFileStaysEmptyWhileTheStartIsStopped(): void
    {
        file_put_contents($this->path, '');
        $this->permit->refuse('The app stopped.');

        self::assertSame('The app stopped.', $this->refusalOfAnOpen());
        clearstatcache();
        self::assertSame(0, filesize($this->path));
    }

    public function testAFileThatVanishedAfterThePassIsNotCreated(): void
    {
        $this->permit->allowExisting();

        self::assertStringStartsWith('Unable to open database:', $this->refusalOfAnOpen());
        self::assertFileDoesNotExist($this->path);
    }

    public function testAPassOpensTheFileThatIsThere(): void
    {
        DatabaseFileFixtures::usable($this->path);
        $this->permit->allowExisting();

        $database = $this->open();
        self::assertSame('kept', $database->getDb()->querySingle('SELECT v FROM t'));
        $database->close();
    }

    public function testANewDatabaseIsCreatedOnlyWhenAllowed(): void
    {
        $this->permit->allowNew();

        $database = $this->open();
        self::assertFileExists($this->path);
        $database->close();
    }

    public function testADatabaseLostWhileTheAppRunsIsNotCreatedByAReopen(): void
    {
        DatabaseFileFixtures::usable($this->path);
        $this->permit->allowExisting();
        $logger = new SpyLogger();
        $database = $this->open($logger);

        $database->close();
        rename($this->path, $this->path . '.away');
        $this->removeSidecars();
        self::assertFalse($database->reopen());

        self::assertFileDoesNotExist($this->path);
        self::assertFalse($database->reopenIfReplaced(), 'A boundary tries again while the file is gone.');
        self::assertFileDoesNotExist($this->path);
        self::assertTrue($database->runtimeAttachmentFailed(), 'Database work waits while the connection is closed.');
        $errors = $logger->messagesAt(LogLevel::Error);
        self::assertCount(1, $errors, 'A loss that lasts is reported once.');
        self::assertStringContainsString('nothing was created in its place', $errors[0]);

        rename($this->path . '.away', $this->path);
        self::assertTrue($database->reopenIfReplaced());
        self::assertFalse($database->runtimeAttachmentFailed());
        self::assertSame('kept', $database->getDb()->querySingle('SELECT v FROM t'));
        self::assertFalse($database->reopenIfReplaced(), 'The reopen that was owed is done.');
        $database->close();
    }

    public function testARecoveryThatFindsNoFileReportsThatItDidNotRecover(): void
    {
        DatabaseFileFixtures::usable($this->path);
        $this->permit->allowExisting();
        $database = $this->open();
        // On Windows an open file cannot be renamed, so the connection is down for the move.
        $database->close();
        rename($this->path, $this->path . '.away');
        $this->removeSidecars();

        self::assertFalse($database->recoverWedgedConnection('a test'));
        self::assertFileDoesNotExist($this->path);
    }

    private function open(?SpyLogger $logger = null): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getLibraryCacheSizeMb')->willReturn(2);

        return new MainDatabase(
            new SystemMonotonicClock(),
            $config,
            $logger ?? new SpyLogger(),
            permit: $this->permit,
        );
    }

    private function refusalOfAnOpen(): string
    {
        try {
            $this->open()->close();
        } catch (\Exception $exception) {
            (new SpyLogger())->error($exception->getMessage());

            return $exception->getMessage();
        }

        self::fail('The database was opened.');
    }

    private function removeSidecars(): void
    {
        foreach (['-wal', '-shm'] as $suffix) {
            if (is_file($this->path . $suffix)) {
                unlink($this->path . $suffix);
            }
        }
    }
}
