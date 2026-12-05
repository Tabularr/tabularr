<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Realtime\Mercure\Events\LibraryStatsReadyEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\RowMutation\RowMutationEvent;
use App\Web\Services\LibraryPathMoveFollowUp;
use PHPUnit\Framework\TestCase;

/**
 * After a path moves, the files under it are pointed at the library they joined and config.json is
 * stamped as synced, and then the figures of both libraries go stale, the library band is told to read them again, and
 * every open media table reloads its rows under its own filter.
 */
final class LibraryPathMoveFollowUpTest extends TestCase
{
    public function testAMovePointsItsFilesAtTheirLibraryThenMarksBothLibrariesStaleAndTellsTheOpenPages(): void
    {
        $events = [];
        $sync = $this->createMock(LibraryConfigSyncService::class);
        $sync->expects(self::once())->method('settleDeferredAffinity')->with(['/media/4K'], 'h1')->willReturnCallback(
            static function () use (&$events): Result {
                $events[] = ['files pointed at their library'];

                return Result::success();
            },
        );
        $cache = $this->createMock(LibraryStatisticsCache::class);
        $cache->expects(self::once())->method('markStale')->with([7, 8])->willReturn(Result::success());
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())->method('publishEvent')->willReturnCallback(
            static function (string $topic, MercureEvent $event) use (&$events): Result {
                $events[] = [$topic, $event->toArray()];

                return Result::success();
            },
        );
        $publisher->expects(self::once())->method('publishRowMutation')->willReturnCallback(
            static function (RowMutationEvent $event) use (&$events): Result {
                $events[] = ['rows', $event->toArray()['action'] ?? null, $event->toArray()['media_file_ids'] ?? null];

                return Result::success();
            },
        );

        (new LibraryPathMoveFollowUp($sync, $cache, $publisher, self::createStub(ResultHandler::class)))->afterMove([7, 8], ['/media/4K'], 'h1');

        self::assertSame([
            ['files pointed at their library'],
            [MercureTopics::libraryStats(), LibraryStatsReadyEvent::forLibrary(null)->toArray()],
            ['rows', 'insert_many', []],
        ], $events);
    }
}
