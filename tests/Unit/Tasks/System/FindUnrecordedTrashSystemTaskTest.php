<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\UnrecordedTrashFinder;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\FindUnrecordedTrashSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/** The run lists unless its launch picked Record in Trash or Delete, and says what it did (goal 3). */
final class FindUnrecordedTrashSystemTaskTest extends TestCase
{
    /** @return iterable<string, array{0: array<string, mixed>, 1: list<string>, 2: string}> */
    public static function choices(): iterable
    {
        yield 'no choice lists' => [[], [], NameMark::fromStars('The log names each one. A run with *Record in Trash* lists them in *Trash*, and one with *Delete* removes them. /other/.trash did not answer, so it was not looked through.')];
        yield 'record' => [['found_files' => 'record'], ['record /tv/.trash/a.mkv.trashed', 'record /tv/.trash/b.mkv.trashed'], NameMark::fromStars('None of them had a record before, and *Trash* lists them now. 1 of them is the trash copy of a library file, so *Restore* can put it back. /other/.trash did not answer, so it was not looked through.')];
        yield 'delete' => [['found_files' => 'delete'], ['delete /tv/.trash/a.mkv.trashed', 'delete /tv/.trash/b.mkv.trashed'], 'None of them had a record before. /other/.trash did not answer, so it was not looked through.'];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $expectedCalls
     */
    #[DataProvider('choices')]
    public function testTheRunDoesWhatItsLaunchChose(array $config, array $expectedCalls, string $message): void
    {
        $calls = [];
        $finder = self::createStub(UnrecordedTrashFinder::class);
        $finder->method('roots')->willReturn(['roots' => ['/tv/.trash'], 'silent' => ['/other/.trash']]);
        $finder->method('unrecordedUnder')->willReturn(Result::successWithArray(['/tv/.trash/a.mkv.trashed', '/tv/.trash/b.mkv.trashed']));
        $finder->method('record')->willReturnCallback(static function (string $path) use (&$calls): Result {
            $calls[] = 'record ' . $path;

            return Result::successWithBool(str_ends_with($path, 'a.mkv.trashed'));
        });
        $finder->method('delete')->willReturnCallback(static function (string $path) use (&$calls): Result {
            $calls[] = 'delete ' . $path;

            return Result::successWithBool(true);
        });
        $task = new FindUnrecordedTrashSystemTask($finder, new TaskDeadline(new SettableMonotonicClock()), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));
        $context = new TaskExecutionContext(9, TaskKeys::of(FindUnrecordedTrashSystemTask::class), $config, [], null);

        self::assertTrue($task->validate($context)->isSuccess());
        $outcome = $task->execute($context, self::createStub(TaskProgressReporter::class))->getValue();
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);

        self::assertSame($expectedCalls, $calls);
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame($message, $outcome->message);
    }

    /**
     * A run that records reaches its time limit as Canceled and says how many files it recorded,
     * because the next run goes on with the rest, while a listing starts again and keeps the
     * Failed line of the time limit.
     */
    public function testATimeLimitCancelsARecordingRunAndFailsAListing(): void
    {

        $recorded = self::timeLimitedRun(['found_files' => 'record']);
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());
        $outcome = $recorded->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('canceled', $outcome->terminalStatus());
        self::assertSame(NameMark::fromStars('*Find Unrecorded Trash Files* stopped at its time limit of 1 minute after it recorded 1 file, and the next run goes on from there.'), $outcome->terminalMessage());

        $listed = self::timeLimitedRun([]);
        self::assertTrue($listed->isFailure());
        self::assertSame('Stopped after 1 minute, the time limit per run.', $listed->getMessage());
    }

    /**
     * A recording run whose time limit passes while it lists the copies, as a trash of many files
     * makes it, still records one before it stops, so its next run goes on from a place it reached,
     * and a time limit shorter than the listing does not end every run with nothing recorded.
     */
    public function testARecordingRunWhoseLimitPassesWhileItListsStillRecordsAFile(): void
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(60);
        $finder = self::createStub(UnrecordedTrashFinder::class);
        $finder->method('roots')->willReturn(['roots' => ['/tv/.trash'], 'silent' => []]);
        $finder->method('unrecordedUnder')->willReturnCallback(static function () use ($clock): Result {
            $clock->advance(61);

            return Result::successWithArray(['/tv/.trash/a.mkv.trashed', '/tv/.trash/b.mkv.trashed']);
        });
        $finder->method('record')->willReturn(Result::successWithBool(false));
        $task = new FindUnrecordedTrashSystemTask($finder, $deadline, new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

        $recorded = $task->execute(new TaskExecutionContext(9, TaskKeys::of(FindUnrecordedTrashSystemTask::class), ['found_files' => 'record'], [], null), self::createStub(TaskProgressReporter::class));

        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());
        $outcome = $recorded->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Find Unrecorded Trash Files* stopped at its time limit of 1 minute after it recorded 1 file, and the next run goes on from there.'), $outcome->terminalMessage());
    }

    public function testAnUnknownChoiceIsRefusedBeforeAnythingIsLookedAt(): void
    {
        $task = new FindUnrecordedTrashSystemTask(self::createStub(UnrecordedTrashFinder::class), new TaskDeadline(new SettableMonotonicClock()), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));

        self::assertTrue($task->validate(new TaskExecutionContext(9, 'ee46c31f', ['found_files' => 'shred'], [], null))->isFailure());
    }

    /**
     * A run whose one-minute time limit passes at each file it records or lists.
     *
     * @param array<string, mixed> $config
     * @return Result<mixed>
     */
    private static function timeLimitedRun(array $config): Result
    {
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(60);
        $finder = self::createStub(UnrecordedTrashFinder::class);
        $finder->method('roots')->willReturn(['roots' => ['/tv/.trash'], 'silent' => []]);
        $finder->method('unrecordedUnder')->willReturn(Result::successWithArray(['/tv/.trash/a.mkv.trashed', '/tv/.trash/b.mkv.trashed']));
        $finder->method('record')->willReturnCallback(static function () use ($clock): Result {
            $clock->advance(60);

            return Result::successWithBool(false);
        });
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function () use ($clock): void {
            $clock->advance(60);
        });
        $task = new FindUnrecordedTrashSystemTask($finder, $deadline, new ResultHandler(self::createStub(LoggerInterface::class)), $logger);

        return $task->execute(new TaskExecutionContext(9, TaskKeys::of(FindUnrecordedTrashSystemTask::class), $config, [], null), self::createStub(TaskProgressReporter::class));
    }
}
