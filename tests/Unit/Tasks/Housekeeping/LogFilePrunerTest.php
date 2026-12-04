<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Housekeeping\LogFilePruner;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The pruner deletes files from a directory the app shares with whatever a human left
 * there, so the load-bearing assertions are the ones about what it must NOT delete.
 */
final class LogFilePrunerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $logDir;

    protected function setUp(): void
    {
        $this->logDir = $this->createTemporaryDirectory('logprune');
    }

    public function testDeletesArchivesPastTheRetentionWindow(): void
    {
        $expired = $this->file('app.log.20260101-000000.gz', 40);
        $fresh = $this->file('app.log.20260720-000000.gz', 3);

        $result = $this->pruner(retentionDays: 30)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        self::assertFileDoesNotExist($expired);
        self::assertFileExists($fresh, 'an archive inside the window must survive');
    }

    public function testNeverTouchesForeignFilesHoweverOld(): void
    {
        // Everything here is 400 days old and none of the .log files starts with a line
        // this app writes, so nothing proves them ours. Only the archive may go.
        $liveLog = $this->file('app.log', 400);
        $liveProcessLog = $this->file('scheduler.log', 400);
        $errorLog = $this->file('database_errors.log', 400);
        $handWritten = $this->file('probe.log', 400);
        $foreignArchive = $this->file('backup.20260101-000000.gz', 400);
        $notALog = $this->file('notes.txt', 400);
        $ourArchive = $this->file('app.log.20260101-000000.gz', 400);

        $result = $this->pruner(retentionDays: 30)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        self::assertFileExists($liveLog);
        self::assertFileExists($liveProcessLog);
        self::assertFileExists($errorLog);
        self::assertFileExists($handWritten);
        self::assertFileExists($foreignArchive);
        self::assertFileExists($notALog);
        self::assertFileDoesNotExist($ourArchive);
    }

    public function testDeletesALiveLogNothingHasWrittenToWithinTheWindow(): void
    {
        // A task that stopped running leaves its log behind, and no write ever rotates it
        // again. Every line in it has expired, so retention has to reach it directly.
        $idle = $this->file('system-old-task.log', 40, self::logLine('2026-01-01 00:00:00.000 +00:00'));
        $recent = $this->file('prune-history-and-logs.log', 3, self::logLine('2026-01-01 00:00:00.000 +00:00'));

        $result = $this->pruner(retentionDays: 30)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        self::assertFileDoesNotExist($idle);
        self::assertFileExists($recent, 'a log written inside the window is in use, and its writer rotates it by age');
        self::assertStringContainsString('1 idle log(s)', $result->getMessage());
    }

    public function testRetentionOfZeroKeepsIdleLiveLogsForever(): void
    {
        $idle = $this->file('system-old-task.log', 4000, self::logLine('2015-01-01 00:00:00.000 +00:00'));

        self::assertTrue($this->pruner(retentionDays: 0)->run()->isSuccess());

        self::assertFileExists($idle);
    }

    public function testCompressesArchivesLeftBehindByAFailedInlineRotation(): void
    {
        // Recent, so retention leaves it alone. This asserts the compression half in
        // isolation.
        $plain = $this->file('app.log.20260720-041500', 1, 'plenty of repeating log text ');

        $result = $this->pruner(retentionDays: 30)->run();

        self::assertTrue($result->isSuccess());
        self::assertFileDoesNotExist($plain);
        self::assertFileExists($plain . '.gz');
        self::assertStringContainsString('repeating log text', (string) file_get_contents('compress.zlib://' . $plain . '.gz'));
        self::assertStringContainsString('Compressed 1 log archive', $result->getMessage());
    }

    /** A process that has not noticed the rotation may still be writing into a young archive. */
    public function testLeavesAnArchiveThatHasNotSettledPlain(): void
    {
        $young = $this->file('app.log.' . gmdate('Ymd-His', time() - 10), 0, 'still taking lines ');

        $result = $this->pruner(retentionDays: 30)->run();

        self::assertTrue($result->isSuccess());
        self::assertFileExists($young);
        self::assertFileDoesNotExist($young . '.gz');
    }

    public function testLeavesANumberedRotationSlotItDidNotWrite(): void
    {
        $foreign = $this->file('app.log.1', 200, 'external rotator ');

        self::assertTrue($this->pruner(retentionDays: 30)->run()->isSuccess());

        self::assertFileExists($foreign);
        self::assertFileDoesNotExist($foreign . '.gz');
    }

    public function testAnExpiredPlainArchiveIsCompressedThenStillDeleted(): void
    {
        // Compression must not reset the retention clock: the .gz inherits the source
        // mtime, so a 90-day-old plain archive is gone by the end of the same run.
        $plain = $this->file('app.log.20260101-000000', 90, 'ancient ');

        $result = $this->pruner(retentionDays: 30)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        self::assertFileDoesNotExist($plain);
        self::assertFileDoesNotExist($plain . '.gz');
    }

    public function testRetentionOfZeroKeepsArchivesForever(): void
    {
        $ancient = $this->file('app.log.20200101-000000.gz', 4000);

        $result = $this->pruner(retentionDays: 0)->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
        self::assertFileExists($ancient);
        self::assertStringContainsString('retention is disabled', $result->getMessage());
    }

    public function testCompressionStillRunsWhenRetentionIsDisabled(): void
    {
        $plain = $this->file('app.log.20260720-041500', 1, 'still worth compressing ');

        $result = $this->pruner(retentionDays: 0)->run();

        self::assertTrue($result->isSuccess());
        self::assertFileExists($plain . '.gz');
        self::assertStringContainsString('Compressed 1 log archive', $result->getMessage());
    }

    public function testMissingLogDirectoryIsANoOpNotAFailure(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getLogDir')->willReturn($this->logDir . '/does-not-exist');
        $config->method('settingInt')->willReturn(30);

        $result = (new LogFilePruner($config, self::createStub(LoggerInterface::class)))->run();

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue());
    }

    public function testDoesNotDescendIntoSubdirectories(): void
    {
        // A directory whose NAME matches the archive pattern must not be unlinked, and
        // an old archive nested inside it is out of scope (the sweep is flat).
        $nested = $this->logDir . '/app.log.20260101-000000.gz';
        mkdir($nested);
        $inside = $nested . '/app.log.20260101-000000.gz';
        file_put_contents($inside, 'x');
        touch($inside, time() - 86400 * 400);

        self::assertTrue($this->pruner(retentionDays: 30)->run()->isSuccess());

        self::assertDirectoryExists($nested);
        self::assertFileExists($inside);

        @unlink($inside);
        @rmdir($nested);
    }

    private function pruner(int $retentionDays): LogFilePruner
    {
        $config = self::createStub(Config::class);
        $config->method('getLogDir')->willReturn($this->logDir);
        $config->method('settingInt')->willReturn($retentionDays);

        return new LogFilePruner($config, self::createStub(LoggerInterface::class));
    }

    /** A log line as this app writes it, with the given stamp. */
    private static function logLine(string $stamp): string
    {
        return '[INFO] ' . $stamp . ': [LogFilePrunerTest] line' . PHP_EOL;
    }

    /** Creates a file aged `$ageDays` days and returns its absolute path. */
    private function file(string $name, int $ageDays, string $content = 'x'): string
    {
        $path = $this->logDir . '/' . $name;
        file_put_contents($path, str_repeat($content, 200));
        touch($path, time() - $ageDays * 86400);

        return $path;
    }
}
