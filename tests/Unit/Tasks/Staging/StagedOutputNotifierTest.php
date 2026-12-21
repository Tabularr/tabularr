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

    /** A change that knows its rows names them, each once, and one that does not names none. */
    public function testAChangeNamesTheRowsItChangedEachOnce(): void
    {
        $repository = self::createStub(StagedOutputRepository::class);
        $repository->method('countWaiting')->willReturn(Result::successWithInt(4));
        $sent = [];
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, MercureEvent $event) use (&$sent): Result {
            $sent[] = $event->toArray()['ids'] ?? null;

            return Result::success('Published.');
        });
        $notifier = new StagedOutputNotifier($repository, $publisher, new ResultHandler(new SpyLogger()));

        $notifier->changed([7, 9, 7]);
        $notifier->changed();

        self::assertSame([[7, 9], null], $sent);
    }

    /** A run that leaves no output partly in place ends without a message here. */
    public function testOnlyTheEndOfARunThatLeftAnInstallUnfinishedIsPublished(): void
    {
        foreach ([[true, 1], [false, 0]] as [$left, $messages]) {
            $repository = $this->createMock(StagedOutputRepository::class);
            $repository->expects(self::once())->method('anyInstallLeftBy')->with([12, 13])->willReturn(Result::successWithBool($left));
            $repository->method('countWaiting')->willReturn(Result::successWithInt(1));
            $publisher = $this->createMock(MercurePublisher::class);
            $publisher->expects(self::exactly($messages))->method('publishEvent')
                ->with(MercureTopics::tasks(), self::isInstanceOf(StagedOutputsChangedEvent::class))->willReturn(Result::success('Published.'));

            (new StagedOutputNotifier($repository, $publisher, new ResultHandler(new SpyLogger())))->runsEnded([12, 13]);
        }
    }

    /**
     * A lifted skip tells the open task monitor of each run that staged the file and saw it
     * rejected that the file's row changed, so the row drops its Allow Again without a reload.
     */
    public function testALiftedSkipTellsEachRunThatRejectedTheFileThatItsRowChanged(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects(self::once())->method('runsThatRejected')->with('split', 40)->willReturn(Result::successWithArray([12, 13]));
        $publisher = $this->createMock(MercurePublisher::class);
        $publisher->expects(self::never())->method('publishEvent');
        $told = [];
        $publisher->expects(self::exactly(2))->method('publishMonitorRowChanged')->willReturnCallback(
            static function (int $jobId, int $mediaFileId) use (&$told): Result {
                $told[] = [$jobId, $mediaFileId];

                return Result::success('Published.');
            },
        );

        (new StagedOutputNotifier($repository, $publisher, new ResultHandler(new SpyLogger())))->skipChanged('split', 40);

        self::assertSame([[12, 40], [13, 40]], $told);
    }

    public function testALiftedSkipAlsoTellsARunWhoseRowNoLongerReadsRejectedAndEachRunOnce(): void
    {
        $repository = $this->createMock(StagedOutputRepository::class);
        $repository->expects(self::once())->method('runsThatRejected')->with('split', 40)->willReturn(Result::successWithArray([12]));
        $publisher = $this->createMock(MercurePublisher::class);
        $told = [];
        $publisher->expects(self::exactly(2))->method('publishMonitorRowChanged')->willReturnCallback(
            static function (int $jobId, int $mediaFileId) use (&$told): Result {
                $told[] = [$jobId, $mediaFileId];

                return Result::success('Published.');
            },
        );

        (new StagedOutputNotifier($repository, $publisher, new ResultHandler(new SpyLogger())))->skipChanged('split', 40, [13, 12]);

        self::assertSame([[12, 40], [13, 40]], $told);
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
