<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\QueuedWatchFolders;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Jobs\QueuedWatchScanHandover;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A watch scan the running scan emptied ends on every open dashboard, because a row left
 * reading "queued" would wait for a job that never runs.
 */
final class QueuedWatchScanHandoverTest extends TestCase
{
    public function testTheReadHandsOverTheFoldersAndTheTimeOfTheRead(): void
    {
        $repository = $this->createMock(TaskQueueRepository::class);
        $repository->expects(self::once())->method('findQueuedWatchScanPaths')->with(['/media/Movies'])->willReturn(Result::successWithArray([
            'paths'  => ['/media/Movies/One', '/media/Movies/Two'],
            'files'  => ['/media/Movies/One/a.mkv'],
            'readAt' => '2026-11-15 08:00:00',
        ]));
        $repository->expects(self::once())->method('recordWatchIntakeRead')->with(7, '2026-11-15 08:00:00')
            ->willReturn(Result::successWithBool(true));
        $repository->expects(self::never())->method('takeQueuedWatchScanPaths');

        $result = $this->handover($repository, $this->silentMercure(), new SpyLogger())->foldersWithin(['/media/Movies'], 7);

        self::assertTrue($result->isSuccess());
        self::assertEquals(new QueuedWatchFolders(['/media/Movies/One', '/media/Movies/Two'], '2026-11-15 08:00:00', ['/media/Movies/One/a.mkv']), $result->getValue());
    }

    public function testEachEndedJobIsAnnouncedCompletedAndAChangedJobIsNamed(): void
    {
        $repository = $this->createMock(TaskQueueRepository::class);
        $repository->expects(self::once())->method('takeQueuedWatchScanPaths')
            ->with(['/media/Movies'], '2026-11-15 08:00:00', 7)
            ->willReturn(Result::successWithArray([
                'paths'   => ['/media/Movies/One', '/media/Movies/Two'],
                'ended'   => [80, 81],
                'changed' => [82],
                'taskKey' => 'scan-key',
            ]));
        $announced = [];
        $mercure = $this->createMock(MercurePublisher::class);
        $mercure->expects(self::exactly(2))->method('publishJobQueued')->willReturnCallback(
            static function (int $jobId, string $taskKey, string $status, int $percent) use (&$announced): Result {
                $announced[] = [$jobId, $taskKey, $status, $percent];

                return Result::success();
            },
        );
        $logger = new SpyLogger();

        $result = $this->handover($repository, $mercure, $logger)
            ->takeWalked(new QueuedWatchFolders(['/media/Movies/One'], '2026-11-15 08:00:00'), ['/media/Movies'], 7);

        self::assertTrue($result->isSuccess());
        self::assertSame(2, $result->getValue());
        self::assertSame([[80, 'scan-key', 'completed', 100], [81, 'scan-key', 'completed', 100]], $announced);
        self::assertSame(
            ['The running library scan took 2 folders it walked from queued watch scans, and 2 jobs ended with nothing left.'
                . ' 1 job changed while it walked and keeps every folder: #82.'],
            $logger->messagesAt(LogLevel::Verbose),
        );
    }

    public function testAFailedTakeAnnouncesNothing(): void
    {
        $repository = self::createStub(TaskQueueRepository::class);
        $repository->method('takeQueuedWatchScanPaths')->willReturn(Result::databaseFailure('locked'));
        $mercure = $this->createMock(MercurePublisher::class);
        $mercure->expects(self::never())->method('publishJobQueued');

        $result = $this->handover($repository, $mercure, new SpyLogger())
            ->takeWalked(new QueuedWatchFolders(['/media/Movies/One'], '2026-11-15 08:00:00'), ['/media/Movies'], 7);

        self::assertTrue($result->isFailure());
    }

    private function handover(TaskQueueRepository $repository, MercurePublisher $mercure, SpyLogger $logger): QueuedWatchScanHandover
    {
        return new QueuedWatchScanHandover($repository, $mercure, $logger, self::createStub(ResultHandler::class));
    }

    private function silentMercure(): MercurePublisher
    {
        $mercure = $this->createMock(MercurePublisher::class);
        $mercure->expects(self::never())->method('publishJobQueued');

        return $mercure;
    }
}
