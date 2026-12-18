<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarMove;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Contracts\Task;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The batch writes down each move of a task that takes {@see RecordsMovesForUndoInterface}, as the
 * rename tasks write their own, so the run's Undo puts each file back, and writes nothing for a task
 * that does not take it or for a dry run.
 */
final class AbstractBatchProcessorRecordsMovesTest extends TestCase
{
    /** @var list<array{string, string, array<array-key, mixed>}> The group, the list, and the item of each append. */
    private array $appended = [];

    public function testAMoveAndTheSidecarsThatFollowedItAreWrittenDown(): void
    {
        $this->runWith(RecordingFixtureTask::class, '/tv/Show/Show S01E06.mkv', (new ProcessOutcomeBuilder())->markChanged()->withOutputs([
            new OutputFile('/tv/Show/Season 01/Show S01E06.mkv', OutputKind::Move),
            ...OutputFile::movedSidecars([new SidecarMove('/tv/Show/Show S01E06.en.srt', '/tv/Show/Season 01/Show S01E06.en.srt')]),
        ])->report(FileReport::summary('Moved into Season 01'))->build());

        self::assertSame([
            [RenameMoveList::GROUP_KEY, RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]],
            [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/tv/Show/Show S01E06.mkv', 'new_path' => '/tv/Show/Season 01/Show S01E06.mkv']],
            [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/tv/Show/Show S01E06.en.srt', 'new_path' => '/tv/Show/Season 01/Show S01E06.en.srt', RenameMoveList::SIDECAR_OF_KEY => '/tv/Show/Season 01/Show S01E06.mkv']],
        ], $this->appended);
    }

    /** A sidecar renamed beside a video that kept its name has no move of a video to follow, so it is written down as a move of its own. */
    public function testASidecarRenamedBesideAVideoThatStayedIsWrittenDownOnItsOwn(): void
    {
        $this->runWith(RecordingFixtureTask::class, '/tv/Show/Show S01E06.mkv', (new ProcessOutcomeBuilder())->markChanged()
            ->withOutputs(OutputFile::movedSidecars([new SidecarMove('/tv/Show/Show S01E06.en’.srt', '/tv/Show/Show S01E06.en.srt')]))
            ->report(FileReport::summary('Replaced special characters in the name of 1 sidecar'))->build());

        self::assertSame([[RenameMoveList::GROUP_KEY, RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]], [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/tv/Show/Show S01E06.en’.srt', 'new_path' => '/tv/Show/Show S01E06.en.srt']]], $this->appended);
    }

    /** A file a rename registers anew, as a subtitle the library did not hold, is written down as it moved. */
    public function testAFileRegisteredUnderItsNewNameIsWrittenDownWhenItLeftItsOldName(): void
    {
        $this->runWith(RecordingFixtureTask::class, '/gone/Show S01E06.srt', (new ProcessOutcomeBuilder())->markChanged()
            ->withOutput(new OutputFile('/gone/Show S01E06.en.srt', OutputKind::AddIndependent))
            ->report(FileReport::summary('Renamed to Show S01E06.en.srt'))->build());

        self::assertSame([[RenameMoveList::GROUP_KEY, RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]], [RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, ['old_path' => '/gone/Show S01E06.srt', 'new_path' => '/gone/Show S01E06.en.srt']]], $this->appended);
    }

    public function testATaskWithoutTheContractAndADryRunWriteNothing(): void
    {
        $outcome = (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile('/tv/Show/Season 01/a.mkv', OutputKind::Move))->report(FileReport::summary('Moved'))->build();

        $this->runWith(PlainMovingFixtureTask::class, '/tv/Show/a.mkv', $outcome);
        $this->runWith(RecordingFixtureTask::class, '/tv/Show/a.mkv', (new ProcessOutcomeBuilder())->markWouldChange()->withOutput(new OutputFile('/tv/Show/Season 01/a.mkv', OutputKind::Move))->report(FileReport::summary('Would move'))->build());

        self::assertSame([], $this->appended);
    }

    /** @param class-string<RecordingFixtureTask|PlainMovingFixtureTask> $class */
    private function runWith(string $class, string $path, ProcessOutcome $outcome): void
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(self::createStub(RunOptions::class));
        $task = new $class($config, $logger, new ResultHandler($logger));
        $task->result = Result::successWithObject($outcome);
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('appendToGroupList')->willReturnCallback(/** @param array<string, mixed> $item */ function (int $jobId, string $group, string $list, array $item): Result {
            $this->appended[] = [$group, $list, $item];

            return Result::success();
        });
        $recorder = new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7);

        $taskRunFile = self::createStub(TaskRunFile::class);
        $taskRunFile->method('getRealPath')->willReturn($path);
        $outcomes = [];
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn([$taskRunFile]);
        $batch->method('shouldContinueBatch')->willReturn(true);
        $batch->method('getResultRecorder')->willReturn($recorder);
        $batch->method('setOutcome')->willReturnCallback(
            static function (TaskRunFile $item, ProcessOutcome $outcome) use (&$outcomes): void {
                $outcomes[spl_object_id($item)] = $outcome;
            },
        );
        $batch->method('getOutcome')->willReturnCallback(
            static fn(TaskRunFile $item): ?ProcessOutcome => $outcomes[spl_object_id($item)] ?? null,
        );
        $task->processBatch($batch);
    }
}

#[Task(key: 'fixture-records-moves', label: 'Recording Moves', writesFiles: false, mutatesFiles: false)]
final class RecordingFixtureTask extends AbstractBatchProcessor implements RecordsMovesForUndoInterface
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result ?? Result::noOp();
    }
}

#[Task(key: 'fixture-plain-moves', label: 'Plain Moves', writesFiles: false, mutatesFiles: false)]
final class PlainMovingFixtureTask extends AbstractBatchProcessor
{
    /** @var Result<ProcessOutcome>|null */
    public ?Result $result = null;

    public function processItem(TaskRunFile $taskRunFile): Result
    {
        return $this->result ?? Result::noOp();
    }
}
