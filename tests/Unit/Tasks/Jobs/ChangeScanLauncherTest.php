<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryFirstScans;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\ChangeScanLauncher;
use App\Tasks\Jobs\FirstScanHold;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** A queued watch scan takes the folders in, and otherwise a plain scan is launched under its own trigger. */
final class ChangeScanLauncherTest extends TestCase
{
    public function testAQueuedWatchScanTakesTheFoldersIn(): void
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('absorbPathsIntoQueuedWatchScan')->willReturn(Result::successWithInt(31));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        $queued = $this->launcher($queue, $handler)->queue(['/media/Series/Show']);

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame(31, $queued->getValue());
    }

    public function testOtherwiseAPlainScanIsLaunchedUnderTheRecentChangesTrigger(): void
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('absorbPathsIntoQueuedWatchScan')->willReturn(Result::successWithInt(0));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key'       => TaskKeys::scan('scan'),
            'target_paths'   => ['/media/Series/Show'],
            'trigger_source' => 'recent-changes',
            'scan_gates'     => 'scan',
        ])->willReturn(Result::successWithArray(['job_id' => 32, 'status' => 'queued']));

        self::assertSame(32, $this->launcher($queue, $handler)->queue(['/media/Series/Show'])->getValue());
    }

    /**
     * The ids each media server's change gave a queued folder ride on the scan, so the scan
     * fetches the title by them rather than search for it by its folder's name, which finds
     * nothing when the server names it otherwise.
     */
    public function testTheIdsAChangeGaveTheFoldersRideOnTheLaunchedScan(): void
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('absorbPathsIntoQueuedWatchScan')->willReturn(Result::successWithInt(0));
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key'       => TaskKeys::scan('scan'),
            'target_paths'   => ['/media/Movies/Film'],
            'trigger_source' => 'recent-changes',
            'scan_gates'     => 'scan',
            'feed_item_ids'  => [['jellyfin_main', '/media/Movies/Film', ['movie-7', 'movie-8']]],
        ])->willReturn(Result::successWithArray(['job_id' => 33, 'status' => 'queued']));

        $queued = $this->launcher($queue, $handler)->queue(['/media/Movies/Film'], ['jellyfin_main' => ['/media/Movies/Film' => ['movie-7', 'movie-8']]]);

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame(33, $queued->getValue());
    }

    /** A queued watch scan that takes the folders in takes their ids with them. */
    public function testAQueuedWatchScanTakesTheIdsInWithTheFolders(): void
    {
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('absorbPathsIntoQueuedWatchScan')
            ->with(['/media/Movies/Film'], 'recent-changes', [], ['emby_main' => ['/media/Movies/Film' => ['44']]])
            ->willReturn(Result::successWithInt(31));

        $queued = $this->launcher($queue, self::createStub(TaskHandler::class))->queue(['/media/Movies/Film'], ['emby_main' => ['/media/Movies/Film' => ['44']]]);

        self::assertTrue($queued->isSuccess(), $queued->getMessage());
        self::assertSame(31, $queued->getValue());
    }

    public function testARefusedLaunchIsAFailure(): void
    {
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('absorbPathsIntoQueuedWatchScan')->willReturn(Result::successWithInt(0));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::invalidArgumentFailure('The path is outside every library.'));

        self::assertTrue($this->launcher($queue, $handler)->queue(['/elsewhere'])->isFailure());
    }

    /** A folder of a library whose first scan has not started is left for that scan. */
    public function testAFolderOfALibraryWhoseFirstScanHasNotStartedIsNotScanned(): void
    {
        $launcher = $this->launcher(self::createStub(TaskQueueRepository::class), self::createStub(TaskHandler::class), [
            ['library_id' => 2, 'name' => 'Series', 'path' => '/media/Series'],
        ]);

        self::assertSame(['/media/Movies/Film'], $launcher->foldersToScan(['/media/Series/Show', '/media/Movies/Film']));
    }

    /** @param list<array{library_id: int, name: string, path: string}> $notStarted */
    private function launcher(TaskQueueRepository $queue, TaskHandler $handler, array $notStarted = []): ChangeScanLauncher
    {
        $logger = self::createStub(LoggerInterface::class);
        $firstScans = self::createStub(LibraryFirstScans::class);
        $firstScans->method('notStartedPaths')->willReturn(Result::successWithArray($notStarted));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('listActiveJobsNotTriggeredBy')->willReturn(Result::successWithArray([]));
        $registry = new TaskRegistry();
        $hold = new FirstScanHold($firstScans, $jobs, $registry, new ResultHandler($logger), $logger);

        return new ChangeScanLauncher($queue, $hold, $handler, $registry, new ResultHandler($logger), $logger);
    }
}
