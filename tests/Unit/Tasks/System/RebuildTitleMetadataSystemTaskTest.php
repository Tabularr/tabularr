<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Model\MetadataSource;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Housekeeping\NfoRowSweeper;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;

/**
 * A whole-library merge repays every scan that died owing one, so it settles the debts it
 * read before it started, and only after it committed.
 */
final class RebuildTitleMetadataSystemTaskTest extends TestCase
{
    /** @return iterable<string, array{int, bool, string}> */
    public static function mergedCounts(): iterable
    {
        yield 'no title changed' => [0, false, 'No changes needed.'];
        yield 'one title changed' => [1, true, '1 title changed.'];
        yield 'titles changed' => [3, true, '3 titles changed.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mergedCounts')]
    public function testPrecedenceCountsAndNotabilityReachTheOutcome(int $count, bool $notable, string $counted): void
    {
        $debts = $this->createMock(ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([]));
        $debts->expects(self::never())->method('settle');
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeAll')->willReturn(Result::successWithInt($count));
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolve')->willReturn([MetadataSource::from('plex'), MetadataSource::from('mediainfo')]);
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $mercure = $this->createMock(MercurePublisher::class);
        $mercure->expects($notable ? self::once() : self::never())->method('publishEvent')
            ->with(MercureTopics::titleTags(), self::callback(static fn(TitleTagsChangedEvent $event): bool => $event->toArray()['catalog_changed']))
            ->willReturn(Result::success());
        $task = new RebuildTitleMetadataSystemTask($merge, $precedence, self::createStub(LoggerInterface::class), $debts, $mercure, new ResultHandler(self::createStub(LoggerInterface::class)), self::nfoSweeper(), self::nothingOwed());
        $result = $task->execute(new TaskExecutionContext(12, TaskKeys::of(RebuildTitleMetadataSystemTask::class), [], [], null), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame([$notable, NameMark::fromStars('The details were taken again in the order of *Metadata Priority*. ') . $counted], [$outcome->notable(), $outcome->terminalMessage()]);
        self::assertSame([['running', 5, 'Every title takes its details again in the order Plex, File Tags.']], $events);
    }

    /**
     * The titles owed a merge, such as those of a metadata provider connection that was turned off,
     * are merged and settled before the merge of every title, so their debt does not wait for a scan.
     */
    public function testTheOwedMergesAreRepaidBeforeEveryTitleIsMerged(): void
    {
        $order = [];
        $owed = self::createStub(MediaTitleOwedMerges::class);
        $owed->method('repay')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'repay';

            return Result::successWithInt(2);
        });
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeAll')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'merge all';

