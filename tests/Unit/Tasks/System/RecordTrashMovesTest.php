<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Files\FileStamp;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\OwedTrashRecord;
use App\Library\Files\OwedTrashRecords;
use App\Library\Files\OwedTrashRecordSettler;
use App\Library\Files\OwedTrashSettlement;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\System\OwedTrashMovesOfFileRecorder;
use App\Tasks\System\OwedTrashRecordDuty;
use App\Tasks\System\OwedTrashRecordOwners;
use App\Tasks\System\RecordTrashMovesSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Tasks\TaskKeys;

/**
 * An owed trash record is settled once its owner ended, the background runner queues the task
 * that settles it, and the task says what each ended run left (S3, goal 2).
 */
final class RecordTrashMovesTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    /** @return iterable<string, array{0: OwedTrashRecord, 1: bool, 2: bool}> */
    public static function ownerCases(): iterable
    {
        yield 'a running run whose worker lives' => [self::record(jobId: 5, status: 'running'), true, false];
        yield 'a run that was stopped while its worker drains another' => [self::record(jobId: 5, status: 'canceled'), true, true];
        yield 'a run that failed at its time limit' => [self::record(jobId: 5, status: 'failed'), true, true];
        yield 'a run whose worker was killed' => [self::record(jobId: 5, status: 'running'), false, true];
        yield 'a run that no longer exists' => [self::record(jobId: 5, status: null), true, true];
        yield 'a process id another program took' => [self::record(jobId: 5, status: 'running', start: 'linux:other'), true, true];
        yield 'a web request a minute ago' => [self::record(createdAt: gmdate('Y-m-d H:i:s', self::NOW - 60)), true, false];
        yield 'a web request two hours ago' => [self::record(createdAt: gmdate('Y-m-d H:i:s', self::NOW - 7200)), true, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ownerCases')]
    public function testARecordIsOverOnceItsOwnerEnded(OwedTrashRecord $record, bool $alive, bool $over): void
    {
        $owners = new OwedTrashRecordOwners(static fn(int $pid): bool => $alive, static fn(int $pid): string => 'linux:mine');

        self::assertSame($over, $owners->isOver($record, self::NOW));
    }

    public function testTheDutyQueuesTheTaskOnlyForARecordWhoseOwnerEnded(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')
            ->with(['task_key' => TaskKeys::of(RecordTrashMovesSystemTask::class), 'trigger_source' => 'auto'])
            ->willReturn(Result::successWithArray(['job_id' => 9]));

        self::assertTrue($this->duty([self::record(jobId: 5, status: 'running')], self::createStub(TaskHandler::class), 0)->tick()->isNoOp());
        self::assertTrue($this->duty([self::record(jobId: 5, status: 'canceled')], self::createStub(TaskHandler::class), 1)->tick()->isNoOp());
        $duty = $this->duty([self::record(1, jobId: 5, status: 'running'), self::record(2, jobId: 6, status: 'canceled')], $handler, 0);
        self::assertSame('owed-trash-records', $duty->name());
        self::assertFalse($duty->tick()->isNoOp());
        self::assertSame(15, $duty->secondsUntilNextTick());
    }

    public function testTheTaskSaysWhatEachEndedRunLeftAndLeavesARunningOne(): void
    {
        $records = [
            self::record(1, jobId: 5, status: 'canceled', task: 'cb0081ea'),
            self::record(2, jobId: 5, status: 'canceled', task: 'cb0081ea'),
            self::record(3, jobId: 6, status: 'canceled', task: 'b03d51b3', held: '/tv/Show (2020)'),
            self::record(4, jobId: 6, status: 'canceled', task: 'b03d51b3', held: '/tv/Show (2020)'),
            self::record(5, jobId: 7, status: 'running', task: 'cb0081ea'),
        ];
        $settled = [];
        $settler = self::createStub(OwedTrashRecordSettler::class);
        $settler->method('settle')->willReturnCallback(static function (OwedTrashRecord $record) use (&$settled): Result {
            $settled[] = $record->id;

            return Result::successWithObject($record->heldTitlePath !== null ? OwedTrashSettlement::PutBack : OwedTrashSettlement::RecordedFile);
        });
        $task = new RecordTrashMovesSystemTask(
            $this->records($records),
            new OwedTrashRecordOwners(static fn(int $pid): bool => true, static fn(int $pid): string => 'linux:mine'),
            $settler,
            new TaskRegistry(),
            new TaskDeadline(new SettableMonotonicClock()),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::noStagedRows(),
        );

        $outcome = $task->execute(new TaskExecutionContext(9, TaskKeys::of(RecordTrashMovesSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class))->getValue();

        self::assertSame([1, 2, 3, 4], $settled);
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            NameMark::fromStars('Move to Trash #5 ended before it recorded 2 files it had moved to the trash. They are recorded now, so *Trash* lists them and *Restore* can put them back. ')
            . 'Delete Title #6 ended before it removed "Show (2020)" from its media manager, so the 2 files it had moved to the trash went back. Nothing of the title was deleted, and no list exclusion was added.',
            $outcome->message,
        );
        self::assertTrue($outcome->notable);
        self::assertFalse($outcome->withErrors);
    }

    /**
     * A run that reaches its Time Limit Per Run ends as Canceled, says what it recorded, and leaves
     * the records it did not reach for the next run.
     */
    public function testATimeLimitEndsTheRunAsCanceledAndSaysWhatItRecorded(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(1800);
        $settler = self::createStub(OwedTrashRecordSettler::class);
        $settler->method('settle')->willReturnCallback(static function () use ($clock): Result {
            $clock->advance(900);

            return Result::successWithObject(OwedTrashSettlement::RecordedFile);
        });
        $task = new RecordTrashMovesSystemTask(
            $this->records([self::record(1, jobId: 5, status: 'canceled', task: 'cb0081ea'), self::record(2, jobId: 5, status: 'canceled', task: 'cb0081ea')]),
            new OwedTrashRecordOwners(static fn(int $pid): bool => true, static fn(int $pid): string => 'linux:mine'),
            $settler,
            new TaskRegistry(),
            $deadline,
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::noStagedRows(),
        );

        $outcome = $task->execute(new TaskExecutionContext(9, TaskKeys::of(RecordTrashMovesSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class))->getValue();

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('canceled', $outcome->terminalStatus());
        self::assertSame(
            NameMark::fromStars('*Record Trash Moves* stopped at its time limit of 30 minutes, and the next run goes on from there. Move to Trash #5 ended before it recorded 2 files it had moved to the trash. They are recorded now, so *Trash* lists them and *Restore* can put them back.'),
            $outcome->terminalMessage(),
        );
    }

    /**
     * A Join Video Parts run that stopped while it installed left part 1 in the trash and a Staged
     * Files row that names the trash path, which Accept finishes from and Reject puts back from. The
     * task leaves that record to the row, and the duty queues no task for it, so it does not ask
     * again every 15 seconds while the row waits.
     */
    public function testARecordWhoseTrashPathAStagedRowHoldsIsLeftToTheRow(): void
    {
        $records = [self::record(1, jobId: 5, status: 'canceled', task: 'cb0081ea'), self::record(2, jobId: 6, status: 'canceled', task: '5819ec84')];
        $held = self::createStub(StagedOutputRepository::class);
        $held->method('heldTrashPathKeys')->willReturn(Result::successWithArray([PathNormalizer::onDiskKey('/trash/2') => true]));
        $settled = [];
        $settler = self::createStub(OwedTrashRecordSettler::class);
        $settler->method('settle')->willReturnCallback(static function (OwedTrashRecord $record) use (&$settled): Result {
            $settled[] = $record->id;

            return Result::successWithObject(OwedTrashSettlement::RecordedFile);
        });
        $task = new RecordTrashMovesSystemTask(
            $this->records($records),
            new OwedTrashRecordOwners(static fn(int $pid): bool => true, static fn(int $pid): string => 'linux:mine'),
            $settler,
            new TaskRegistry(),
            new TaskDeadline(new SettableMonotonicClock()),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $held,
        );

        $ran = $task->execute(new TaskExecutionContext(9, TaskKeys::of(RecordTrashMovesSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([1], $settled);

        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt(0));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');
        $duty = new OwedTrashRecordDuty(
            $this->records([$records[1]]),
            new OwedTrashRecordOwners(static fn(int $pid): bool => true, static fn(int $pid): string => 'linux:mine'),
            $handler,
            new TaskRegistry(),
            $jobs,
            new SettableMonotonicClock(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $held,
        );
        self::assertTrue($duty->tick()->isNoOp());
    }

    /**
     * The copies of subtitle tracks a stopped run kept for a video it never changed are deleted, and
     * the task says so apart from the files it recorded. The settler is told of a new version that
     * waits in Staged Files, whose copies stay, and a table that cannot be read counts as one.
     */
    public function testTheTaskSaysWhichCopiesOfTracksItDeletedAndAsksForAWaitingVersion(): void
    {
        $video = new FileStamp(10, 20);
        $records = [
            self::record(1, jobId: 5, status: 'canceled', task: 'cb0081ea', video: $video),
            self::record(2, jobId: 5, status: 'canceled', task: 'cb0081ea', video: $video),
            self::record(3, jobId: 6, status: 'canceled', task: 'cb0081ea', video: $video),
            self::record(4, jobId: 7, status: 'canceled', task: 'cb0081ea', video: $video),
            self::record(5, jobId: 8, status: 'canceled', task: 'cb0081ea', video: $video),
            self::record(6, jobId: 9, status: 'canceled', task: 'cb0081ea'),
        ];
        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('heldTrashPathKeys')->willReturn(Result::successWithArray([]));
        $staged->method('mayWaitAt')->willReturnCallback(static fn(string $path): bool => $path === '/tv/4');
        $waits = [];
        $settler = self::createStub(OwedTrashRecordSettler::class);
        $settler->method('settle')->willReturnCallback(static function (OwedTrashRecord $record, string $task, bool $newVersionWaits) use (&$waits): Result {
            $waits[$record->id] = $newVersionWaits;

            return Result::successWithObject($newVersionWaits ? OwedTrashSettlement::RecordedCopy : OwedTrashSettlement::TakenBack);
        });
        $task = new RecordTrashMovesSystemTask(
            $this->records(array_slice($records, 0, 4)),
            new OwedTrashRecordOwners(static fn(int $pid): bool => true, static fn(int $pid): string => 'linux:mine'),
            $settler,
            new TaskRegistry(),
            new TaskDeadline(new SettableMonotonicClock()),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $staged,
        );

        $outcome = $task->execute(new TaskExecutionContext(9, TaskKeys::of(RecordTrashMovesSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class))->getValue();

        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            'Move to Trash #5 ended before it changed a video, so the 2 copies of subtitle tracks it had put in the trash were deleted. '
            . 'Move to Trash #6 ended before it changed a video, so the copy of a subtitle track it had put in the trash was deleted. '
            . NameMark::fromStars('Move to Trash #7 ended before it recorded 1 file it had moved to the trash. It is recorded now, so *Trash* lists it and *Restore* can put it back.'),
            $outcome->message,
        );
        self::assertTrue($outcome->notable);
        self::assertSame([1 => false, 2 => false, 3 => false, 4 => true], $waits);
        $waits = [];

        $stub = self::createStub(OwedTrashRecords::class);
        $stub->method('ofFile')->willReturn(Result::successWithArray(array_slice($records, 3)));
        new OwedTrashMovesOfFileRecorder(
            $stub,
            new OwedTrashRecordOwners(static fn(int $pid): bool => true, static fn(int $pid): string => 'linux:mine'),
            $settler,
            $staged,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        )->record(42);

        self::assertSame([4 => true, 5 => false, 6 => false], $waits);
    }

    /**
     * A restore records the owed moves of the file it restores as the task would: each move of
     * that file whose run ended, and none whose run still goes, so a restore in the seconds before
     * the task runs finds the NFO files that went with the video.
     */
    public function testARestoreRecordsTheEndedMovesOfItsFileOnly(): void
    {
        $records = [self::record(1, jobId: 5, status: 'completed', task: 'cb0081ea'), self::record(2, jobId: 7, status: 'running', task: 'cb0081ea')];
        $asked = [];
        $stub = self::createStub(OwedTrashRecords::class);
        $stub->method('ofFile')->willReturnCallback(static function (int $file) use (&$asked, $records): Result {
            $asked[] = $file;

            return Result::successWithArray($records);
        });
        $settled = [];
        $settler = self::createStub(OwedTrashRecordSettler::class);
        $settler->method('settle')->willReturnCallback(static function (OwedTrashRecord $record, string $task) use (&$settled): Result {
            $settled[] = [$record->id, $task];

            return Result::successWithObject(OwedTrashSettlement::RecordedCopy);
        });
        $recorder = new OwedTrashMovesOfFileRecorder(
            $stub,
            new OwedTrashRecordOwners(static fn(int $pid): bool => true, static fn(int $pid): string => 'linux:mine'),
            $settler,
            self::noStagedRows(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        $recorder->record(42);

        self::assertSame([42], $asked);
        self::assertSame([[1, 'cb0081ea']], $settled);
    }

    private static function noStagedRows(): StagedOutputRepository
    {
        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('heldTrashPathKeys')->willReturn(Result::successWithArray([]));

        return $staged;
    }

    /** @param list<OwedTrashRecord> $records */
    private function duty(array $records, TaskHandler $handler, int $active): OwedTrashRecordDuty
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countActiveByTaskKey')->willReturn(Result::successWithInt($active));

        return new OwedTrashRecordDuty(
            $this->records($records),
            new OwedTrashRecordOwners(static fn(int $pid): bool => true, static fn(int $pid): string => 'linux:mine'),
            $handler,
            new TaskRegistry(),
            $jobs,
            new SettableMonotonicClock(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::noStagedRows(),
        );
    }

    /** @param list<OwedTrashRecord> $records */
    private function records(array $records): OwedTrashRecords
    {
        $stub = self::createStub(OwedTrashRecords::class);
        $stub->method('any')->willReturn(Result::successWithInt($records === [] ? 0 : 1));
        $stub->method('after')->willReturnCallback(static fn(int $after): Result => Result::successWithArray(
            array_values(array_filter($records, static fn(OwedTrashRecord $record): bool => $record->id > $after)),
        ));

        return $stub;
    }

    private static function record(
        int $id = 1,
        int $jobId = 0,
        ?string $status = null,
        string $task = '',
        ?string $held = null,
        string $start = 'linux:mine',
        string $createdAt = '2026-11-25 10:00:00',
        ?FileStamp $video = null,
    ): OwedTrashRecord {
        return new OwedTrashRecord($id, '/trash/' . $id, '/tv/' . $id, '/tv/' . $id, '', 0, null, $held, $jobId, '', 4242, $start, $createdAt, $status, $task, $video);
    }
}
