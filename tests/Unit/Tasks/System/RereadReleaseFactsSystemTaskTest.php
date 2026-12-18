<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Release\MediaFileReleaseRepository;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\RereadReleaseFactsSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

final class RereadReleaseFactsSystemTaskTest extends TestCase
{
    /** @return iterable<string, array{int, list<int>}> */
    public static function candidateCounts(): iterable
    {
        yield 'halfway and complete' => [4, [0, 50, 99]];
        yield 'candidate count changes during the run' => [0, [0, 99, 99]];
    }

    /** @param list<int> $percentages */
    #[\PHPUnit\Framework\Attributes\DataProvider('candidateCounts')]
    public function testPagesAccumulateCountsAndReportBoundedProgress(int $total, array $percentages): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->method('backfillCandidateCount')->willReturn(Result::successWithInt($total));
        $cursors = [];
        $repository->expects(self::exactly(3))->method('backfillPage')
            ->willReturnCallback(static function (int $afterId, int $limit) use (&$cursors): Result {
                $cursors[] = $afterId;
                self::assertSame(\App\Config\SettingsRegistry::REREAD_RELEASE_FACTS_PAGE_SIZE, $limit);
                return Result::successWithArray(match ($afterId) {
                    0 => [['id' => 5, 'filename' => 'One.mkv'], ['id' => 9, 'filename' => 'Two.mkv']],
                    9 => [['id' => 13, 'filename' => 'Three.mkv'], ['id' => 21, 'filename' => 'Four.mkv']],
                    default => [],
                });
            });
        $repository->expects(self::exactly(2))->method('parseAndStoreBackfillPage')->willReturn(Result::successWithInt(2));
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $logger = self::createStub(LoggerInterface::class);
        $result = (new RereadReleaseFactsSystemTask($repository, new ResultHandler($logger), $logger))->execute(
            new TaskExecutionContext(1, TaskKeys::of(RereadReleaseFactsSystemTask::class), [], [], null),
            $reporter,
        );
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame([0, 9, 21], $cursors);
        self::assertSame([
            ['running', $percentages[0], 'Reading release facts from filenames.'],
            ['running', $percentages[1], 'Reading the release facts of the files.'],
            ['running', $percentages[2], 'Reading the release facts of the files.'],
        ], $events);
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('4 files updated.', $outcome->terminalMessage());
    }

    /** @return iterable<string, array{string}> */
    public static function failurePoints(): iterable
    {
        yield 'count' => ['count'];
        yield 'page' => ['page'];
        yield 'store' => ['store'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failurePoints')]
    public function testRepositoryFailuresStopThePageWalkAndPreserveTheResult(string $at): void
    {
        $failure = Result::databaseFailure('Backfill refused.');
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->method('backfillCandidateCount')->willReturn($at === 'count' ? $failure : Result::successWithInt(1));
        $repository->expects($at === 'count' ? self::never() : self::once())->method('backfillPage')
            ->willReturn($at === 'page' ? $failure : Result::successWithArray([['id' => 5, 'filename' => 'One.mkv']]));
        $repository->expects($at === 'store' ? self::once() : self::never())->method('parseAndStoreBackfillPage')->willReturn($failure);
        $logger = self::createStub(LoggerInterface::class);
        $result = (new RereadReleaseFactsSystemTask($repository, new ResultHandler($logger), $logger))->execute(
            new TaskExecutionContext(1, TaskKeys::of(RereadReleaseFactsSystemTask::class), [], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertSame($failure, $result);
        self::assertTrue($result->isHandled());
    }

    public function testItWalksCandidatePagesByMediaFileIdAndStoresEachFilename(): void
    {
        $repository = $this->createMock(MediaFileReleaseRepository::class);
        $repository->method('backfillCandidateCount')->willReturn(Result::successWithInt(2));
        $repository->expects(self::exactly(2))->method('backfillPage')
            ->willReturnCallback(static fn(int $afterId): Result => Result::successWithArray(
                $afterId === 0
                    ? [
                        ['id' => 5, 'filename' => 'One.1080p.WEB-DL-A.mkv'],
                        ['id' => 9, 'filename' => 'Two.720p.WEBRip-B.mkv'],
                    ]
                    : [],
            ));

        // One call per page, not one per row: 500 autocommits per page is 500 fsyncs.
        $stored = [];
        $repository->expects(self::once())->method('parseAndStoreBackfillPage')
            ->willReturnCallback(static function (array $rows) use (&$stored): Result {
                foreach ($rows as $row) {
                    self::assertIsArray($row);
                    $stored[] = [$row['id'] ?? null, $row['filename'] ?? null];
                }

                return Result::successWithInt(count($rows));
            });

        $logger = self::createStub(LoggerInterface::class);
        $task = new RereadReleaseFactsSystemTask(
            $repository,
            new ResultHandler($logger),
            $logger,
        );
        $result = $task->execute(
            new TaskExecutionContext(1, TaskKeys::of(RereadReleaseFactsSystemTask::class), [], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            [5, 'One.1080p.WEB-DL-A.mkv'],
            [9, 'Two.720p.WEBRip-B.mkv'],
        ], $stored);
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('2 files updated.', $outcome->terminalMessage());
    }
}
