<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Staging;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\StagedOutputsChangedEvent;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\Staging\StagedOutputRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Pins staged count publication and logging at the notification boundary. */
final class StagedOutputNotifierTest extends TestCase
{
    /** @return iterable<string, array{int}> */
    public static function waitingCounts(): iterable
    {
        yield 'files waiting' => [37];
        yield 'last file removed' => [0];
    }

    #[DataProvider('waitingCounts')]
    public function testAChangedCountPublishesOneTypedEventOnTheTasksTopic(int $count): void
    {
        $lookup = Result::successWithInt($count);
        $publication = Result::success('Published.');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('countWaiting')->willReturn($lookup);
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::once())->method('publishEvent')->with(
            MercureTopics::tasks(),
            self::callback(static fn(MercureEvent $event): bool => $event instanceof StagedOutputsChangedEvent && $event->toArray()['count'] === $count),
        )->willReturn($publication);

        (new StagedOutputNotifier($repository, $publisher, new ResultHandler(new SpyLogger())))->changed();

        self::assertSame([true, true], [$lookup->isHandled(), $publication->isHandled()]);
    }

    public function testAFailedCountLookupIsLoggedAndPublishesNothing(): void
    {
        $lookup = Result::databaseFailure('Count unavailable.');
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('countWaiting')->willReturn($lookup);
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::never())->method('publishEvent');
        $logger = new SpyLogger();

        (new StagedOutputNotifier($repository, $publisher, new ResultHandler($logger)))->changed();

        self::assertSame([
            ['level' => LogLevel::Error, 'message' => 'Count unavailable.', 'category' => null,
                'origin' => StagedOutputNotifier::class . '::changed', 'subtype' => 'DatabaseFailure'],
        ], $logger->entries);
    }

    public function testAPublishFailureIsLoggedWithoutInterruptingTheCaller(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('countWaiting')->willReturn(Result::successWithInt(5));
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturn(Result::runtimeFailure('Hub unavailable.'));
        $logger = new SpyLogger();

        (new StagedOutputNotifier($repository, $publisher, new ResultHandler($logger)))->changed();

        self::assertSame([
            ['level' => LogLevel::Error, 'message' => 'Hub unavailable.', 'category' => null,
                'origin' => StagedOutputNotifier::class . '::changed', 'subtype' => 'RuntimeFailure'],
        ], $logger->entries);
    }
}
