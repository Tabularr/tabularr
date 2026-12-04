<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Results;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class TaskResultRecorderTest extends TestCase
{
    private TaskResultRepository&MockObject $resultRepo;
    private TaskJobLifecycleRepository&MockObject $jobRepo;

    protected function setUp(): void
    {
        $this->resultRepo = $this->createMock(TaskResultRepository::class);
        $this->jobRepo = $this->createMock(TaskJobLifecycleRepository::class);
    }

    private function recorder(int $jobId = 42): TaskResultRecorder
    {
        return new TaskResultRecorder(
            $this->resultRepo,
            $this->jobRepo,
            self::createStub(LoggerInterface::class),
            $jobId,
        );
    }

    public function testRecordGroupDelegatesAndReturnsGroupId(): void
    {
        $this->resultRepo->expects($this->once())
            ->method('upsertGroup')
            ->with(42, 'title|S02', 'Show — S02', ['average_bitrate' => 1000])
            ->willReturn(Result::successWithInt(7));

        $groupId = $this->recorder()->recordGroup('title|S02', 'Show — S02', ['average_bitrate' => 1000]);

        self::assertSame(7, $groupId);
    }

    public function testRecordGroupReturnsZeroOnFailure(): void
    {
        $this->resultRepo->method('upsertGroup')->willReturn(Result::databaseFailure('boom'));

        self::assertSame(0, $this->recorder()->recordGroup('k', null, []));
    }

    public function testRecordFileDelegatesWithJobId(): void
    {
        $this->resultRepo->expects($this->once())
            ->method('linkFile')
            ->with(42, 1001, 7, ['deviation_pct' => 12.5])
            ->willReturn(Result::success());

        $this->recorder()->recordFile(1001, 7, ['deviation_pct' => 12.5]);
    }

    public function testRecordFileIgnoresInvalidMediaFileId(): void
    {
        $this->resultRepo->expects($this->never())->method('linkFile');

        $this->recorder()->recordFile(0, null, []);
    }

    public function testAppendToGroupListDelegatesWithJobId(): void
    {
        $this->resultRepo->expects($this->once())
            ->method('appendToGroupList')
            ->with(42, 'rename-moves', 'moves', ['old_path' => '/a', 'new_path' => '/b'])
            ->willReturn(Result::successWithInt(1));

        $this->recorder()->appendToGroupList('rename-moves', 'moves', ['old_path' => '/a', 'new_path' => '/b']);
    }

    public function testAppendToGroupListLogsAFailureAsAWarning(): void
    {
        $this->resultRepo->method('appendToGroupList')->willReturn(Result::databaseFailure('boom'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('appendToGroupList failed: boom', 'TaskResultRecorder');

        (new TaskResultRecorder($this->resultRepo, $this->jobRepo, $logger, 42))
            ->appendToGroupList('rename-moves', 'moves', ['old_path' => '/a', 'new_path' => '/b']);
    }

    public function testAnUnreadableListOfEarlierJobsIsNoneAndAWarning(): void
    {
        $this->resultRepo->method('groupListItemsStartingWith')->willReturn(Result::databaseFailure('boom'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('groupListItemsStartingWith failed: boom', 'TaskResultRecorder');

        self::assertSame([], (new TaskResultRecorder($this->resultRepo, $this->jobRepo, $logger, 42))
            ->groupListItemsStartingWith('rename-moves', 'moves', 'old_path', '/a'));
    }

    public function testDeclareColumnsWritesSnapshotExactlyOnce(): void
    {
        $columns = [['key' => 'x', 'label' => 'X', 'type' => 'text', 'scope' => 'file']];

        $this->jobRepo->expects($this->once())
            ->method('updateResultColumns')
            ->with(42, $columns)
            ->willReturn(Result::success());

        $recorder = $this->recorder();
        $recorder->declareColumns($columns);
        // Second call must be a no-op (write-once per run).
        $recorder->declareColumns($columns);
    }

    public function testDeclareColumnsIgnoresEmptyColumnSet(): void
    {
        $this->jobRepo->expects($this->never())->method('updateResultColumns');

        $this->recorder()->declareColumns([]);
    }

    public function testClearDelegatesToDeleteForJob(): void
    {
        $this->resultRepo->expects($this->once())
            ->method('deleteForJob')
            ->with(42)
            ->willReturn(Result::success());

        $this->recorder()->clear();
    }

    /** Cleanup failures reach the task recorder's warning log. */
    public function testClearLogsRepositoryFailure(): void
    {
        $this->resultRepo->expects($this->once())
            ->method('deleteForJob')
            ->with(42)
            ->willReturn(Result::databaseFailure('Cleanup rejected.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with('clear failed: Cleanup rejected.', 'TaskResultRecorder');

        (new TaskResultRecorder($this->resultRepo, $this->jobRepo, $logger, 42))->clear();
    }
}
