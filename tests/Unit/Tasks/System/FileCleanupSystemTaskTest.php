<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\PathAnswerWait;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\IconCacheStore;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Housekeeping\DirectorySizeMeter;
use App\Tasks\Housekeeping\HlsSessionSweeper;
use App\Tasks\Housekeeping\RetiredArtifactRemover;
use App\Tasks\Housekeeping\RuntimeLogCapper;
use App\Tasks\Housekeeping\SessionFileSweeper;
use App\Tasks\Housekeeping\TempDirectorySweeper;
use App\Tasks\Housekeeping\TrashRetentionSweeper;
use App\Tasks\Housekeeping\TrashRootWait;
use App\Tasks\System\FileCleanupSystemTask;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\OnlinePresetsFactory;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * The closing sentence and the notable flag are this task's public contract: the first
 * is what the task monitor, the dashboard and the event history all show, the second is
 * what decides whether a scheduled sweep gets a row in that history at all.
 */
final class FileCleanupSystemTaskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
 * The directory meter reports how many directories it MEASURED, which is never zero
 * on a working install. Counting that as work made every idle sweep notable. The
 * exact noise the curated event history exists to remove.
 */
    public function testASweepThatRemovedNothingIsNotNotable(): void
    {
        $outcome = $this->runTask(removed: 0, directoriesMeasured: 8);

        self::assertFalse($outcome->notable());
        self::assertSame(NameMark::fromStars('*Clean Up Tabularr Data* found nothing to clean up.'), $outcome->terminalMessage());
    }

    /** A sweep that removed something says what it cleaned up, not that its steps ran. */
    public function testASweepThatRemovedSomethingNamesWhatItCleanedUp(): void
    {
        $outcome = $this->runTask(removed: 3, directoriesMeasured: 8);

        self::assertTrue($outcome->notable());
        self::assertSame(
            NameMark::fromStars('*Clean Up Tabularr Data* cleaned up oversized runtime logs, retired files, ')
            . 'expired session files, temporary files, finished streaming sessions, '
            . 'and expired items in the trash.',
            $outcome->terminalMessage(),
        );
    }

    /** One removal reads as a sentence, not as a one-item list. */
    public function testASingleRemovingStepReadsAsASentence(): void
    {
        $task = new FileCleanupSystemTask(
            $this->intStep(RuntimeLogCapper::class, 'run', 0),
            $this->intStep(RetiredArtifactRemover::class, 'run', 0),
            $this->intStep(SessionFileSweeper::class, 'run', 0),
            $this->artworkStore(),
            $this->iconStore(),
            $this->onlinePresets(),
            $this->intStep(TempDirectorySweeper::class, 'run', 12),
            $this->intStep(HlsSessionSweeper::class, 'run', 0),
            $this->intStep(TrashRetentionSweeper::class, 'run', 0),
            $this->intStep(DirectorySizeMeter::class, 'run', 8),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            trashRootWait: $this->trashRootWait(),
            trashVolumeRecorder: $this->volumeStep(),
        );

        $outcome = $task->execute($this->context(), $this->reporter())->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Clean Up Tabularr Data* cleaned up temporary files.'), $outcome->terminalMessage());
    }

    /** A step that fails still fails the whole task, and names itself. */
    public function testAFailingStepNamesItselfAndFailsTheTask(): void
    {
        $capper = self::createStub(RuntimeLogCapper::class);
        $capper->method('run')->willReturn(Result::fileSystemFailure('log dir unreadable.'));

        $meter = $this->createMock(DirectorySizeMeter::class);
        $meter->expects(self::once())->method('run')->willReturn(Result::successWithInt(8));

        $task = new FileCleanupSystemTask(
            $capper,
            $this->intStep(RetiredArtifactRemover::class, 'run', 0),
            $this->intStep(SessionFileSweeper::class, 'run', 0),
            $this->artworkStore(),
            $this->iconStore(),
            $this->onlinePresets(),
            $this->intStep(TempDirectorySweeper::class, 'run', 0),
            $this->intStep(HlsSessionSweeper::class, 'run', 0),
            $this->intStep(TrashRetentionSweeper::class, 'run', 0),
            $meter,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            trashRootWait: $this->trashRootWait(),
            trashVolumeRecorder: $this->volumeStep(),
        );

        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        $result = $task->execute($this->context(), $reporter);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Runtime logs', $result->getMessage());
        self::assertSame(['running', 8, 'Runtime logs failed: log dir unreadable.', null, 'error'], $events[1]);
        self::assertSame('File cleanup completed with failures: Runtime logs.', $result->getMessage());
        self::assertSame(['failed', 100, $result->getMessage(), null, 'error'], end($events));
    }

    /**
     * The sweep is wired to the task, and it takes what a read has stopped serving.
     *
     * Every other step is set to zero, so the closing sentence naming cached icons is
     * what proves the step ran rather than that the store was constructed. The two stale
     * files are backdated past the longer of the two TTLs, because a sweeper checked
     * inside its own age gate deletes nothing and passes.
     */
    public function testTheIconCacheIsSweptAndFreshEntriesSurvive(): void
    {
        $dataDir = $this->createTemporaryDirectory('iconsweep');
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($dataDir);
        $config->method('getDbDir')->willReturn($dataDir);
        $store = new IconCacheStore($config, self::createStub(LoggerInterface::class));

        $store->storeBody('iconify_mdi_fresh', '<svg/>', 'image/svg+xml');
        $store->storeBody('iconify_mdi_stale', '<svg/>', 'image/svg+xml');
        $store->storeMiss('iconify_mdi_absent');
        $store->storeMiss('iconify_mdi_forgotten');

        $iconDir = $dataDir . '/cache/icons';
        $past = time() - SettingsRegistry::ICON_PROXY_CACHE_TTL_SECONDS - 3600;
        touch($iconDir . '/iconify_mdi_stale.cache', $past);
        touch($iconDir . '/iconify_mdi_forgotten.miss', $past);
        clearstatcache();

        $outcome = $this->runTask(removed: 0, directoriesMeasured: 8, iconCacheStore: $store);

        self::assertSame(NameMark::fromStars('*Clean Up Tabularr Data* cleaned up cached icons.'), $outcome->terminalMessage());
        self::assertFileDoesNotExist($iconDir . '/iconify_mdi_stale.cache');
        self::assertFileDoesNotExist($iconDir . '/iconify_mdi_forgotten.miss');
        self::assertFileExists($iconDir . '/iconify_mdi_fresh.cache');
        self::assertFileExists($iconDir . '/iconify_mdi_absent.miss');
    }

    public function testAListOfOnlinePresetsThatMayNotBeReadIsDeleted(): void
    {
        $root = $this->createTemporaryDirectory('onlinesweep');
        mkdir($root . '/cache');
        file_put_contents($root . '/cache/online-presets.json', '{}');

        $outcome = $this->runTask(removed: 0, directoriesMeasured: 8, onlinePresets: $this->onlinePresets($root));

        self::assertSame(NameMark::fromStars('*Clean Up Tabularr Data* cleaned up kept lists of online presets.'), $outcome->terminalMessage());
        self::assertFileDoesNotExist($root . '/cache/online-presets.json');
    }

    /** Every removing step reports `$removed`; the meter reports what it measured. */
    private function runTask(int $removed, int $directoriesMeasured, ?IconCacheStore $iconCacheStore = null, ?OnlinePresets $onlinePresets = null): SystemTaskOutcome
    {
        $task = new FileCleanupSystemTask(
            $this->intStep(RuntimeLogCapper::class, 'run', $removed),
            $this->intStep(RetiredArtifactRemover::class, 'run', $removed),
            $this->intStep(SessionFileSweeper::class, 'run', $removed),
            $this->artworkStore(),
            $iconCacheStore ?? $this->iconStore(),
            $onlinePresets ?? $this->onlinePresets(),
            $this->intStep(TempDirectorySweeper::class, 'run', $removed),
            $this->intStep(HlsSessionSweeper::class, 'run', $removed),
            $this->intStep(TrashRetentionSweeper::class, 'run', $removed),
            $this->intStep(DirectorySizeMeter::class, 'run', $directoriesMeasured),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            trashRootWait: $this->trashRootWait(),
            trashVolumeRecorder: $this->volumeStep(),
        );

        $outcome = $task->execute($this->context(), $this->reporter())->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);

        return $outcome;
    }

    /** The trash volume step, which recorded nothing and left nothing waiting. */
    private function volumeStep(): \App\Library\Cleanup\TrashVolumeRecorder
    {
        $mock = self::createStub(\App\Library\Cleanup\TrashVolumeRecorder::class);
        $mock->method('run')->willReturn(Result::successWithArray(['recorded' => 0, 'waiting' => 0], 'Trash copy volumes recorded.'));

        return $mock;
    }

    /**
 * A step whose one method reports `$count` removed.
 *
 * @template T of object
 * @param class-string<T> $class
 * @return T&Stub
 */
    private function intStep(string $class, string $method, int $count): object
    {
        $mock = self::createStub($class);
        $mock->method($method)->willReturn(Result::successWithInt($count, 'Removed ' . $count . '.'));

        return $mock;
    }

    /**
 * The real store, final by design, pointed at a directory that does not exist. So
 * it sweeps nothing and this test stays about the steps whose counts it can set.
 */
    private function artworkStore(): ArtworkCacheStore
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn(sys_get_temp_dir() . '/no-such-artwork-cache');

        return new ArtworkCacheStore($config, self::createStub(LoggerInterface::class));
    }

    /** Online Presets, off, in a data root that does not exist. */
    private function onlinePresets(string $root = ''): OnlinePresets
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($root === '' ? sys_get_temp_dir() . '/no-such-online-presets' : $root);
        $config->method('getDbDir')->willReturn('');

        return OnlinePresetsFactory::of(self::createStub(HttpClient::class), $config);
    }

    /** The real store, final by design, pointed at a directory that does not exist. */
    private function iconStore(): IconCacheStore
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn(sys_get_temp_dir() . '/no-such-icon-cache');
        $config->method('getDbDir')->willReturn('');

        return new IconCacheStore($config, self::createStub(LoggerInterface::class));
    }

    /**
     * The trash folder on a share that does not answer for two of the probe's patience periods
     * holds the trash steps, and the wait goes on the run's line before the retention step.
     */
    public function testTheTrashStepsWaitForTheTrashFolderAndSaySo(): void
    {
        $order = [];
        $sweeper = self::createStub(TrashRetentionSweeper::class);
        $sweeper->method('run')->willReturnCallback(function () use (&$order): Result {
            $order[] = 'sweep';

            return Result::successWithInt(0);
        });
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message) use (&$order): void {
            if (str_starts_with($message, 'Waiting for')) {
                $order[] = $message;
            }
        });
        $task = new FileCleanupSystemTask(
            $this->intStep(RuntimeLogCapper::class, 'run', 0),
            $this->intStep(RetiredArtifactRemover::class, 'run', 0),
            $this->intStep(SessionFileSweeper::class, 'run', 0),
            $this->artworkStore(),
            $this->iconStore(),
            $this->onlinePresets(),
            $this->intStep(TempDirectorySweeper::class, 'run', 0),
            $this->intStep(HlsSessionSweeper::class, 'run', 0),
            $sweeper,
            $this->intStep(DirectorySizeMeter::class, 'run', 8),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            trashRootWait: $this->trashRootWait('//nas/media/Trash', 2),
            trashVolumeRecorder: $this->volumeStep(),
        );

        self::assertTrue($task->execute($this->context(), $reporter)->isSuccess());
        self::assertSame([
            'Waiting for //nas/media/Trash to answer, silent for 3 seconds.',
            'Waiting for //nas/media/Trash to answer, silent for 6 seconds.',
            'sweep',
        ], $order);
    }

    /** The wait for the folders a trash lives in, here a configured one held for `$silences`. */
    private function trashRootWait(string $trashDir = '', int $silences = 0): TrashRootWait
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($trashDir);

        return new TrashRootWait(
            new PathAnswerWait(new HeldPathAnswerProbe($trashDir === '' ? [] : [$trashDir => $silences]), self::createStub(LoggerInterface::class)),
            TrashLocationsFactory::forConfig($config),
        );
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(7, TaskKeys::of(FileCleanupSystemTask::class), [], [], null);
    }

    private function reporter(): TaskProgressReporter&Stub
    {
        return self::createStub(TaskProgressReporter::class);
    }
}
