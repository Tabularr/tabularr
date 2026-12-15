<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\System;

use App\Backup\BackupRunLock;
use App\Backup\PreUpdateBackupCompression;
use App\Backup\PreUpdateCompressionOutcome;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Background\RunnerStartupWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\GzipFile;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\AfterStartupLauncher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\CompressUpdateBackupsLauncher;
use App\Tasks\System\CompressUpdateBackupsSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Compress Update Backups compresses each backup an update left uncompressed in the backup folder,
 * reports its progress by the bytes read, and says in its closing line what it did. A stopped run
 * leaves its copy for the next run, which removes the part of the archive the stopped run wrote.
 * Its launcher queues it only while Compress Backups is on and a copy waits.
 */
final class CompressUpdateBackupsSystemTaskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private string $backups;
    private bool $compressOn = true;

    /** @var list<array{int, string}> */
    private array $emitted = [];

    /** @var list<array<mixed>> the launches the task handler was asked for, as the launcher wrote them */
    private array $launched = [];

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('compress-update-backups');
        $this->backups = $this->root . '/backups';
        mkdir($this->backups);
    }

    public function testEveryWaitingCopyIsCompressedWithProgressByBytes(): void
    {
        $first = $this->copy('20261201_101500', 600_000);
        $second = $this->copy('20261214_185704', 400_000);
        $firstBytes = (string) file_get_contents($first);

        $outcome = $this->runTask();

        self::assertFalse($outcome->withErrors);
        self::assertFileDoesNotExist($first);
        self::assertFileDoesNotExist($second);
        self::assertFileExists($second . GzipFile::SUFFIX);
        $inflated = $this->root . '/inflated.db';
        self::assertTrue(GzipFile::decompress($first . GzipFile::SUFFIX, $inflated));
        self::assertSame($firstBytes, (string) file_get_contents($inflated), 'The archive holds the copy whole.');
        self::assertMatchesRegularExpression('/^Compress Update Backups compressed 2 backups from before an update from 976\.56 KB to .+\.$/', $outcome->message);

        $lines = array_column($this->emitted, 1);
        self::assertContains('Compressing ' . basename($first) . ' (1 of 2): 0 B of 976.56 KB read.', $lines);
        self::assertContains('Compressing ' . basename($second) . ' (2 of 2): 976.56 KB of 976.56 KB read.', $lines);
        $percents = array_column($this->emitted, 0);
        self::assertNotSame([], $percents);
        self::assertSame($percents, self::sorted($percents), 'The progress only goes forward.');
        self::assertSame(99, $percents[count($percents) - 1], 'The progress reaches the end of the bytes.');
        self::assertGreaterThan(3, count(array_unique($percents)), 'The progress moves within the copies, by the bytes read.');
    }

    public function testARunWithNothingWaitingSaysSo(): void
    {
        $this->copy('20261214_185704', 1000);
        $this->runTask();

        $outcome = $this->runTask();

        self::assertSame('No backup from before an update was waiting to be compressed.', $outcome->message);
        self::assertFalse($outcome->withErrors);
    }

    public function testARunWhileBackupsAreKeptUncompressedCompressesNothing(): void
    {
        $copy = $this->copy('20261214_185704', 1000);
        $this->compressOn = false;

        $outcome = $this->runTask();

        self::assertSame('Compress Update Backups compressed nothing, because Compress Backups is off on the Settings → Backups page.', $outcome->message);
        self::assertFileExists($copy);
        self::assertFileDoesNotExist($copy . GzipFile::SUFFIX);
    }

    /**
     * A run stopped while it compressed left the copy and the part of the archive it wrote. The next
     * run removes the part and compresses the copy.
     */
    public function testTheNextRunCompressesTheCopyAStoppedRunLeft(): void
    {
        $copy = $this->copy('20261214_185704', 1000);
        $part = $copy . '.0a1b2c3d.tmp';
        file_put_contents($part, 'half an archive');
        $otherScratch = $this->backups . '/tabularr_backup_20261214.db.0a1b2c3d.tmp';
        file_put_contents($otherScratch, 'a backup in work');

        $outcome = $this->runTask();

        self::assertFileDoesNotExist($part, 'The part of the stopped run is gone.');
        self::assertFileExists($otherScratch, 'The working file of another backup stays.');
        self::assertFileDoesNotExist($copy);
        self::assertFileExists($copy . GzipFile::SUFFIX);
        self::assertStringStartsWith('Compress Update Backups compressed 1 backup from before an update from', $outcome->message);
    }

    public function testAStopLeavesTheCopiesNotReachedForTheNextRun(): void
    {
        $first = $this->copy('20261201_101500', 1000);
        $second = $this->copy('20261214_185704', 1000);
        $compression = $this->compression();
        $asked = 0;

        $outcome = $compression->compressWaiting(null, static function () use (&$asked): bool {
            return ++$asked > 1;
        })->getValue();

        self::assertInstanceOf(PreUpdateCompressionOutcome::class, $outcome);
        self::assertSame([1, 0, 1], [$outcome->compressed, $outcome->failed, $outcome->notReached]);
        self::assertFileExists($first . GzipFile::SUFFIX);
        self::assertFileExists($second);
        self::assertSame([$second], $compression->waiting());
    }

    public function testOnlyTheCopiesAnUpdateMadeAreCompressed(): void
    {
        $copy = $this->copy('20261214_185704', 1000);
        $backup = $this->backups . '/tabularr_backup_20261214_010000.db';
        file_put_contents($backup, 'a backup');
        $odd = $this->backups . '/pre_update_notes.db';
        file_put_contents($odd, 'not a backup');

        self::assertSame([$copy], $this->compression()->waiting());
    }

    /** @return iterable<string, array{PreUpdateCompressionOutcome, string}> */
    public static function sentences(): iterable
    {
        yield 'nothing' => [new PreUpdateCompressionOutcome(0, 0, 0, 0, 0), 'No backup from before an update was waiting to be compressed.'];
        yield 'one' => [new PreUpdateCompressionOutcome(1, 0, 0, 1_503_238_554, 327_680_000), 'Compress Update Backups compressed 1 backup from before an update from 1.40 GB to 312.50 MB.'];
        yield 'one failed' => [new PreUpdateCompressionOutcome(0, 1, 0, 0, 0), '1 backup from before an update could not be compressed and stays uncompressed. The Settings → Events page says why.'];
        yield 'two not reached' => [new PreUpdateCompressionOutcome(0, 0, 2, 0, 0), '2 backups from before an update wait for the next run.'];
        yield 'all' => [new PreUpdateCompressionOutcome(1, 2, 1, 2048, 1024), 'Compress Update Backups compressed 1 backup from before an update from 2.00 KB to 1.00 KB. 2 backups from before an update could not be compressed and stay uncompressed. The Settings → Events page says why. 1 backup from before an update waits for the next run.'];
    }

    /**
     * The next run removes only the working file that a stopped run of this task wrote, which is the
     * copy's file name, a dot, eight lowercase hex digits, and `.tmp`, at the top of the backup
     * folder. Every other file in work there stays, because a backup, a restore, a download, or
     * another program may own it, so a cleanup that removes one of them fails here.
     */
    #[DataProvider('filesOfOtherWork')]
    public function testTheCleanupRemovesNothingButTheStoppedRunsOwnPart(string $name): void
    {
        $copy = $this->copy('20261214_185704', 1000);
        $part = $copy . '.0a1b2c3d.tmp';
        file_put_contents($part, 'half an archive');
        $other = $this->backups . '/' . str_replace('{copy}', basename($copy), $name);
        if (str_ends_with($name, '/')) {
            mkdir($other, 0777, true);
        } else {
            @mkdir(dirname($other), 0777, true);
            file_put_contents($other, 'work of something else');
        }

        $this->runTask();

        self::assertFileDoesNotExist($part, 'The part of the stopped run is gone.');
        self::assertTrue(file_exists($other), 'The cleanup removed ' . $name);
    }

    /** @return iterable<string, array{string}> */
    public static function filesOfOtherWork(): iterable
    {
        yield 'a scheduled backup in work' => ['backup_20261214_101500.db.0a1b2c3d.tmp'];
        yield 'a backup a person named like an update backup' => ['pre_update_v0.2.0.1-beta_from_v326_20261214_101500.db.gz.0a1b2c3d.tmp'];
        yield 'an archive being written under the archive name' => ['{copy}.gz.0a1b2c3d.tmp'];
        yield 'capital hex digits' => ['{copy}.ABCDEF12.tmp'];
        yield 'seven hex digits' => ['{copy}.0a1b2c3.tmp'];
        yield 'nine hex digits' => ['{copy}.0a1b2c3d4.tmp'];
        yield 'another working word' => ['{copy}.restore-0a1b2c3d.tmp'];
        yield 'a name an update never gives' => ['pre_update_by_hand.db.0a1b2c3d.tmp'];
        yield 'a folder named like the part' => ['{copy}.1a2b3c4d.tmp/'];
        yield 'the staging folder of a move' => ['.tmp/{copy}.1a2b3c4d.tmp'];
        yield 'a subfolder' => ['older/{copy}.1a2b3c4d.tmp'];
        yield 'a part with more after it' => ['{copy}.1a2b3c4d.tmp.part'];
    }

    #[DataProvider('sentences')]
    public function testTheClosingLineSaysWhatTheRunDid(PreUpdateCompressionOutcome $outcome, string $sentence): void
    {
        self::assertSame($sentence, str_replace("\u{00A0}", ' ', $this->task()->sentence($outcome)));
    }

    public function testTheLauncherQueuesTheTaskOnlyWhileACopyWaitsAndCompressionIsOn(): void
    {
        self::assertSame([], $this->launches(), 'Nothing waits, so nothing is queued.');

        $this->copy('20261214_185704', 1000);
        $this->compressOn = false;
        self::assertSame([], $this->launches(), 'Compress Backups is off, so nothing is queued.');

        $this->compressOn = true;
        self::assertSame([[
            'task_key'       => TaskKeys::of(CompressUpdateBackupsSystemTask::class),
            'trigger_source' => 'auto',
            'target_summary' => CompressUpdateBackupsLauncher::TARGET_SUMMARY,
        ]], $this->launches(), 'The run names its target, so the task card says what it works on before it starts.');
        self::assertSame('Every backup made before an update that is not compressed yet.', CompressUpdateBackupsLauncher::TARGET_SUMMARY);
    }

    /**
     * The launches the launcher asks of the task handler in one call, each delayed by the whole startup
     * wait, because bin/migrate.php queues the run before it starts the runner the wait counts from.
     *
     * @return list<array<mixed>>
     */
    private function launches(): array
    {
        $this->launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (): Result {
            self::fail('The launch after an update is deferred to the Background runner.');
        });
        $handler->method('launchDeferred')->willReturnCallback(static function (): Result {
            self::fail('The launch after an update waits the startup delay.');
        });
        $handler->method('launchDelayed')->willReturnCallback(
            function (array $launch, int $delaySeconds): Result {
                self::assertSame(SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $delaySeconds);
                $this->launched[] = $launch;

                return Result::successWithArray(['job_id' => 7]);
            },
        );
        $runnerStart = new RunnerStartupWait($this->createTemporaryDirectory('runner-start') . '/' . RunnerStartupWait::FILE_NAME, 'this-launch', static fn(): int => time(), new \Tests\Support\Clock\SettableMonotonicClock());
        $afterStartup = new AfterStartupLauncher($runnerStart, $handler, self::createStub(TaskQueueRepository::class));
        $launcher = new CompressUpdateBackupsLauncher($this->compression(), $this->config(), $afterStartup, new TaskRegistry(), new ResultHandler(self::createStub(LoggerInterface::class)));
        $queued = $launcher->queueAfterUpdate();
        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame($this->launched !== [], $queued->getValue());

        return $this->launched;
    }

    private function runTask(): SystemTaskOutcome
    {
        $this->emitted = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            if (str_starts_with($message, 'Compressing ')) {
                $this->emitted[] = [$percent, str_replace("\u{00A0}", ' ', $message)];
            }
        });
        $reporter->method('isCancelRequested')->willReturn(false);

        $result = $this->task()->execute(self::createStub(TaskExecutionContext::class), $reporter);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return new SystemTaskOutcome(str_replace("\u{00A0}", ' ', $outcome->message), $outcome->notable, $outcome->withErrors);
    }

    private function task(): CompressUpdateBackupsSystemTask
    {
        return new CompressUpdateBackupsSystemTask($this->compression(), $this->config(), new ByteFormatter(), new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private function compression(): PreUpdateBackupCompression
    {
        return new PreUpdateBackupCompression($this->config(), BackupRunLock::in($this->root . '/runtime'), self::createStub(LoggerInterface::class));
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($this->backups);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === 'backups.compress' ? $this->compressOn : self::fail('Read ' . $key));

        return $config;
    }

    /** A plain copy an update made at `$stamp`, of `$bytes` bytes that compress well but not to nothing. */
    private function copy(string $stamp, int $bytes): string
    {
        $path = $this->backups . '/pre_update_v0.2.0.1-beta_from_v326_' . $stamp . '.db';
        $line = '';
        for ($i = 0; strlen($line) < $bytes; $i++) {
            $line .= 'row ' . $i . ' of the library, ';
        }
        file_put_contents($path, substr($line, 0, $bytes));

        return $path;
    }

    /**
     * @param list<int> $values
     * @return list<int>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
