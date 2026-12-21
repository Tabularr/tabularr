<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\System;

use App\Backup\BackupRunLock;
use App\Backup\PreUpdateBackupCompression;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\CompressUpdateBackupsDuty;
use App\Tasks\System\CompressUpdateBackupsLauncher;
use App\Tasks\System\CompressUpdateBackupsSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\HoldsRunsForTheStartupWait;
use Tests\Support\Tasks\TaskKeys;

/**
 * The background runner looks once after a start of Tabularr for a backup from before an update
 * that is still uncompressed, and queues Compress Update Backups while one waits and Compress
 * Backups is on, so such a copy no longer waits for the next update or a person's Run Task. The
 * run waits for the end of the startup wait, as every run Tabularr starts by itself does.
 */
final class CompressUpdateBackupsDutyTest extends TestCase
{
    use HoldsRunsForTheStartupWait;

    private string $backups;
    private bool $compressOn = true;
    private int $unfinishedRuns = 0;

    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    protected function setUp(): void
    {
        $this->backups = $this->createTemporaryDirectory('compress-update-backups-duty');
        $this->sinceRunnerStart = 20;
    }

    public function testTheFirstPassAfterAStartQueuesTheTaskWhileACopyWaits(): void
    {
        $this->copy();
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame([[
            'task_key'       => TaskKeys::of(CompressUpdateBackupsSystemTask::class),
            'trigger_source' => 'auto',
            'target_summary' => CompressUpdateBackupsLauncher::TARGET_SUMMARY,
        ]], $this->launched);
        self::assertSame([SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 20], $this->startDelays, 'The run waits for the end of the startup wait.');

        self::assertTrue($duty->tick()->isNoOp());
        self::assertCount(1, $this->launched, 'The runner looks once after its start.');
    }

    public function testNothingIsQueuedWhileCompressBackupsIsOffOrNoCopyWaits(): void
    {
        self::assertTrue($this->duty()->tick()->isNoOp());
        self::assertSame([], $this->launched, 'No copy waits.');

        $this->copy();
        $this->compressOn = false;
        self::assertTrue($this->duty()->tick()->isNoOp());
        self::assertSame([], $this->launched, 'Compress Backups is off.');
    }

    public function testNothingIsQueuedBesideARunThatAnUpdateAlreadyQueued(): void
    {
        $this->copy();
        $this->unfinishedRuns = 1;

        self::assertTrue($this->duty()->tick()->isNoOp());

        self::assertSame([], $this->launched);
    }

    /**
     * A runner that a recycle starts after the startup wait has ended belongs to a launch whose
     * first runner already looked, so it does not queue the run again after a failed one.
     */
    public function testARunnerThatStartsAfterTheStartupWaitLooksNoMore(): void
    {
        $this->copy();
        $this->sinceRunnerStart = SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS + 3600;

        self::assertTrue($this->duty()->tick()->isNoOp());

        self::assertSame([], $this->launched);
    }

    private function duty(): CompressUpdateBackupsDuty
    {
        $handler = self::createStub(TaskHandler::class);
        $this->recordLaunchesOf($handler, function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithArray(['job_id' => 9]);
        });
        $afterStartup = $this->afterStartupLauncher($handler);
        $results = new ResultHandler(self::createStub(LoggerInterface::class));
        $compression = new PreUpdateBackupCompression($this->config(), BackupRunLock::in($this->backups . '/runtime'), self::createStub(LoggerInterface::class));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturnCallback(fn(string $key): Result => Result::successWithInt(
            $key === TaskKeys::of(CompressUpdateBackupsSystemTask::class) ? $this->unfinishedRuns : self::fail('Counted the runs of ' . $key),
        ));

        return new CompressUpdateBackupsDuty(
            new CompressUpdateBackupsLauncher($compression, $this->config(), $afterStartup, new TaskRegistry(), $results),
            $afterStartup,
            new TaskRegistry(),
            $jobs,
            $results,
        );
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn($this->backups);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === 'backups.compress' ? $this->compressOn : self::fail('Read ' . $key));

        return $config;
    }

    /** A plain copy an update made, which waits to be compressed. */
    private function copy(): void
    {
        file_put_contents($this->backups . '/pre_update_v0.2.0.1-beta_from_v326_20261214_185704.db', str_repeat('row of the library, ', 50));
    }
}
