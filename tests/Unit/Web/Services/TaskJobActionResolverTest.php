<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MetadataLocks\FieldLockRepository;
use App\MediaServer\MetadataLocks\LockedCounts;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Models\TaskMonitorMode;
use App\Web\Services\TaskJobActionResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Whether the dashboard's Logs button is live for a given job, and which body its
 * Monitor opens.
 *
 * The LOG button is answered from the data. A run either captured output or it did
 * not. With no special-casing on task kind.
 *
 * WHICH body the monitor opens is answered from the task's own declaration first and the
 * data second: a user-scope task works file by file from its first second, so it gets the
 * file body before it has written a row. Everything else falls back to the checklist.
 *
 * The MONITOR is not gated. It used to be, by the same rule, and that rule was wrong
 * in the case it mattered most: a job's data is written by its own emits, so a run
 * that has not reported yet is indistinguishable here from one with nothing to
 * report, and a library scan spends the first minutes of a large run in the first of
 * those states. The button is now always live and the data only picks which panel
 * opens.
 */
final class TaskJobActionResolverTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    public function testRunningJobOffersLogsBeforeAnyCaptureIsSaved(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $running = self::assertSucceeded(TaskJob::fromRow(['id' => 71, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'running']));
        $completed = self::assertSucceeded(TaskJob::fromRow(['id' => 72, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed']));
        $actions = $this->resolver($history, $logs)->forJobs([$running, $completed]);
        self::assertTrue($actions->canViewLog(71));
        self::assertFalse($actions->canViewLog(72));
    }

    public function testUnknownTaskAndStatusUseStoredHistoryWithoutThrowing(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([71]));
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn(null);
        $resolver = new TaskJobActionResolver($history, $logs, $registry, new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(TaskResultRepository::class), self::createStub(FieldLockRepository::class));
        $actions = $resolver->forJobs([self::assertSucceeded(TaskJob::fromRow(['id' => 71, 'task_key' => 'removed', 'status' => 'unknown']))]);

        self::assertTrue($actions->canViewLog(71));
        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(71));
    }
    private function resolver(
        TaskFileHistoryRepository $history,
        TaskLogRepository $logs,
        string $scope = TaskDefinition::SCOPE_SYSTEM,
        ?TaskResultRepository $results = null,
        ?TaskRegistry $registry = null,
        ?FieldLockRepository $locks = null,
    ): TaskJobActionResolver {
        // A test that does not ask about blocked files finds none, as a run with no blocked reason does.
        if (!$history instanceof MockObject && $history instanceof Stub) {
            $history->method('blockedCountsForJobs')->willReturn(Result::successWithArray([]));
        }

        return new TaskJobActionResolver(
            $history,
            $logs,
            $registry ?? $this->registry($scope),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $results ?? self::createStub(TaskResultRepository::class),
            $locks ?? self::createStub(FieldLockRepository::class),
        );
    }

    /**
     * A canceled or finished run of a task that works file by file counts its blocked files, read
     * once for each task on the page, and a running run is not asked.
     */
    public function testACanceledOrFinishedRunCountsItsBlockedFiles(): void
    {
        $history = $this->createMock(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $history->expects($this->once())->method('blockedCountsForJobs')
            ->with([81, 82], 'StubTask')
            ->willReturn(Result::successWithArray([81 => new BlockedFileCounts(1328, 0), 82 => new BlockedFileCounts(2, 1)]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $key = TaskKeys::of(ConvertToMkv::class);
        $jobs = [
            self::assertSucceeded(TaskJob::fromRow(['id' => 81, 'task_key' => $key, 'status' => 'canceled'])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 82, 'task_key' => $key, 'status' => 'completed'])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 83, 'task_key' => $key, 'status' => 'running'])),
        ];

        $actions = $this->resolver($history, $logs, TaskDefinition::SCOPE_USER)->forJobs($jobs);

        self::assertSame(1328, $actions->blockedFiles(81));
        self::assertSame(3, $actions->blockedFiles(82));
        self::assertSame(0, $actions->blockedFiles(83));
    }

    /** A lock run that was killed offers it too, because what it locked is kept. */
    public function testAFinishedLockRunOffersUndoWhileItsLocksAreKept(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $locks = $this->createMock(FieldLockRepository::class);
        $locks->expects(self::once())->method('countsOfRuns')->with([1, 2])->willReturn(Result::successWithArray([2 => new LockedCounts(1, 0, 4, 3, ['episode' => 4])]));
        $jobs = [
            self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => TaskKeys::of(LockMetadataInPlex::class), 'status' => 'completed', 'result_changed' => 1])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 2, 'task_key' => TaskKeys::of(LockMetadataInPlex::class), 'status' => 'canceled', 'result_changed' => 0])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 3, 'task_key' => TaskKeys::of(LockMetadataInPlex::class), 'status' => 'running', 'result_changed' => 1])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 4, 'task_key' => TaskKeys::of(LockMetadataInPlex::class), 'status' => 'completed', 'result_changed' => 1, 'options_json' => '{"dry_run":true}'])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed', 'result_changed' => 1])),
        ];

        $actions = $this->resolver($history, $logs, registry: new TaskRegistry(), locks: $locks)->forJobs($jobs);

        self::assertEquals(new LockedCounts(1, 0, 4, 3, ['episode' => 4]), $actions->undoLocks(2));
        self::assertNull($actions->undoLocks(1));
        self::assertNull($actions->undoLocks(5));
    }

    /** A finished rename that changed names offers Undo while its move list lasts. */
    public function testAFinishedRenameOffersUndoWhileItsMoveListLasts(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([1, 3, 4, 5, 6]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $results = $this->createMock(TaskResultRepository::class);
        $results->expects(self::once())->method('groupListLengths')
            ->with([1, 2, 7, 8], 'rename-moves', 'moves', 'sidecar_of')
            ->willReturn(Result::successWithArray([1 => 12, 7 => 3]));
        $jobs = [
            self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed', 'result_changed' => 12])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 2, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed_with_errors', 'result_changed' => 4])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 3, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed', 'result_changed' => 0])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 4, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'running', 'result_changed' => 2])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 5, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed', 'result_changed' => 2, 'options_json' => '{"dry_run":true}'])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 6, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed', 'result_changed' => 2])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => TaskKeys::of(RenameFromTemplate::class), 'status' => 'canceled', 'result_changed' => 3])),
            self::assertSucceeded(TaskJob::fromRow(['id' => 8, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'failed', 'result_changed' => 1])),
        ];

        $actions = $this->resolver($history, $logs, results: $results, registry: new TaskRegistry())->forJobs($jobs);

        self::assertSame(
            [12, 0, 0, 0, 0, 0, 3, 0],
            array_map(static fn(TaskJob $job): int => $actions->undoRenameCount($job->id), $jobs),
        );
        // Job 2 lost its file history with its move list. Job 8 still has neither the list
        // nor history, so it reads as pruned too, and job 1 has its list.
        self::assertSame(
            [false, true, false, false, false, false, false, true],
            array_map(static fn(TaskJob $job): bool => $actions->undoRenamePruned($job->id), $jobs),
        );
    }

    /** Undo of a rename to an episode order says what comes back beside the names, and so does the undo of that undo. */
    public function testAnUndoOfARenameToAnEpisodeOrderSaysWhatElseComesBack(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $results = $this->createMock(TaskResultRepository::class);
        // Job 4 was killed before it counted a file, so its move list answers.
        $results->expects(self::once())->method('groupListLengths')->with([1, 2, 3, 4, 5], 'rename-moves', 'moves', 'sidecar_of')
            ->willReturn(Result::successWithArray([1 => 2, 2 => 2, 3 => 2, 4 => 1]));
        $order = TaskKeys::of(RenameToEpisodeOrder::class);
        $paths = TaskKeys::of(RenameFiles::class);
        $jobs = array_map(static fn(array $row): TaskJob => self::assertSucceeded(TaskJob::fromRow($row)), [
            ['id' => 1, 'task_key' => $order, 'status' => 'completed', 'result_changed' => 2],
            ['id' => 2, 'task_key' => $order, 'status' => 'completed', 'result_changed' => 2, 'options_json' => '{"save_watch_history":false}'],
            ['id' => 3, 'task_key' => $paths, 'status' => 'completed', 'result_changed' => 2, 'plan_json' => '{"renumbers":true,"put_watch_history_back":true}'],
            ['id' => 4, 'task_key' => $order, 'status' => 'failed', 'result_changed' => 0],
            ['id' => 5, 'task_key' => $paths, 'status' => 'completed', 'result_changed' => 2],
        ]);

        $actions = $this->resolver($history, $logs, results: $results, registry: new TaskRegistry())->forJobs($jobs);

        $folders = 'Files return to their previous season folders.';
        $both = $folders . ' Watch history is put back by file.';
        self::assertSame([$both, $folders, $both, $both, ''], array_map(static fn(TaskJob $job): string => $actions->undoRenameDetail($job->id), $jobs));
        self::assertSame(1, $actions->undoRenameCount(4));
    }

    /**
     * A finished Move Episodes into Season Folders run offers Undo while its move list lasts, as a
     * move, and says a folder the run made is removed once it is empty.
     */
    public function testAnUndoOfAMoveIntoSeasonFoldersIsAMove(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('groupListLengths')->willReturn(Result::successWithArray([1 => 3, 2 => 1]));
        $jobs = array_map(static fn(array $row): TaskJob => self::assertSucceeded(TaskJob::fromRow($row)), [
            ['id' => 1, 'task_key' => TaskKeys::of(\App\Tasks\User\Manage\MoveEpisodesIntoSeasonFolders::class), 'status' => 'completed', 'result_changed' => 3],
            ['id' => 2, 'task_key' => TaskKeys::of(\App\Tasks\User\Subtitles\SetLanguagesOfUndeterminedSubtitleFiles::class), 'status' => 'completed', 'result_changed' => 1],
        ]);

        $actions = $this->resolver($history, $logs, results: $results, registry: new TaskRegistry())->forJobs($jobs);

        self::assertSame([3, 1], [$actions->undoRenameCount(1), $actions->undoRenameCount(2)]);
        self::assertSame([true, false], [$actions->undoMoves(1), $actions->undoMoves(2)]);
        self::assertSame('A folder the run made is removed once it is empty, and every other folder stays.', $actions->undoRenameDetail(1));
    }

    /**
     * A Move Files run and a moving import offer Undo as a move while their move lists last. A
     * copying import moves nothing, so it offers no Undo and never reads as a run whose list the
     * history prune took.
     */
    public function testMoveFilesAndAMovingImportOfferUndoAsAMoveAndACopyingImportOffersNone(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $results = $this->createMock(TaskResultRepository::class);
        $results->expects(self::once())->method('groupListLengths')->with([1, 2], 'rename-moves', 'moves', 'sidecar_of')
            ->willReturn(Result::successWithArray([1 => 4, 2 => 1]));
        $import = TaskKeys::of(\App\Tasks\User\Manage\ImportFiles::class);
        $jobs = array_map(static fn(array $row): TaskJob => self::assertSucceeded(TaskJob::fromRow($row)), [
            ['id' => 1, 'task_key' => TaskKeys::of(\App\Tasks\User\Manage\MoveFiles::class), 'status' => 'completed', 'result_changed' => 4],
            ['id' => 2, 'task_key' => $import, 'status' => 'completed', 'result_changed' => 1, 'plan_json' => '{"mode":"move"}'],
            ['id' => 3, 'task_key' => $import, 'status' => 'completed', 'result_changed' => 1, 'plan_json' => '{"mode":"copy"}'],
        ]);

        $actions = $this->resolver($history, $logs, results: $results, registry: new TaskRegistry())->forJobs($jobs);

        self::assertSame([4, 1, 0], array_map(static fn(TaskJob $job): int => $actions->undoRenameCount($job->id), $jobs));
        self::assertSame([true, true, false], array_map(static fn(TaskJob $job): bool => $actions->undoMoves($job->id), $jobs));
        self::assertSame([false, false, false], array_map(static fn(TaskJob $job): bool => $actions->undoRenamePruned($job->id), $jobs));
        self::assertSame('A folder the run made is removed once it is empty, and every other folder stays.', $actions->undoRenameDetail(1));
    }

    /**
     * Undo of a Rename from Template run that renamed title folders too, or of a Shorten Long Paths
     * for Windows run that had Sonarr shorten them, says the folders keep their new names, counted from the folders the run moved, because Undo gives the files their
     * names back inside the renamed folders. A run with the option on that moved no folder says
     * nothing more.
     */
    public function testAnUndoOfARenameThatMovedTitleFoldersSaysTheyKeepTheirNewNames(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('groupListLengths')->willReturnCallback(static fn(array $ids, string $group, string $list): Result => Result::successWithArray(
            $list === 'folders' ? [1 => 1, 2 => 3, 5 => 1] : [1 => 2, 2 => 9, 3 => 4, 4 => 1, 5 => 2],
        ));
        $template = TaskKeys::of(RenameFromTemplate::class);
        $jobs = array_map(static fn(array $row): TaskJob => self::assertSucceeded(TaskJob::fromRow($row)), [
            ['id' => 1, 'task_key' => $template, 'status' => 'completed', 'result_changed' => 2, 'options_json' => '{"rename_title_folders":true}'],
            ['id' => 2, 'task_key' => $template, 'status' => 'completed', 'result_changed' => 9, 'options_json' => '{"rename_title_folders":true}'],
            ['id' => 3, 'task_key' => $template, 'status' => 'completed', 'result_changed' => 4, 'options_json' => '{"rename_title_folders":true}'],
            ['id' => 4, 'task_key' => $template, 'status' => 'completed', 'result_changed' => 1],
            ['id' => 5, 'task_key' => TaskKeys::of(\App\Tasks\User\Rename\ShortenFilenames::class), 'status' => 'completed', 'result_changed' => 2, 'options_json' => '{"shorten_title_folder":true}'],
        ]);

        $actions = $this->resolver($history, $logs, results: $results, registry: new TaskRegistry())->forJobs($jobs);

        self::assertSame(
            ['The title folder the run renamed keeps its new name.', 'The 3 title folders the run renamed keep their new names.', '', '', 'The title folder the run renamed keeps its new name.'],
            array_map(static fn(TaskJob $job): string => $actions->undoRenameDetail($job->id), $jobs),
        );
    }

    /** A rename with file history but no move list predates the list and offers nothing. */
    public function testARenameWithHistoryButNoMoveListOffersNoUndo(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([1]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('groupListLengths')->willReturn(Result::successWithArray([]));

        $actions = $this->resolver($history, $logs, results: $results, registry: new TaskRegistry())
            ->forJobs([self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed', 'result_changed' => 3]))]);

        self::assertSame([0, false], [$actions->undoRenameCount(1), $actions->undoRenamePruned(1)]);
    }

    /** A failed move-list lookup offers no Undo and claims no prune. */
    public function testAFailedMoveListLookupOffersNothing(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $results = self::createStub(TaskResultRepository::class);
        $results->method('groupListLengths')->willReturn(Result::databaseFailure('locked'));

        $actions = $this->resolver($history, $logs, results: $results, registry: new TaskRegistry())
            ->forJobs([self::assertSucceeded(TaskJob::fromRow(['id' => 1, 'task_key' => TaskKeys::of(RenameFiles::class), 'status' => 'completed', 'result_changed' => 3]))]);

        self::assertSame([0, false], [$actions->undoRenameCount(1), $actions->undoRenamePruned(1)]);
    }

    /** A registry that answers every id with a definition of the given scope. */
    private function registry(string $scope): TaskRegistry
    {
        $definition = new TaskDefinition(
            'stub-task',
            'StubTask',
            'Stub',
            '',
            false,
            false,
            1,
            $scope,
            [],
            [],
        );
        $registry = self::createStub(TaskRegistry::class);
        $registry->method('get')->willReturn($definition);

        return $registry;
    }

    /**
     * @param list<int> $ids
     * @return list<TaskJob>
     */
    private function jobs(array $ids): array
    {
        return array_values(array_map(fn(int $id): TaskJob => $this->job($id), $ids));
    }

    /** TaskJob is final; the resolver only reads `id`, so a from-row build is enough. */
    private function job(int $id): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow(['id' => $id, 'task_key' => TaskKeys::scan('scan'), 'status' => 'completed']));
    }

    public function testJobsAreSplitByWhatTheyActuallyHave(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([7]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([7, 8]));

        $actions = $this->resolver($history, $logs)->forJobs($this->jobs([7, 8, 9]));

        self::assertSame(TaskMonitorMode::Files, $actions->monitorMode(7));
        self::assertTrue($actions->canViewLog(7));

        // 8 captured output but wrote no per-file rows: still monitorable, in the body
        // that does not need them.
        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(8));
        self::assertTrue($actions->canViewLog(8));

        // 9 has neither. The MONITOR is still offered. An empty checklist is a state the
        // panel renders honestly, and at this layer "has not reported yet" cannot be told
        // apart from "has nothing to report". The LOG button still gates, because captured
        // output either exists or does not; there is no pending third state.

        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(9));
        self::assertFalse($actions->canViewLog(9));
    }

    /**
     * A job with no per-file rows still gets the monitor, in the checklist body.
     *
     * This is the asymmetry the staged monitor exists to remove. A library scan writes no
     * `job_files` rows, so under the old single-question gate its Monitor button was dead
     * forever. While the only question anyone ever asked of a scan ("is it still
     * going?") was one a checklist answers perfectly.
     */
    public function testAJobWithNoPerFileRowsIsMonitorableInStagesMode(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        $actions = $this->resolver($history, $logs)->forJobs($this->jobs([7, 8]));

        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(7));
        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(8), 'the checklist body is the fallback for everything else');
    }

    /**
     * THE REGRESSION. A user task that has not written a row yet still opens the FILE
     * body.
     *
     * Rows are written as a run goes, so every user task passes through a window where it
     * has none. And answering from data alone sent it to the checklist body for that
     * window. Which would be a cosmetic wobble if anything re-asked the question, but
     * nothing does: the panel is rendered once, a user task publishes no stage checklist,
     * and so it sat on "Waiting for the task to start…" for the entire run while the rows
     * it was supposed to be showing piled up behind it.
     *
     * What a task IS cannot change mid-run, which is exactly why the declaration is the
     * right thing to ask. The file body's own empty state ("Finding files") is the honest
     * answer for the same window.
     */
    public function testAUserTaskOpensTheFileBodyBeforeItHasWrittenAnyRow(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));

        $actions = $this->resolver($history, $logs, TaskDefinition::SCOPE_USER)->forJobs($this->jobs([7]));

        self::assertSame(TaskMonitorMode::Files, $actions->monitorMode(7));
    }

    /**
     * Per-file history wins when a job has both, and not arbitrarily: a task that touched
     * files is asked about at the level of its files, and no checklist answers that.
     */
    public function testPerFileHistoryOutranksAStageChecklist(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::successWithArray([7]));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));
        self::assertSame(
            TaskMonitorMode::Files,
            $this->resolver($history, $logs)->forJobs($this->jobs([7]))->monitorMode(7),
        );
    }

    /**
     * The dashboard renders active cards and the history page from separate
     * queries; both lists must be resolved in ONE pass, not one lookup per list.
     */
    public function testSeveralJobListsResolveInASinglePassWithDeduplicatedIds(): void
    {
        $seen = [];
        $history = $this->createMock(TaskFileHistoryRepository::class);
        $history->expects(self::once())
            ->method('jobIdsWithFileHistory')
            ->willReturnCallback(function (array $ids) use (&$seen): Result {
                $seen = $ids;
                return Result::successWithArray([]);
            });
        $logs = $this->createMock(TaskLogRepository::class);
        $logs->expects(self::once())->method('jobIdsWithLogs')->willReturn(Result::successWithArray([]));

        $this->resolver($history, $logs)->forJobs($this->jobs([1, 2]), $this->jobs([2, 3]));

        sort($seen);
        self::assertSame([1, 2, 3], $seen);
    }

    public function testNoJobsSkipsTheQueriesEntirely(): void
    {
        $history = $this->createMock(TaskFileHistoryRepository::class);
        $history->expects(self::never())->method('jobIdsWithFileHistory');
        $logs = $this->createMock(TaskLogRepository::class);
        $logs->expects(self::never())->method('jobIdsWithLogs');

        $actions = $this->resolver($history, $logs)->forJobs([]);

        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(1));
        self::assertFalse($actions->canViewLog(1));
    }

    /**
     * The LOG button fails closed. A dimmed button the user can restore by refreshing
     * is a smaller lie than a live one that opens an empty modal. The MONITOR does not
     * gate at all any more, so a failed lookup costs it only the choice of body, and it
     * falls back to the checklist.
     */
    public function testLookupFailureDimsTheLogButLeavesTheMonitorOffered(): void
    {
        $history = self::createStub(TaskFileHistoryRepository::class);
        $history->method('jobIdsWithFileHistory')->willReturn(Result::databaseFailure('boom'));
        $logs = self::createStub(TaskLogRepository::class);
        $logs->method('jobIdsWithLogs')->willReturn(Result::databaseFailure('boom'));

        $actions = $this->resolver($history, $logs)->forJobs($this->jobs([4]));

        self::assertSame(TaskMonitorMode::Stages, $actions->monitorMode(4));
        self::assertFalse($actions->canViewLog(4));
    }
}
