<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerReadPaces;
use App\MediaManager\Models\MediaManagerOwedReadSettlement;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;
use PHPUnit\Framework\TestCase;

/** Settling owed reads logs each title it stopped reading, with its reason, at info. */
final class MediaManagerOwedReadsTest extends TestCase
{
    public function testARetiredTitleIsLoggedWithItsReasons(): void
    {
        $repository = self::createStub(MediaManagerOwedReadRepository::class);
        $repository->method('settleReads')->willReturn(Result::successWithObject(new MediaManagerOwedReadSettlement(
            ['/music/BigBang/Alive' => ['held_here' => 2]],
            ['/tv/Show'],
        )));
        $lines = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message) use (&$lines): void {
            $lines[] = $message;
        });

        (new MediaManagerOwedReads($repository, new ResultHandler($logger), $logger, self::createStub(MediaManagerReadPaces::class)))->settle([1, 2]);

        self::assertCount(2, $lines);
        self::assertSame(
            'Stopped reading /music/BigBang/Alive on each scan, because its media manager cannot list every file: 2 files repeat a track it lists in another folder of this album.',
            $lines[0],
        );
        self::assertStringContainsString('/tv/Show', $lines[1]);
    }

    public function testNoTitleReadsNothing(): void
    {
        $repository = $this->createMock(MediaManagerOwedReadRepository::class);
        $repository->expects(self::never())->method('settleReads');
        $logger = self::createStub(LoggerInterface::class);

        (new MediaManagerOwedReads($repository, new ResultHandler($logger), $logger, self::createStub(MediaManagerReadPaces::class)))->settle([]);
    }
}
