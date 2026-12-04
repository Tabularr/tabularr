<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Web\Services\ChangedFolderScan;
use App\Web\Services\ChangedFolderScanLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedSettingsConfig;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What {@see ChangedFolderScan} reads before it queues, what it asks the disk, and the lock it
 * queues under. `DiskCheckAutoScanTest` holds which folders it queues over a real jobs table.
 */
final class ChangedFolderScanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $lockPath;
    private InProcessDiskQuestions $disk;
    private SpyLogger $logger;

    /** @var Result<list<string>> */
    private Result $unfinished;

    /** @var list<Result<array<string, int>>> What each read of the ended scans answers, the last one kept. */
    private array $ended;

    /** @var Result<mixed> */
    private Result $launch;

    /** @var list<mixed> The target paths of each launch. */
    private array $launched = [];

    /** @var list<string> Whether the lock was held at each step. */
    private array $steps = [];

    protected function setUp(): void
    {
        $this->lockPath = $this->createTemporaryDirectory('changed-folder-scan') . '/runtime/' . ChangedFolderScanLock::FILE_NAME;
        $this->disk = new InProcessDiskQuestions();
        $this->logger = new SpyLogger();
        $this->unfinished = Result::successWithArray([]);
        $this->ended = [Result::successWithArray([])];
        $this->launch = Result::success();
    }

    /** Whether another holder has the lock now. */
    private function lockIsHeld(): bool
    {
        $handle = is_file($this->lockPath) ? fopen($this->lockPath, 'c') : false;
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return !$free;
    }

    private function step(string $name): void
    {
        $this->steps[] = $name . ($this->lockIsHeld() ? ' held' : ' free');
    }

    private function scan(bool $checkFile = true, bool $autoScan = true): ChangedFolderScan
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('unfinishedTargetPaths')->willReturnCallback(function (string $taskKey, string $trigger): Result {
            self::assertSame([(new TaskRegistry())->scanKeyFor('scan-and-update'), ChangedFolderScan::TRIGGER_SOURCE], [$taskKey, $trigger]);
            $this->step('unfinished');

            return $this->unfinished;
        });
        $queue->method('endedTargetStarts')->willReturnCallback(function (string $taskKey, string $trigger, int $within, int $failedWithin): Result {
            self::assertSame([ChangedFolderScan::TRIGGER_SOURCE, SettingsRegistry::AUTO_SCAN_REPEAT_SECONDS, SettingsRegistry::AUTO_SCAN_FAILED_RETRY_SECONDS], [$trigger, $within, $failedWithin]);
            $this->step('ended');

            return count($this->ended) > 1 ? array_shift($this->ended) : $this->ended[0];
        });
        $handler = $this->createStub(TaskHandler::class);
        $handler->method('launchDeferred')->willReturnCallback(function (array $input): Result {
            $this->step('launch');
            self::assertSame(['scan-and-update', ChangedFolderScan::TRIGGER_SOURCE], [$input['scan_gates'], $input['trigger_source']]);
            $this->launched[] = $input['target_paths'];

            return $this->launch;
        });
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray(['//nas/media']));

        return new ChangedFolderScan(
            new FixedSettingsConfig(['ui.check_file' => $checkFile, 'ui.check_file_auto_scan' => $autoScan]),
            $queue,
            new TaskRegistry(),
            $handler,
            $libraries,
            new UnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), $this->disk, new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file')),
            new ChangedFolderScanLock($this->lockPath),
            new ResultHandler($this->logger),
            $this->logger,
        );
    }

    /** Two checks at once cannot both find a folder unqueued, because the read and the launch are one hold. */
    public function testTheJobsAreReadAgainAndTheScanLaunchedUnderTheLock(): void
    {
        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);

        self::assertSame(['ended free', 'unfinished held', 'ended held', 'launch held'], $this->steps);
        self::assertSame([['//nas/media/Show']], $this->launched);
        self::assertFalse($this->lockIsHeld(), 'The lock outlived the launch.');
    }

    /** A scan another check queued while this one waited for the lock covers the folder. */
    public function testAFolderAnotherCheckQueuedIsLeftOut(): void
    {
        $this->unfinished = Result::successWithArray(['//nas/media/Show']);

        $this->scan()->queue(['//nas/media/Show/1.mkv' => null, '//nas/media/Other/1.mkv' => null]);

        self::assertSame([['//nas/media/Other']], $this->launched);
    }

    /** A scan that ended while this check waited for the lock started after its answer, so it covers the folder. */
    public function testAFolderAScanEndedForWhileWaitingIsLeftOut(): void
    {
        $this->ended = [Result::successWithArray([]), Result::successWithArray(['//nas/media/Show' => time()])];

        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);

        self::assertSame([], $this->launched);
    }

    /** Every file of a folder queues it once, and a row with no path queues nothing. */
    public function testAFolderIsQueuedOnceForAllItsFiles(): void
    {
        $this->scan()->queue(['//nas/media/Show/1.mkv' => null, '//nas/media/Show/2.mkv' => 5, '-' => null, '' => null, 'loose.mkv' => null]);

        self::assertSame([['//nas/media/Show']], $this->launched);
    }

    /** With no ended scan to compare with, the disk is asked nothing. */
    public function testAFolderNoScanEndedForAsksTheDiskNothing(): void
    {
        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);

        self::assertSame([], $this->disk->asked);
    }

    /**
     * The disk's answers about the folder and the folders above it, and whether the folder is
     * queued past a scan that started at second 1,000.
     *
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function folderAnswers(): iterable
    {
        $dir = static fn(int $mtime): array => ['type' => 'dir', 'size' => 0, 'mtime' => $mtime];
        yield 'an older folder' => [['//nas/media/Show' => $dir(999), '//nas/media' => $dir(2000)], false];
        yield 'a folder changed in the second the scan started' => [['//nas/media/Show' => $dir(1000), '//nas/media' => $dir(2000)], true];
        yield 'a folder gone, under one that changed' => [['//nas/media/Show' => false, '//nas/media' => $dir(2000)], true];
        yield 'a folder gone, under one that did not' => [['//nas/media/Show' => false, '//nas/media' => $dir(500)], false];
        yield 'a folder and its library path gone' => [['//nas/media/Show' => false, '//nas/media' => false], false];
        yield 'a folder dated in the future' => [['//nas/media/Show' => $dir(PHP_INT_MAX), '//nas/media' => $dir(2000)], false];
        yield 'no answer' => [['//nas/media/Show' => null, '//nas/media' => $dir(2000)], false];
    }

    /** @param array<string, mixed> $answers */
    #[DataProvider('folderAnswers')]
    public function testAFolderTimeFreesAFolderAScanEndedFor(array $answers, bool $queued): void
    {
        $this->ended = [Result::successWithArray(['//nas/media/Show' => 1000])];
        $this->disk->answers = $answers;

        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);

        self::assertSame($queued ? [['//nas/media/Show']] : [], $this->launched);
        self::assertSame([SettingsRegistry::MEDIA_TABLE_CHECK_PATIENCE_SECONDS], $this->disk->patiences);
    }

    /** A share that does not answer about the folder leaves the file's own time to decide. */
    public function testAFileTimeDecidesWhenTheShareIsSilent(): void
    {
        $this->ended = [Result::successWithArray(['//nas/media/Show' => 1000, '//nas/media/Old' => 1000])];
        $this->disk->hold('//nas/media');

        $this->scan()->queue(['//nas/media/Show/1.mkv' => 1001, '//nas/media/Old/1.mkv' => 999]);

        self::assertSame([['//nas/media/Show']], $this->launched);
    }

    /** A folder outside every library is never asked about. */
    public function testAFolderOutsideEveryLibraryIsNeverAsked(): void
    {
        $this->ended = [Result::successWithArray(['//other/media/Show' => 1000])];

        $this->scan()->queue(['//other/media/Show/1.mkv' => null]);

        self::assertSame([], $this->disk->asked);
        self::assertSame([], $this->launched);
    }

    /** Jobs that cannot be read queue nothing, because a folder they cover would queue again and again. */
    public function testJobsThatCannotBeReadQueueNothing(): void
    {
        $this->ended = [Result::databaseFailure('locked')];
        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);
        $this->ended = [Result::successWithArray([]), Result::databaseFailure('locked')];
        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);
        $this->ended = [Result::successWithArray([])];
        $this->unfinished = Result::databaseFailure('locked');
        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);

        self::assertSame([], $this->launched);
    }

    /** A refused launch is not reported as a queued scan. */
    public function testARefusedLaunchIsNotLoggedAsQueued(): void
    {
        $this->launch = Result::invalidArgumentFailure('refused');

        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);

        self::assertCount(1, $this->launched);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Verbose));
    }

    /** Either setting off reads no job and queues nothing. */
    public function testEitherSettingOffQueuesNothing(): void
    {
        $this->scan(checkFile: false)->queue(['//nas/media/Show/1.mkv' => null]);
        $this->scan(autoScan: false)->queue(['//nas/media/Show/1.mkv' => null]);
        $this->scan()->queue([]);

        self::assertSame([], $this->steps);
    }

    /** A lock file that cannot be opened never keeps a folder from its scan. */
    public function testALockThatCannotBeOpenedStillQueues(): void
    {
        mkdir($this->lockPath, 0o777, true);

        $this->scan()->queue(['//nas/media/Show/1.mkv' => null]);

        self::assertSame([['//nas/media/Show']], $this->launched);
    }
}
