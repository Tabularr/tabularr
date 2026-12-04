<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Realtime\Mercure\Events\LibraryStatsReadyEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Realtime\RowMutation\RowMutationEvent;
use App\Web\Services\LibraryPathMoveFollowUp;
use PHPUnit\Framework\TestCase;

/**
 * After a path moves, the figures of both libraries go stale, the Media Library panel is told to
 * read them again, and every open media table reloads its rows under its own filter.
 */
final class LibraryPathMoveFollowUpTest extends TestCase
{
    public function testAMoveMarksBothLibrariesStaleAndTellsTheOpenPages(): void
    {
        $cache = $this->createMock(LibraryStatisticsCache::class);
        $cache->expects(self::once())->method('markStale')->with([7, 8])->willReturn(Result::success());
        $events = [];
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

        (new LibraryPathMoveFollowUp($cache, $publisher, self::createStub(ResultHandler::class)))->afterMove([7, 8]);

        self::assertSame([
            [MercureTopics::libraryStats(), LibraryStatsReadyEvent::forLibrary(null)->toArray()],
            ['rows', 'insert_many', []],
        ], $events);
    }
}
