<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\OwedFolder;
use App\Library\Scanner\QueuedWatchFolders;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Jobs\OwedFolderTake;
use App\Tasks\Jobs\QueuedWatchScanHandover;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;

/**
 * A waiting scan the running scan emptied ends on every open dashboard, because a row left
 * reading "queued" would wait for a job that never runs.
 */
final class QueuedWatchScanHandoverTest extends TestCase
{
    use AssertsResults;

    public function testTheReadHandsOverTheFoldersAndTheNumberOfTheRead(): void
    {
        $read = new QueuedWatchFolders(['/media/Movies/One', '/media/Movies/Two'], 12, ['/media/Movies/One/a.mkv'], [new OwedFolder(1, 80, '/media/Movies/One', 11), new OwedFolder(2, 80, '/media/Movies/Two', 12)]);
        $repository = $this->createMock(ScanFoldersOwedRepository::class);
        $repository->expects(self::once())->method('foldersWithin')->with(['/media/Movies'], 7)->willReturn(Result::successWithObject($read));
        $repository->expects(self::never())->method('takeWalked');

        $result = $this->handover($repository, $this->silentMercure(), new SpyLogger())->foldersWithin(['/media/Movies'], 7);

        self::assertSame($read, self::assertSucceeded($result));
    }

    public function testEachEndedJobIsAnnouncedCompletedAndAFolderAskedForAgainIsNamed(): void
    {
        $read = new QueuedWatchFolders(['/media/Movies/One'], 12);
        $repository = $this->createMock(ScanFoldersOwedRepository::class);
        $repository->expects(self::once())->method('takeWalked')
            ->with($read, ['/media/Movies'], 7)
            ->willReturn(Result::successWithObject(new OwedFolderTake(['/media/Movies/One', '/media/Movies/Two'], [80, 81], 1, 'scan-key')));
        $announced = [];
        $mercure = $this->createMock(MercurePublisher::class);
        $mercure->expects(self::exactly(2))->method('publishJobQueued')->willReturnCallback(
            static function (int $jobId, string $taskKey, string $status, int $percent) use (&$announced): Result {
                $announced[] = [$jobId, $taskKey, $status, $percent];

                return Result::success();
            },
        );
        $logger = new SpyLogger();

        $result = $this->handover($repository, $mercure, $logger)->takeWalked($read, ['/media/Movies'], 7);

        self::assertSame(2, self::assertSucceeded($result));
        self::assertSame([[80, 'scan-key', 'completed', 100], [81, 'scan-key', 'completed', 100]], $announced);
        self::assertSame(
            ['The running library scan took 2 folders it walked from the waiting scans, and 2 waiting scans ended with nothing left.'
                . ' 1 folder asked for again while it walked stays owed to its waiting scan.'],
            $logger->messagesAt(LogLevel::Verbose),
        );
    }

    public function testAFailedTakeAnnouncesNothing(): void
    {
        $repository = self::createStub(ScanFoldersOwedRepository::class);
        $repository->method('takeWalked')->willReturn(Result::databaseFailure('locked'));
        $mercure = $this->createMock(MercurePublisher::class);
        $mercure->expects(self::never())->method('publishJobQueued');

        $result = $this->handover($repository, $mercure, new SpyLogger())
            ->takeWalked(new QueuedWatchFolders(['/media/Movies/One'], 12), ['/media/Movies'], 7);

        self::assertTrue($result->isFailure());
    }

    private function handover(ScanFoldersOwedRepository $repository, MercurePublisher $mercure, SpyLogger $logger): QueuedWatchScanHandover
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