            return Result::successWithInt(0);
        });
        $debts = self::createStub(ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([]));
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolve')->willReturn([MetadataSource::from('plex')]);
        $task = new RebuildTitleMetadataSystemTask($merge, $precedence, self::createStub(LoggerInterface::class), $debts, self::createStub(MercurePublisher::class), new ResultHandler(self::createStub(LoggerInterface::class)), self::nfoSweeper(), $owed);

        self::assertTrue($task->execute(new TaskExecutionContext(12, TaskKeys::of(RebuildTitleMetadataSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class))->isSuccess());
        self::assertSame(['repay', 'merge all'], $order);
    }

    /**
     * A run with Merge Only Waiting Titles on, which a connection turned on or off starts,
     * merges the titles owed a merge once and merges no other title.
     */
    public function testARunOfTheTitlesWaitingMergesOnlyThem(): void
    {
        $owed = $this->createMock(MediaTitleOwedMerges::class);
        $owed->expects(self::once())->method('repay')->willReturn(Result::successWithInt(46));
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::never())->method('mergeAll');
        $debts = $this->createMock(ScanOwedMergeRepository::class);
        $debts->expects(self::never())->method('findAbandoned');
        $mercure = $this->createMock(MercurePublisher::class);
        $mercure->expects(self::once())->method('publishEvent')->willReturn(Result::success());
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolve')->willReturn([MetadataSource::from('plex')]);
        $task = new RebuildTitleMetadataSystemTask($merge, $precedence, self::createStub(LoggerInterface::class), $debts, $mercure, new ResultHandler(self::createStub(LoggerInterface::class)), self::nfoSweeper(), $owed);

        $result = $task->execute(
            new TaskExecutionContext(12, TaskKeys::of(RebuildTitleMetadataSystemTask::class), ['owed_only' => true], [], null),
            self::createStub(TaskProgressReporter::class),
        );
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('The merge took the details in the order Plex. 46 titles merged again.', $outcome->terminalMessage());
    }

    private static function nothingOwed(): MediaTitleOwedMerges
    {
        $owed = self::createStub(MediaTitleOwedMerges::class);
        $owed->method('repay')->willReturn(Result::successWithInt(0));

        return $owed;
    }

    public function testDebtReadFailureDoesNotPreventTheMergeOrSettleUnknownDebts(): void
    {
        $debts = $this->createMock(ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::databaseFailure('Debt read refused.'));
        $debts->expects(self::never())->method('settle');
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::once())->method('mergeAll')->willReturn(Result::successWithInt(2));

        self::assertTrue($this->execute($merge, $debts)->isSuccess());
    }

    public function testACommittedMergeSettlesTheDebtsReadBeforeItStarted(): void
    {
        $order = [];
        $debts = $this->createMock(ScanOwedMergeRepository::class);
        $debts->expects(self::once())->method('findAbandoned')->with(12)
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'read';
                return Result::successWithArray([3 => 'a', 4 => 'b']);
            });
        $debts->expects(self::once())->method('settle')->with([3 => 'a', 4 => 'b'])
            ->willReturnCallback(static function () use (&$order): Result {
                $order[] = 'settle';
                return Result::successWithInt(2);
            });
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeAll')->willReturnCallback(static function () use (&$order): Result {
            $order[] = 'merge';
            return Result::successWithInt(9);
        });

        self::assertTrue($this->execute($merge, $debts)->isSuccess());
        self::assertSame(['read', 'merge', 'settle'], $order);
    }

    public function testAFailedMergeSettlesNothing(): void
    {
        $debts = $this->createMock(ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([3 => 'a']));
        $debts->expects(self::never())->method('settle');
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeAll')->willReturn(Result::databaseFailure('database is locked'));

        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        self::assertTrue($this->execute($merge, $debts, $reporter)->isFailure());
        self::assertSame(['failed', 0, NameMark::fromStars('Rebuilding the title metadata failed, so the titles keep the metadata they had. The run\'s *Run Info* says why.')], end($events));
    }

    /** @return Result<mixed> */
    private function execute(MetadataMergeService $merge, ScanOwedMergeRepository $debts, ?TaskProgressReporter $reporter = null): Result
    {
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolve')->willReturn([]);
        $context = self::createStub(TaskExecutionContext::class);
        $context->method('getJobId')->willReturn(12);

        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(Result::success());
        $task = new RebuildTitleMetadataSystemTask($merge, $precedence, self::createStub(LoggerInterface::class), $debts, $mercure, new ResultHandler(self::createStub(LoggerInterface::class)), self::nfoSweeper(), self::nothingOwed());

        $checked = $task->execute($context, $reporter ?? self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($checked);

        return $checked;
    }

    /** What files no path reads gave goes before the merge, and a sweep that failed does not stop it. */
    public function testNfoFilesNoPathReadsAreSweptBeforeTheMerge(): void
    {
        $steps = [];
        $sweeper = self::createStub(NfoRowSweeper::class);
        $sweeper->method('run')->willReturnCallback(static function () use (&$steps): Result {
            $steps[] = 'sweep';

            return Result::databaseFailure('The rows stay.');
        });
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeAll')->willReturnCallback(static function () use (&$steps): Result {
            $steps[] = 'merge';

            return Result::successWithInt(1);
        });
        $debts = self::createStub(ScanOwedMergeRepository::class);
        $debts->method('findAbandoned')->willReturn(Result::successWithArray([]));
        $precedence = self::createStub(MetadataSourcePrecedence::class);
        $precedence->method('resolve')->willReturn([MetadataSource::from('plex')]);

        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishEvent')->willReturn(Result::success());

        $task = new RebuildTitleMetadataSystemTask($merge, $precedence, self::createStub(LoggerInterface::class), $debts, $mercure, new ResultHandler(self::createStub(LoggerInterface::class)), $sweeper, self::nothingOwed());
        $result = $task->execute(new TaskExecutionContext(12, TaskKeys::of(RebuildTitleMetadataSystemTask::class), [], [], null), self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame(['sweep', 'merge'], $steps);
    }

    private static function nfoSweeper(): NfoRowSweeper
    {
        $sweeper = self::createStub(NfoRowSweeper::class);
        $sweeper->method('run')->willReturn(Result::successWithInt(0));

        return $sweeper;
    }
}
