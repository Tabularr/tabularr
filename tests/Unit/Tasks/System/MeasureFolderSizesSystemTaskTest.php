<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Housekeeping\DirectorySizeMeter;
use App\Tasks\Housekeeping\TrashRootWait;
use App\Tasks\System\MeasureFolderSizesSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\TrashLocationsFactory;

/** Pins measurement outcomes without walking any data directory. */
final class MeasureFolderSizesSystemTaskTest extends TestCase
{
    /** @return iterable<string, array{int, string}> */
    public static function counts(): iterable
    {
        yield 'none' => [0, 'No changes needed.'];
        yield 'one' => [1, '1 data folder measured.'];
        yield 'several' => [8, '8 data folders measured.'];
    }

    #[DataProvider('counts')]
    public function testMeasurementIsSuccessfulAndNotNotable(int $count, string $message): void
    {
        $meter = self::createStub(DirectorySizeMeter::class);
        $meter->method('run')->willReturn(Result::successWithInt($count));
        $task = new MeasureFolderSizesSystemTask($meter, self::createStub(LoggerInterface::class), $this->trashRootWait());
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects(self::once())->method('emit')->with('running', 5, 'Measuring the data folders.', null, 'info');
        $context = new TaskExecutionContext(5, TaskKeys::of(MeasureFolderSizesSystemTask::class), [], [], null);
        self::assertTrue($task->validate($context)->isSuccess());
        $result = $task->execute($context, $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame('MeasureFolderSizesSystemTask', $result->getCategory());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(['completed', $message, false], [$outcome->terminalStatus(), $outcome->terminalMessage(), $outcome->notable()]);
    }

    public function testMeasurementFailureReachesTheMonitorAndResult(): void
    {
        $meter = self::createStub(DirectorySizeMeter::class);
        $meter->method('run')->willReturn(Result::fileSystemFailure('Report write refused.'));
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        $result = (new MeasureFolderSizesSystemTask($meter, self::createStub(LoggerInterface::class), $this->trashRootWait()))->execute(
            new TaskExecutionContext(5, TaskKeys::of(MeasureFolderSizesSystemTask::class), [], [], null),
            $reporter,
        );
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame('Report write refused.', $result->getMessage());
        self::assertSame(['failed', 100, NameMark::fromStars('Measuring the data folders failed, because Tabularr could not use a folder or a file it needs, so no folder size was updated. The run\'s *Run Info* names it.'), null, 'error'], end($events));
    }

    /** A trash folder on a share that does not answer is waited for, and the wait is the run's line. */
    public function testATrashFolderThatDoesNotAnswerIsWaitedForAndNamed(): void
    {
        $meter = self::createStub(DirectorySizeMeter::class);
        $meter->method('run')->willReturn(Result::successWithInt(1));
        $lines = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$lines): void {
            $lines[] = $message;
        });

        $task = new MeasureFolderSizesSystemTask($meter, self::createStub(LoggerInterface::class), $this->trashRootWait('//nas/media/Trash', 1));
        $result = $task->execute(new TaskExecutionContext(5, TaskKeys::of(MeasureFolderSizesSystemTask::class), [], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame(['Measuring the data folders.', 'Waiting for //nas/media/Trash to answer, silent for 3 seconds.'], $lines);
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
}
