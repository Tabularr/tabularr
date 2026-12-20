<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\SilentShareBudget;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\System\ReadDetailedMediaInfoSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Tasks\TaskKeys;

/**
 * Read Detailed MediaInfo hands the files a fast read wrote to the read pool in the order the
 * repository lists them, ends when a library scan becomes active, and reads the files a
 * person chose whatever else runs. The service stands in for the pool and reads the files it
 * is handed one after another, asking about the stop before each, as the pool's hold does.
 */
final class ReadDetailedMediaInfoSystemTaskTest extends TestCase
{
    /** @var list<int> The files read, in the order they were read. */
    private array $read = [];

    /** @var list<array{list<string>, bool}> Each listing asked of the repository. */
    private array $listings = [];

    /** @var list<string> Each progress line the run emitted. */
    private array $lines = [];

    /** @var list<int> How many files each batch handed to the service held. */
    private array $batches = [];

    /** @var list<array{string, float}> The shares the run recorded as silent, with their silence. */
    private array $recorded = [];

    private FixedBackgroundRoom $memory;

    protected function setUp(): void
    {
        $this->memory = new FixedBackgroundRoom();
        parent::setUp();
    }

    public function testTheBackgroundReadTakesEveryFileInTheOrderListed(): void
    {
        $result = $this->task([31, 12, 27], scanActiveAfter: null)->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([31, 12, 27], $this->read);
        self::assertSame([[[], false]], $this->listings);
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);
        self::assertSame([3, 3, 0], [$summary->total, $summary->changed, $summary->failed]);
        self::assertSame('3 files read.', $result->getMessage());
    }

    public function testTheBackgroundReadEndsWhenALibraryScanBecomesActive(): void
    {
        $result = $this->task([31, 12, 27], scanActiveAfter: 1)->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([31], $this->read);
        self::assertSame('Paused for a library scan. The next run goes on after the scan. 1 file read.', $result->getMessage());
        $paused = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $paused);
        self::assertSame($result->getMessage(), $paused->terminalMessage(), 'The last line of the run on the Tasks page is the sentence of the task, which says the run paused and how far it got.');
    }

    /** On a server whose memory holds one run, a run ends between two files for another task and keeps what it read. */
    public function testTheBackgroundReadEndsForAnotherTaskThatNeedsTheMemory(): void
    {
        $this->memory->endsAfter = 2;
        $result = $this->task([31, 12, 27], scanActiveAfter: null)->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([31], $this->read);
        self::assertSame('Paused to leave memory for another task. The next run goes on by itself once there is room. 1 file read.', $result->getMessage());
    }

    public function testARunOnChosenFilesReadsThemWhileAScanRunsAndTriesAFailedFileAgain(): void
    {
        $result = $this->task([31, 12], scanActiveAfter: 0)->execute($this->context(['/media/Films/A (2020)']), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([31, 12], $this->read);
        self::assertSame([[['/media/Films/A (2020)'], true]], $this->listings);
    }

    public function testAFailedReadIsCountedAndTheRunGoesOn(): void
    {
        $result = $this->task([31, 12, 27], scanActiveAfter: null, failing: [12])->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([31, 12, 27], $this->read);
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);
        self::assertSame([3, 2, 1], [$summary->total, $summary->changed, $summary->failed]);
        self::assertSame('completed_with_errors', $summary->terminalStatus());
    }

    /**
     * A file renamed, moved, or deleted while it waited stays in the library until a scan finds
     * that, and no inotify event tells Tabularr of it on a network share. The run leaves it as it
     * is rather than fail it, so the schedule's runs until that scan end clean.
     */
    public function testAFileNoLongerOnDiskIsLeftAsItIsRatherThanFailed(): void
    {
        $result = $this->task([31, 12, 27], scanActiveAfter: null, gone: [12])->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([31, 12, 27], $this->read);
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);
        self::assertSame([3, 2, 0], [$summary->total, $summary->changed, $summary->failed]);
        self::assertSame('completed', $summary->terminalStatus());
        self::assertSame('The other was left as it was. 2 of 3 files read.', $result->getMessage());
    }

    /**
     * A share that stops answering costs the run the scan's silent-share budget once, and not a
     * wait for each of its files. The share is given up, its other files are left for the next
     * run without a read, a file elsewhere is still read, and the run's last line names the
     * share.
     */
    public function testAShareThatStopsAnsweringIsGivenUpAndNamed(): void
    {
        $result = $this->task([31, 12, 27, 40], scanActiveAfter: null, silentAt: 12, paths: [40 => '/media/Shows/40.mkv'])
            ->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([31, 12, 40], $this->read, 'File 27 is under the share that stopped answering, and file 40 is not.');
        $summary = $result->getValue();
        self::assertInstanceOf(TaskRunSummary::class, $summary);
        self::assertSame([4, 2, 0, 'completed'], [$summary->total, $summary->changed, $summary->failed, $summary->terminalStatus()]);
        self::assertSame(
            'The others were left as they were. '
            . '/media/Films stopped answering for 2 minutes, so what is under it waits for the next run. 2 of 4 files read.',
            $result->getMessage(),
        );
        self::assertSame([['/media/Films', SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS]], $this->recorded, 'The share it gave up is recorded as silent for every process.');
    }

    /** A run whose shares all answer records no share as silent. */
    public function testARunWhoseSharesAnswerRecordsNothing(): void
    {
        $result = $this->task([31, 12], scanActiveAfter: null)->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->recorded);
    }

    /**
     * The run hands the service the files a batch at a time, and every progress line says how
     * many reads run at once, as the Tasks page shows it.
     */
    public function testTheFilesGoToThePoolInBatchesAndEachLineSaysHowManyReadsRunAtOnce(): void
    {
        $ids = range(1, SettingsRegistry::READ_DETAILED_MEDIAINFO_ROW_BATCH + 5);
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(function (string $status, int $percent, string $message): void {
            $this->lines[] = $message;
        });

        $result = $this->task($ids, scanActiveAfter: null)->execute($this->context([]), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($ids, $this->read);
        self::assertSame([SettingsRegistry::READ_DETAILED_MEDIAINFO_ROW_BATCH, 5], $this->batches);
        self::assertContains(NameMark::fromStars('Reading the *Detailed MediaInfo*, measuring with 2 reads at once.'), $this->lines);
    }

    /** MediaInfo that cannot be started fails the run, which says so, rather than every file. */
    public function testMediaInfoThatCannotStartFailsTheRun(): void
    {
        $result = $this->task([31, 12], scanActiveAfter: null, poolFails: true)->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('MediaInfo could not be started', $result->getMessage());
    }

    public function testNothingWaitingReadsNothing(): void
    {
        $result = $this->task([], scanActiveAfter: null)->execute($this->context([]), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(NameMark::fromStars('No file waits for its *Detailed MediaInfo*.'), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(\App\Tasks\Execution\Models\TaskOutcome::class, $outcome);
        // The Tasks page row shows the run's own line, not the engine's line for a search that found nothing.
        self::assertSame(NameMark::fromStars('No file waits for its *Detailed MediaInfo*.'), $outcome->terminalMessage());
        self::assertSame([], $this->read);
    }

    public function testAStopBetweenTwoFilesEndsTheRun(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturnCallback(fn(): bool => count($this->read) >= 2);

        $result = $this->task([31, 12, 27], scanActiveAfter: null)->execute($this->context([]), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isNoOp());
        self::assertSame([31, 12], $this->read);
    }

    /**
     * @param list<int> $ids The fast-read files, in the order the repository lists them.
     * @param int|null $scanActiveAfter A library scan is active once this many files are read, or never when null.
     * @param list<int> $failing The files whose detailed read fails.
     * @param list<int> $gone The files no longer on disk.
     * @param int|null $silentAt The file whose read meets its share silent for the whole budget.
     * @param array<int, string> $paths The paths of files outside /media/Films.
     * @param bool $poolFails Whether MediaInfo cannot be started.
     */
    private function task(array $ids, ?int $scanActiveAfter, array $failing = [], array $gone = [], ?int $silentAt = null, array $paths = [], bool $poolFails = false): ReadDetailedMediaInfoSystemTask
    {
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('fastReadMediaFileIds')->willReturnCallback(function (array $scopes, bool $withUnreadable) use ($ids): Result {
            $this->listings[] = [array_values(array_map(Cast::toString(...), $scopes)), $withUnreadable];

            return Result::successWithArray($ids);
        });
        $repository->method('getLiveMediaFilesByIds')->willReturnCallback(
            static fn(array $batch): array => array_map(static fn(mixed $id): array => ['id' => $id, 'file_path' => $paths[Cast::toInt($id)] ?? '/media/Films/' . Cast::toString($id) . '.mkv', 'file_size' => 1, 'file_mtime' => 1], $batch),
        );
        $service = self::createStub(MediaInfoService::class);
        $readOne = function (int $id, string $path, SilentShareBudget $shares) use ($failing, $gone, $silentAt): Result {
            $this->read[] = $id;
            if ($id === $silentAt) {
                $shares->spend($shares->shareOf($path), SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS);
                $shares->giveUp($shares->shareOf($path));

                return Result::commandFailure('MediaInfo could not read the Detailed MediaInfo of ' . $path . '. Its folder did not answer, so it is read again later.');
            }
            if (in_array($id, $gone, true)) {
                return Result::fileNotFoundFailure('File does not exist: /media/Films/' . $id . '.mkv');
            }

            return in_array($id, $failing, true) ? Result::invalidMetadataFailure('MediaInfo answered nothing.') : Result::successWithBool(true);
        };
        $service->method('readDetailedFiles')->willReturnCallback(function (\Closure $nextFiles, int $total, SilentShareBudget $shares, \Closure $onRead, \Closure $stopRequested) use ($readOne, $poolFails): Result {
            if ($poolFails) {
                return Result::commandFailure('MediaInfo could not be started, so no Detailed MediaInfo was read.');
            }
            while (!$this->stops($stopRequested)) {
                /** @var array<int, string> $files */
                $files = $nextFiles();
                if ($files === []) {
                    break;
                }
                $this->batches[] = count($files);
                foreach ($files as $id => $path) {
                    if ($this->stops($stopRequested)) {
                        return Result::success();
                    }
                    $onRead($id, $path, $shares->holds($path)
                        ? Result::fileSystemFailure('Its share stopped answering earlier in this run.')
                        : $readOne($id, $path, $shares));
                }
            }

            return Result::success();
        });
        $service->method('detailedReadsNote')->willReturn('measuring with 2 reads at once');
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(fn(): Result => Result::successWithBool($scanActiveAfter !== null && count($this->read) >= $scanActiveAfter));
        $logger = self::createStub(LoggerInterface::class);
        $guard = self::createStub(UnreachableRootGuard::class);
        $guard->method('recordSilentShare')->willReturnCallback(function (string $path, float $seconds): void {
            $this->recorded[] = [$path, $seconds];
        });
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishRowMutation')->willReturn(Result::success());

        return new ReadDetailedMediaInfoSystemTask(
            $repository,
            $service,
            $scans,
            $this->memory,
            new RowUpdatePublisherFactory(new SettableMonotonicClock(), $mercure, $logger, new ResultHandler($logger)),
            new ResultHandler($logger),
            $guard,
        );
    }

    /** Whether the run's stop answers true, asked as the pool's hold asks it, anew each time. */
    private function stops(\Closure $stopRequested): bool
    {
        return $stopRequested() === true;
    }

    /** @param list<string> $targets */
    private function context(array $targets): TaskExecutionContext
    {
        return new TaskExecutionContext(7, TaskKeys::of(ReadDetailedMediaInfoSystemTask::class), ['target_paths' => $targets], $targets, null);
    }
}
